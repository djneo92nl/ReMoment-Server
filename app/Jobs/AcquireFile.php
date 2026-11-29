<?php

namespace App\Jobs;

use App\Domain\Analysis\AudioAnalysis;
use App\Domain\Health\Queues;
use App\Domain\Import\ApplyRemoteRecord;
use App\Domain\Import\ImportTagFallback;
use App\Domain\Import\PeerClient;
use App\Domain\Library\Enrichment;
use App\Domain\Owner\Ownerships;
use App\Domain\Storage\FileStore;
use App\Domain\Storage\LibraryFiles;
use App\Models\File;
use App\Models\ImportItem;
use App\Models\LibraryOwner;
use App\Models\Media\Metadata;
use App\Models\Media\Track;
use App\Models\Peer;
use App\Models\Setting;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Fetches one file of a library import and hands it to the library: the download is piped into LibraryFiles
 * (inbox, hash, tags, indexer, organizer), so there is no second code path and no temp file. Idempotent: bytes the
 * library already holds are not stored again (LibraryFiles::indexStaged keeps the existing file).
 *
 * A 4xx from the source marks the item failed and is not retried; a connection error or a 5xx is, with backoff.
 */
class AcquireFile implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Waiting for a free slot (the per-source concurrency) is a release, not an attempt: only real errors count. */
    public int $tries = 0;

    public int $maxExceptions = 3;

    public int $uniqueFor = 7200;

    public function __construct(public readonly int $itemId)
    {
        $this->onQueue(Queues::HEAVY);
    }

    public function uniqueId(): string
    {
        return 'import-item-'.$this->itemId;
    }

    public function timeout(): int
    {
        return (int) config('import.timeout') + 120;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120, 600];
    }

    public function handle(LibraryFiles $files, ImportTagFallback $tagFallback): void
    {
        $item = ImportItem::find($this->itemId);
        if ($item === null || $item->status !== ImportItem::QUEUED) {
            return; // cancelled, already done or fetched by another run
        }

        if (!$this->claim($item)) {
            $this->release(15);

            return;
        }

        // A file of another ReMoment server that this library already holds (same sha256): nothing to download, only fill in.
        if ($item->kind === ImportItem::KIND_REMOMENT && ($localId = $item->item['local_file_id'] ?? null)) {
            $local = File::find($localId);
            if ($local !== null && $local->status === File::PRESENT && $local->hash === ($item->item['sha256'] ?? null)) {
                $this->afterImport($item, $local, $local->tracks()->first());

                return;
            }
        }

        if (empty($item->url) || empty($item->filename)) {
            $item->finish(ImportItem::FAILED, 'no_source');

            return;
        }

        try {
            $response = Http::withHeaders($item->kind === ImportItem::KIND_DLNA ? [
                'getcontentFeatures.dlna.org' => '1',
                'transferMode.dlna.org' => 'Streaming',
            ] : [])->timeout((int) config('import.timeout'))->withOptions(['stream' => true])->get($item->url);

            if ($response->clientError()) {
                $item->finish(ImportItem::FAILED, 'http_'.$response->status());

                return;
            }
            $response->throw();

            $stream = \GuzzleHttp\Psr7\StreamWrapper::getResource($response->toPsrResponse()->getBody());
            try {
                [$location, $path] = $files->stageUpload($item->filename, $stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        } catch (ConnectionException $e) {
            $this->back($item, $e);

            return;
        } catch (\Illuminate\Http\Client\RequestException $e) {
            $this->back($item, $e);

            return;
        } catch (\InvalidArgumentException $e) {
            $item->finish(ImportItem::FAILED, 'not_audio');

            return;
        }

        try {
            $tagFallback->apply($location, $path, $item->item ?? []);
            $file = $files->placeInLibrary($files->indexStaged($location, $path));
        } catch (\InvalidArgumentException $e) {
            Log::warning('Import item '.$item->id.' could not be indexed: '.$e->getMessage());
            (new FileStore($location))->deleteDirectory(dirname($path));
            $item->finish(ImportItem::FAILED, 'unreadable');

            return;
        }

        $track = $file->tracks()->first();
        $this->afterImport($item, $file, $track);
    }

    public function failed(\Throwable $e): void
    {
        ImportItem::find($this->itemId)?->finish(ImportItem::FAILED, 'error');
        Log::warning('Import item '.$this->itemId.' failed: '.$e->getMessage());
    }

    /** Fetches the source's record again (with the embedding) and applies what matches this file. @return ?string a note for the report */
    private function applyRemote(ImportItem $item, File $file): ?string
    {
        $peer = Peer::find($item->source_id);
        $remoteId = $item->item['remote_id'] ?? null;
        if ($peer === null || $remoteId === null) {
            return null;
        }

        try {
            $record = PeerClient::for($peer)->track((int) $remoteId);
            if ($record === null) {
                return 'no_record';
            }

            return app(ApplyRemoteRecord::class)->apply($peer, $record, $file)['reason'];
        } catch (\Throwable $e) {
            // The file is in the library; only the extras are missing, and the normal analysis fills them in.
            Log::warning('Import item '.$item->id.': applying the remote record failed: '.$e->getMessage());

            return 'apply_failed';
        }
    }

    /** One slot per running download of this source, so a small NAS or another Pi is not hammered. */
    private function claim(ImportItem $item): bool
    {
        return Cache::lock('import:claim:'.$item->kind.':'.$item->source_id, 10)->block(10, function () use ($item) {
            $running = ImportItem::where('kind', $item->kind)->where('source_id', $item->source_id)
                ->where('status', ImportItem::RUNNING)->where('updated_at', '>', now()->subSeconds((int) config('import.timeout') + 300))->count();

            if ($running >= max(1, (int) config('import.concurrency'))) {
                return false;
            }

            $item->update(['status' => ImportItem::RUNNING, 'started_at' => now()]);

            return true;
        });
    }

    /** A transient error: back to queued and let the queue retry (the exception counts toward maxExceptions). */
    private function back(ImportItem $item, \Throwable $e): void
    {
        $item->update(['status' => ImportItem::QUEUED]);

        throw $e;
    }

    private function afterImport(ImportItem $item, File $file, ?Track $track): void
    {
        $reason = $item->kind === ImportItem::KIND_REMOMENT ? $this->applyRemote($item, $file) : null;

        // Into the library of the owner the import was started for (a duplicate only gains the link).
        if (($ownerId = $item->item['owner_id'] ?? null) && ($owner = LibraryOwner::find($ownerId)) !== null) {
            app(Ownerships::class)->claimFile($file, $owner);
        }

        if ($track !== null) {
            if ($item->kind === ImportItem::KIND_DLNA && Setting::get('import_unlink_source')) {
                // "Move" semantics for people retiring the NAS: the file is verified and indexed, so the DLNA stream can go.
                Metadata::where('key', 'dlna_url')->where('source', 'dlna:'.$item->source_id)
                    ->where('metadatable_type', $track->getMorphClass())->where('metadatable_id', $track->id)->delete();
            }

            Enrichment::queue($track);
        }
        if (AudioAnalysis::enabled()) {
            AnalyzeAudioFile::dispatch($file);
        }

        $item->finish(ImportItem::DONE, $reason, ['track_id' => $track?->id, 'bytes' => $file->size]);
    }
}

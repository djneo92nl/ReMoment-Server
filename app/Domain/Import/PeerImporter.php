<?php

namespace App\Domain\Import;

use App\Domain\Storage\AudioTags;
use App\Jobs\AcquireFile;
use App\Models\File;
use App\Models\ImportItem;
use App\Models\Peer;
use App\Models\StorageLocation;
use Illuminate\Support\Str;

/**
 * Import from another ReMoment server (docs/architecture/import-and-dlna-server.md, part B): files plus what the source
 * computed. Incremental by the source's track id cursor; a file this server already holds (same sha256) is not downloaded,
 * only mapped and filled in.
 */
class PeerImporter
{
    /**
     * @param  array{artist?: ?string, album?: ?string, limit?: ?int, all?: ?bool}  $options  `all` ignores the stored cursor
     * @return array{peer: string, total: int, download: int, mapped: int, bytes: int, free_bytes: ?int, min_free_bytes: int, enough_space: bool, skipped: array<string, int>, skipped_items: list<array>, items: list<array>, last_id: int}
     */
    public function plan(Peer $peer, array $options = []): array
    {
        $client = PeerClient::for($peer);
        $cursor = !empty($options['all']) ? 0 : (int) $peer->last_cursor;
        $limit = isset($options['limit']) ? max(1, (int) $options['limit']) : null;
        $ownerId = !empty($options['owner_id']) ? (int) $options['owner_id'] : null;

        $items = [];
        $skips = [];
        $bytes = 0;
        $total = 0;
        $lastId = $cursor;
        $mapped = 0;

        do {
            $page = $client->tracks($cursor, 200);
            foreach ($page['data'] as $record) {
                if (!is_array($record)) {
                    continue;
                }
                $lastId = max($lastId, (int) $record['id']);
                $identity = $record['identity'] ?? [];
                if (!empty($options['artist']) && mb_stripos((string) ($identity['artist'] ?? ''), $options['artist']) === false) {
                    continue;
                }
                if (!empty($options['album']) && mb_stripos((string) ($identity['album'] ?? ''), $options['album']) === false) {
                    continue;
                }

                $total++;
                $sha = (string) ($record['file']['sha256'] ?? '');
                $local = $sha !== '' ? File::where('hash', $sha)->where('status', File::PRESENT)->first() : null;
                $filename = $this->filename($record);

                $reason = match (true) {
                    $sha === '' => 'no_hash',
                    !AudioTags::isAudio($filename) => 'not_audio',
                    $limit !== null && count($items) >= $limit => 'over_limit',
                    default => null,
                };
                $key = (string) $record['id'];
                $title = (string) ($identity['title'] ?? $key);

                if ($reason !== null) {
                    $skips[] = ['key' => $key, 'title' => $title, 'reason' => $reason];

                    continue;
                }

                $size = (int) ($record['file']['size'] ?? 0);
                $mapped += $local ? 1 : 0;
                $bytes += $local ? 0 : $size;
                $items[] = [
                    'key' => $key, 'title' => $title, 'filename' => $filename, 'bytes' => $local ? 0 : $size,
                    'url' => $client->streamUrl((string) ($record['file']['stream'] ?? '')),
                    'item' => ['remote_id' => (int) $record['id'], 'sha256' => $sha, 'title' => $title, 'artist' => $identity['artist'] ?? null, 'album' => $identity['album'] ?? null, 'local_file_id' => $local?->id] + ($ownerId ? ['owner_id' => $ownerId] : []),
                ];
            }
            $cursor = $page['next_cursor'] ?? null;
        } while ($cursor !== null);

        $free = $this->freeBytes();
        $minFree = (int) config('import.min_free_mb') * 1024 * 1024;

        return [
            'peer' => $peer->name, 'total' => $total, 'download' => count($items) - $mapped, 'mapped' => $mapped, 'bytes' => $bytes,
            'free_bytes' => $free, 'min_free_bytes' => $minFree, 'enough_space' => $free === null || $bytes + $minFree <= $free,
            'skipped' => collect($skips)->countBy('reason')->all(), 'skipped_items' => $skips, 'items' => $items, 'last_id' => $lastId,
        ];
    }

    /**
     * @return array{batch: string, queued: int, skipped: int, plan: array}
     *
     * @throws \RuntimeException
     */
    public function start(Peer $peer, array $options = []): array
    {
        if (StorageLocation::library() === null) {
            throw new \RuntimeException('Add a library storage location first.');
        }
        if ($peer->status !== Peer::ACTIVE) {
            throw new \RuntimeException('This server has not approved the request yet.');
        }

        $plan = $this->plan($peer, $options);
        if (!$plan['enough_space']) {
            throw new \RuntimeException(sprintf('Not enough free space: %d MB planned, %d MB free, %d MB kept spare (IMPORT_MIN_FREE_MB).',
                $plan['bytes'] / 1048576, (int) $plan['free_bytes'] / 1048576, $plan['min_free_bytes'] / 1048576));
        }

        $batch = (string) Str::ulid();
        $queued = 0;

        foreach ($plan['items'] as $planned) {
            $row = ImportItem::firstOrNew(['kind' => ImportItem::KIND_REMOMENT, 'source_id' => $peer->id, 'source_key' => $planned['key']]);
            if ($row->exists && in_array($row->status, [ImportItem::DONE, ImportItem::RUNNING, ImportItem::QUEUED], true)) {
                continue;
            }

            $row->fill(['batch' => $batch, 'status' => ImportItem::QUEUED, 'reason' => null, 'title' => $planned['title'], 'url' => $planned['url'],
                'filename' => $planned['filename'], 'item' => $planned['item'], 'bytes' => $planned['bytes'], 'started_at' => null, 'finished_at' => null])->save();
            AcquireFile::dispatch($row->id);
            $queued++;
        }

        foreach ($plan['skipped_items'] as $skip) {
            $row = ImportItem::firstOrNew(['kind' => ImportItem::KIND_REMOMENT, 'source_id' => $peer->id, 'source_key' => $skip['key']]);
            if (!$row->exists || !in_array($row->status, [ImportItem::DONE, ImportItem::RUNNING, ImportItem::QUEUED], true)) {
                $row->fill(['batch' => $batch, 'status' => ImportItem::SKIPPED, 'reason' => $skip['reason'], 'title' => $skip['title'], 'finished_at' => now()])->save();
            }
        }

        // A full run (no filter, no limit) moves the cursor, so the next one only asks for what is new.
        if (empty($options['artist']) && empty($options['album']) && !isset($options['limit'])) {
            $peer->update(['last_cursor' => $plan['last_id'], 'last_seen_at' => now()]);
        }

        return ['batch' => $batch, 'queued' => $queued, 'skipped' => array_sum($plan['skipped']), 'plan' => collect($plan)->except(['items', 'skipped_items'])->all()];
    }

    private function filename(array $record): string
    {
        $identity = $record['identity'] ?? [];
        $number = !empty($identity['track_number']) ? sprintf('%02d ', $identity['track_number']) : '';
        $name = trim(($identity['artist'] ?? '').' - '.$number.($identity['title'] ?? ''), ' -');
        $name = trim(preg_replace('/[\\\\\/:*?"<>|\x00-\x1f]+/u', '_', $name) ?? '');
        $extension = preg_match('/^[a-z0-9]{2,5}$/i', (string) ($record['file']['extension'] ?? '')) ? strtolower($record['file']['extension']) : 'bin';

        return mb_substr($name !== '' ? $name : 'track', 0, 150).'.'.$extension;
    }

    private function freeBytes(): ?int
    {
        $library = StorageLocation::library();
        if ($library === null || !$library->isLocal()) {
            return null;
        }
        $root = $library->config['root'] ?? '';
        $free = $root !== '' && is_dir($root) ? @disk_free_space($root) : false;

        return $free === false ? null : (int) $free;
    }
}

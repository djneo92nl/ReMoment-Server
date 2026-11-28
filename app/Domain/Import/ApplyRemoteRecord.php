<?php

namespace App\Domain\Import;

use App\Domain\Library\Enrichment;
use App\Domain\Similar\Embeddings;
use App\Models\File;
use App\Models\FileAnalysis;
use App\Models\FileEmbedding;
use App\Models\Media\Metadata;
use App\Models\Peer;
use Illuminate\Database\Eloquent\Model;

/**
 * Applies what another ReMoment server computed (a `LibraryExport` record) to a file this server now holds
 * (docs/architecture/import-and-dlna-server.md, B.3). Derived data belongs to the audio, so analysis and the embedding are
 * applied only when the file's sha256 equals the record's; a local result is never overwritten; an embedding of another
 * model is never mixed in. Knowledge (genres, lyrics, bios, MBIDs) fills blanks only, with source `remoment:{server_id}`.
 */
class ApplyRemoteRecord
{
    public const HASH_MISMATCH = 'hash_mismatch';

    /**
     * @param  array<string, mixed>  $record
     * @return array{analysis: bool, embedding: bool, metadata: int, reason: ?string}
     */
    public function apply(Peer $peer, array $record, File $file): array
    {
        $result = ['analysis' => false, 'embedding' => false, 'metadata' => 0, 'reason' => null];
        $source = 'remoment:'.$peer->server_id;

        $track = $file->tracks()->with('album.artist', 'artist')->first();
        if ($track !== null) {
            $result['metadata'] += $this->metadata($track, $record['metadata'] ?? [], $source);
            if ($track->album) {
                $result['metadata'] += $this->metadata($track->album, $record['album_metadata'] ?? [], $source);
            }
            if ($track->artist) {
                $result['metadata'] += $this->metadata($track->artist, $record['artist_metadata'] ?? [], $source);
            }
        }

        if (($record['file']['sha256'] ?? null) !== $file->hash) {
            $result['reason'] = self::HASH_MISMATCH;

            return $result;
        }

        $result['analysis'] = $this->analysis($file, $record['analysis'] ?? null);
        $result['embedding'] = $this->embedding($file, $record['embedding'] ?? null);

        return $result;
    }

    /** Fills a blank: a key the record has and the model has no non-empty value for, whatever its source. */
    private function metadata(Model $model, array $rows, string $source): int
    {
        $written = 0;
        foreach ($rows as $row) {
            $key = (string) ($row['key'] ?? '');
            $value = $row['value'] ?? null;
            if ($key === '' || $value === null || trim((string) $value) === '') {
                continue;
            }

            $has = Metadata::where('metadatable_type', $model->getMorphClass())->where('metadatable_id', $model->getKey())
                ->where('key', $key)->whereNull('parent_id')->where('value', '!=', '')->exists();
            if (!$has) {
                Enrichment::save($model, $key, (string) $value, (string) ($row['type'] ?: 'string'), $source);
                $written++;
            }
        }

        return $written;
    }

    /** The result columns and the stage versions that made them, unless this server already analysed the file. */
    private function analysis(File $file, ?array $remote): bool
    {
        if (empty($remote)) {
            return false;
        }

        $analysis = FileAnalysis::firstOrNew(['file_id' => $file->id]);
        if ($analysis->content_hash !== $file->hash) {
            $analysis->resetFor($file->hash);
        }
        if (!empty($analysis->stages)) {
            return false; // a local result stays
        }

        foreach (FileAnalysis::RESULTS as $column) {
            if (array_key_exists($column, $remote)) {
                $analysis->{$column} = $remote[$column];
            }
        }
        // The producer's stage versions are recorded as they are: a stage whose version differs from this server's is
        // recomputed by the normal backlog, one that matches is not.
        $analysis->stages = $remote['stages'] ?? [];
        $analysis->analyzed_at = !empty($remote['analyzed_at']) ? \Illuminate\Support\Carbon::parse($remote['analyzed_at']) : now();
        $analysis->save();

        return true;
    }

    private function embedding(File $file, ?array $remote): bool
    {
        if (empty($remote) || FileEmbedding::where('file_id', $file->id)->exists()) {
            return false;
        }
        // One model per table: vectors of different models never meet.
        if (($remote['model'] ?? null) !== Embeddings::MODEL || (int) ($remote['dimensions'] ?? 0) !== Embeddings::DIMENSIONS) {
            return false;
        }

        $vector = base64_decode((string) ($remote['vector'] ?? ''), true);

        return $vector !== false && Embeddings::store($file, $file->hash, Embeddings::unpack($vector));
    }
}

<?php

namespace App\Domain\Cloud;

use App\Domain\Storage\AudioTags;
use App\Jobs\AcquireFile;
use App\Models\ImportItem;
use Illuminate\Support\Str;

/**
 * Copies tracks picked from another server of the cloud account into this library. Only the read-only surface is used:
 * the file comes from the agent's local door (`/peer/{id}/stream/{track}`), this server reads its tags and analyses it
 * itself. No admin route of the other server is involved. The same queue job as every other import (AcquireFile).
 */
class CloudImport
{
    public function __construct(private CloudAgent $agent) {}

    /**
     * @param  list<array{id: int, title: string, artist?: ?string, album?: ?string}>  $tracks
     * @return array{batch: string, queued: int, skipped: array<string, int>}
     */
    public function queue(int $peer, array $tracks, ?int $ownerId = null): array
    {
        $batch = (string) Str::ulid();
        $queued = 0;
        $skipped = [];

        foreach ($tracks as $track) {
            $key = (string) (int) $track['id'];
            $row = ImportItem::firstOrNew(['kind' => ImportItem::KIND_CLOUD, 'source_id' => $peer, 'source_key' => $key]);

            // Done, running or waiting: not fetched twice. A failed or skipped one is tried again.
            if ($row->exists && in_array($row->status, [ImportItem::DONE, ImportItem::RUNNING, ImportItem::QUEUED], true)) {
                $skipped['already'] = ($skipped['already'] ?? 0) + 1;

                continue;
            }

            $extension = $this->agent->peerExtension($peer, $track['id']);
            $filename = $extension ? $this->filename($track, $extension) : null;
            if ($filename === null || !AudioTags::isAudio($filename)) {
                $skipped['no_file'] = ($skipped['no_file'] ?? 0) + 1;

                continue;
            }

            $row->fill([
                'batch' => $batch, 'status' => ImportItem::QUEUED, 'reason' => null, 'title' => $track['title'],
                'url' => $this->agent->peerStreamUrl($peer, $track['id']), 'filename' => $filename, 'bytes' => null,
                'item' => array_filter([
                    'title' => $track['title'], 'artist' => $track['artist'] ?? null, 'album' => $track['album'] ?? null,
                    'owner_id' => $ownerId,
                ], fn ($v) => $v !== null && $v !== ''),
                'started_at' => null, 'finished_at' => null,
            ])->save();

            AcquireFile::dispatch($row->id);
            $queued++;
        }

        return ['batch' => $batch, 'queued' => $queued, 'skipped' => $skipped];
    }

    private function filename(array $track, string $extension): string
    {
        $name = Str::of(trim(($track['artist'] ?? '').' - '.$track['title'], ' -'))->replaceMatches('/[\\\\\/:*?"<>|\x00-\x1f]+/', ' ')->squish()->limit(120, '')->toString();

        return ($name !== '' ? $name : 'track-'.(int) $track['id']).'.'.$extension;
    }
}

<?php

namespace App\Domain\Import;

use App\Domain\Storage\AudioTags;
use App\Domain\Storage\FileStore;
use App\Domain\Storage\TagWriter;
use App\Models\StorageLocation;
use Illuminate\Support\Facades\Log;

/**
 * A file with no tags at all (a bare ripped wav) would land in the library as "Unknown Artist": the DIDL of the DLNA
 * server still knows artist, album, title, track number, year and genre. They are written into the staged copy before
 * it is indexed, so the track matches the one the scan made. A file that already has tags is never touched.
 */
class ImportTagFallback
{
    /** @return bool whether tags were written */
    public function apply(StorageLocation $location, string $path, array $item): bool
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (!TagWriter::supports($extension) || !TagWriter::available()) {
            return false;
        }

        $store = new FileStore($location);

        try {
            $read = $store->withLocalPath($path, fn (string $local) => AudioTags::read($local)) ?? [];
            if (!empty($read['title']) || !empty($read['artist']) || !empty($read['album'])) {
                return false;
            }

            $tags = array_filter([
                'title' => $item['title'] ?? null,
                'artist' => $item['artist'] ?? null,
                'album' => $item['album'] ?? null,
                'album_artist' => $item['album_artist'] ?? null,
                'year' => !empty($item['released_at']) ? substr((string) $item['released_at'], 0, 4) : null,
                'track_number' => !empty($item['track_number']) ? (string) $item['track_number'] : null,
                'disc_number' => !empty($item['disc_number']) ? (string) $item['disc_number'] : null,
                'genre' => !empty($item['genres']) ? implode('; ', $item['genres']) : null,
            ], fn ($v) => $v !== null && $v !== '');

            if ($tags === []) {
                return false;
            }

            $store->rewrite($path, fn (string $source, string $output) => (new TagWriter)->write($source, $output, $tags, null));

            return true;
        } catch (\Throwable $e) {
            // The import goes on without: the file is still the right audio, it only lacks tags.
            Log::warning('Import tag fallback failed for '.$path.': '.$e->getMessage());

            return false;
        }
    }
}

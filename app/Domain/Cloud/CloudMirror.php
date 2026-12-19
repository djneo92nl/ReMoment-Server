<?php

namespace App\Domain\Cloud;

use App\Models\Media\Track;
use App\Models\Setting;

/**
 * Keeps this server's library topped up from other servers of the account the owner switched "copy new music from here"
 * on for (Settings > ReMoment Cloud). A pull: this server asks, nothing is uploaded to it. Newest albums first, a few
 * tracks per run, and a track this library already has (same artist and title) is not fetched again.
 */
class CloudMirror
{
    public const SETTING = 'cloud_mirror_peers';

    private const ALBUM_PAGES = 2;

    public function __construct(private CloudAgent $agent, private CloudImport $import) {}

    /** @return list<int> */
    public static function peers(): array
    {
        return array_values(array_map('intval', (array) json_decode((string) Setting::get(self::SETTING, '[]'), true)));
    }

    public static function enabled(int $peer): bool
    {
        return in_array($peer, self::peers(), true);
    }

    public static function set(int $peer, bool $on): void
    {
        $peers = array_diff(self::peers(), [$peer]);
        if ($on) {
            $peers[] = $peer;
        }
        Setting::set(self::SETTING, json_encode(array_values($peers)));
    }

    /** @return int how many tracks were queued */
    public function run(int $peer, int $limit = 50): int
    {
        $cursor = null;
        $wanted = [];

        for ($page = 0; $page < self::ALBUM_PAGES && count($wanted) < $limit; $page++) {
            $list = $this->agent->peerJson($peer, 'api/library/albums', array_filter(['sort' => 'added', 'scope' => 'local', 'cursor' => $cursor]));
            foreach ($list['data'] ?? [] as $album) {
                $detail = $this->agent->peerJson($peer, 'api/library/albums/'.(int) $album['id'], ['scope' => 'local']);
                foreach ($detail['tracks'] ?? [] as $track) {
                    $artist = $detail['artist']['name'] ?? ($album['artist_name'] ?? '');
                    if ($this->have($artist, (string) $track['name'])) {
                        continue;
                    }
                    $wanted[] = ['id' => (int) $track['id'], 'title' => (string) $track['name'], 'artist' => $artist, 'album' => $detail['name'] ?? null];
                }
            }
            $cursor = $list['next_cursor'] ?? null;
            if ($cursor === null) {
                break;
            }
        }

        return $wanted === [] ? 0 : $this->import->queue($peer, array_slice($wanted, 0, $limit))['queued'];
    }

    /**
     * Favourites of the other server (tracks) marked here too, for tracks this library has. Only ever adds a mark: an
     * unfavourite on one side is not carried over, so nothing a person marked here is lost. @return int newly marked
     */
    public function favourites(int $peer): int
    {
        $marked = 0;
        foreach ($this->agent->peerJson($peer, 'api/library/favorites', ['scope' => 'local'])['tracks'] ?? [] as $remote) {
            $track = Track::query()->whereNull('favorited_at')->whereRaw('lower(name) = ?', [mb_strtolower((string) ($remote['name'] ?? ''))])
                ->whereHas('artist', fn ($q) => $q->whereRaw('lower(name) = ?', [mb_strtolower((string) ($remote['artist_name'] ?? ''))]))->first();
            if ($track !== null) {
                $track->forceFill(['favorited_at' => now()])->save();
                $marked++;
            }
        }

        return $marked;
    }

    private function have(string $artist, string $title): bool
    {
        return Track::query()->whereRaw('lower(name) = ?', [mb_strtolower($title)])
            ->whereHas('artist', fn ($q) => $q->whereRaw('lower(name) = ?', [mb_strtolower($artist)]))->exists();
    }
}

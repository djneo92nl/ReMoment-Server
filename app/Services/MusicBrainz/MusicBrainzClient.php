<?php

namespace App\Services\MusicBrainz;

use App\Services\MetadataHttp;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;

/**
 * MusicBrainz web service. MusicBrainz allows about one request per second per IP and answers 503 to
 * everything above that, so every request of every process (queue workers, web requests) waits for one
 * shared slot (`waitForSlot()`, a cache lock plus the time of the next free slot). The `musicbrainz`
 * job limiter only keeps workers from piling up behind that slot; it counts jobs, not requests.
 */
class MusicBrainzClient
{
    /** Link relation types (and hosts) mapped to the keys of the `links` metadata. */
    private const LINK_TYPES = [
        'official homepage' => 'official',
        'wikidata' => 'wikidata',
        'wikipedia' => 'wikipedia',
        'discogs' => 'discogs',
        'allmusic' => 'allmusic',
        'last.fm' => 'lastfm',
        'bandcamp' => 'bandcamp',
        'songkick' => 'songkick',
        'youtube' => 'youtube',
    ];

    private const LINK_HOSTS = [
        'twitter.com' => 'twitter',
        'x.com' => 'twitter',
        'instagram.com' => 'instagram',
        'facebook.com' => 'facebook',
        'open.spotify.com' => 'spotify',
        'music.apple.com' => 'apple_music',
        'deezer.com' => 'deezer',
        'tidal.com' => 'tidal',
        'youtube.com' => 'youtube',
    ];

    /** Milliseconds between two requests of this server, a little over MusicBrainz's one per second. */
    public const SPACING_MS = 1100;

    /** How often a 503 ("busy", MusicBrainz's rate limit answer) is retried before it throws. */
    private const BUSY_RETRIES = 2;

    private const SLOT_LOCK = 'musicbrainz:slot';

    private const NEXT_SLOT = 'musicbrainz:next-slot';

    /**
     * A decoded response, or null when there is nothing (404, bad query). A 503 is retried twice
     * (after 2 and 4 s); a rate limit or outage that remains throws, so the calling job is retried.
     *
     * @return array<string, mixed>|null
     */
    public function get(string $path, array $query = []): ?array
    {
        for ($attempt = 0; ; $attempt++) {
            self::waitForSlot();

            try {
                $response = MetadataHttp::get("https://musicbrainz.org/ws/2/{$path}", $query + ['fmt' => 'json'], ['Accept' => 'application/json']);
            } catch (RequestException $e) {
                if ($e->response->status() === 503 && $attempt < self::BUSY_RETRIES) {
                    Sleep::for(2 * ($attempt + 1))->seconds();

                    continue;
                }
                throw $e;
            }

            return $response->ok() ? $response->json() : null;
        }
    }

    /**
     * Blocks until this server may send its next MusicBrainz request, shared by every process through
     * the cache (Redis in production). Throws LockTimeoutException after a minute in the queue.
     */
    public static function waitForSlot(): void
    {
        Cache::lock(self::SLOT_LOCK, 10)->block(60, function () {
            $wait = (int) Cache::get(self::NEXT_SLOT, 0) - self::nowMs();
            if ($wait > 0) {
                Sleep::for($wait)->milliseconds();
            }
            Cache::put(self::NEXT_SLOT, self::nowMs() + self::SPACING_MS, 60);
        });
    }

    /** A message for a person when a MusicBrainz call failed: "busy" for its rate limit, else the error. */
    public static function failureMessage(\Throwable $e): string
    {
        $busy = $e instanceof LockTimeoutException
            || ($e instanceof RequestException && in_array($e->response->status(), [429, 503], true));

        return $busy
            ? 'MusicBrainz is busy (it allows one request a second, and the library enrichment is using them). Try again in a minute.'
            : 'MusicBrainz did not answer: '.$e->getMessage();
    }

    private static function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    /**
     * Artists matching a name, best first, each with MusicBrainz's `score` (0-100); empty when none.
     *
     * @return list<array{id: string, name: string, score: int}>
     */
    public function searchArtists(string $name, int $limit = 5): array
    {
        $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $name);
        $data = $this->get('artist', ['query' => 'artist:"'.$escaped.'"', 'limit' => $limit]);

        return array_values(array_map(
            fn ($a) => ['id' => $a['id'], 'name' => $a['name'] ?? '', 'score' => (int) ($a['score'] ?? 0)],
            array_filter($data['artists'] ?? [], fn ($a) => !empty($a['id'])),
        ));
    }

    /**
     * Every album and EP release-group of an artist without secondary types (live, compilation, soundtrack ...),
     * paged 100 at a time, or null when MusicBrainz does not know the artist. A rate limit or outage throws.
     * The type filter covers primary types only, so secondary types are filtered here. `release-group-status=website-default`
     * (what the artist page shows) leaves out the unofficial release-groups, which cuts the pages a lot (checked live 2026-10-30:
     * Radiohead 417 album/EP groups, 56 of them bootleg compilations, become 41; Bob Dylan 1034 become 225) without dropping an official album.
     *
     * @return list<array{id: string, title: string, type: string, date: ?string, disambiguation: ?string}>|null
     */
    public function releaseGroups(string $artistMbid): ?array
    {
        $found = [];

        for ($offset = 0; ; $offset += 100) {
            $page = $this->get('release-group', ['artist' => $artistMbid, 'type' => 'album|ep', 'release-group-status' => 'website-default', 'limit' => 100, 'offset' => $offset]);
            if ($page === null) {
                return $offset === 0 ? null : $found;
            }

            $groups = $page['release-groups'] ?? [];
            foreach ($groups as $group) {
                $type = strtolower((string) ($group['primary-type'] ?? ''));
                if (!in_array($type, ['album', 'ep'], true) || !empty($group['secondary-types']) || empty($group['id']) || ($group['title'] ?? '') === '') {
                    continue;
                }
                $found[] = [
                    'id' => $group['id'],
                    'title' => $group['title'],
                    'type' => $type,
                    'date' => ($group['first-release-date'] ?? '') !== '' ? $group['first-release-date'] : null,
                    'disambiguation' => ($group['disambiguation'] ?? '') !== '' ? $group['disambiguation'] : null,
                ];
            }

            if (count($groups) < 100) {
                return $found;
            }
        }
    }

    /**
     * The URL relations of an artist or release group as a map (official, wikidata, wikipedia, discogs,
     * bandcamp, lastfm, spotify, twitter, ...); the first URL of each kind wins.
     *
     * @param  array<int, array<string, mixed>>  $relations
     * @return array<string, string>
     */
    public static function links(array $relations): array
    {
        $links = [];

        foreach ($relations as $relation) {
            $url = $relation['url']['resource'] ?? null;
            if (!$url) {
                continue;
            }

            $host = preg_replace('/^www\./', '', strtolower(parse_url($url, PHP_URL_HOST) ?: ''));
            $key = self::LINK_TYPES[$relation['type'] ?? ''] ?? self::LINK_HOSTS[$host] ?? null;

            if ($key !== null) {
                $links[$key] ??= $url;
            }
        }

        return $links;
    }

    /** The Wikidata id (Q…) in a `links` map, if any. */
    public static function wikidataId(array $links): ?string
    {
        return isset($links['wikidata']) && preg_match('~/(Q\d+)$~', $links['wikidata'], $m) ? $m[1] : null;
    }
}

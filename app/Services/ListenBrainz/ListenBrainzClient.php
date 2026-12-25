<?php

namespace App\Services\ListenBrainz;

use App\Domain\Credentials\ServiceCredentials;
use App\Services\MetadataHttp;
use Illuminate\Http\Client\Response;

/**
 * ListenBrainz (https://listenbrainz.readthedocs.io/en/latest/users/api/index.html): an identifying User-Agent (MetadataHttp sends
 * ours). Used: the global fresh-releases feed, similar artists (labs API), listener counts, tags and an artist's most played songs. The last one refuses visitors without a user token (`401`, seen live 2026-12-25), so it is only called with one (Settings › Services). Checked live 2026-10-30: it works without a token, and answers carry
 * `X-RateLimit-Limit: 30` per window (`X-RateLimit-Reset-In`); we make one call a day, spaced by the `listenbrainz` limiter.
 * A rate limit or outage throws, so the queued job is retried.
 */
class ListenBrainzClient
{
    private const BASE = 'https://api.listenbrainz.org/1';

    private const LABS = 'https://labs.api.listenbrainz.org';

    /** The dataset behind similarArtists(): artists played in the same listening session (the labs API requires naming one). */
    private const SIMILAR_ALGORITHM = 'session_based_days_7500_session_300_contribution_5_threshold_10_limit_100_filter_True_skip_30';

    /**
     * Releases around today, past and upcoming (at most 90 days): one entry per release-group with its artists' MusicBrainz
     * ids. The real body is `{ payload: { releases: [...], total_count } }` (the docs say a plain list; a list is still read).
     * It is big: about 2 MB for 14 days (4,700 releases, most of them singles) and 14 MB for 90 days (33,000), about 75 MB of
     * PHP arrays, so read the shortest window you need. `release_group_primary_type` is missing on about 1% of the rows;
     * `release_group_secondary_type` (one value: Live, Compilation, Soundtrack, Remix ...) is present only when the group has one.
     *
     * @return list<array{release_group_mbid: string, artist_mbids: list<string>, title: string, type: ?string, secondary_type: ?string, date: ?string, artist: ?string}>
     */
    public function freshReleases(int $days = 30): array
    {
        $response = MetadataHttp::get(self::BASE.'/explore/fresh-releases/', ['days' => max(1, min(90, $days)), 'past' => 'true', 'future' => 'true', 'sort' => 'release_date'], ['Accept' => 'application/json']);
        if (!$response->ok()) {
            return [];
        }

        $json = $response->json();
        $rows = is_array($json) && array_is_list($json) ? $json : ($json['payload']['releases'] ?? $json['releases'] ?? []);

        $releases = [];
        foreach ($rows as $row) {
            if (empty($row['release_group_mbid']) || empty($row['artist_mbids'])) {
                continue;
            }
            $releases[] = [
                'release_group_mbid' => (string) $row['release_group_mbid'],
                'artist_mbids' => array_values(array_map('strval', (array) $row['artist_mbids'])),
                'title' => (string) ($row['release_name'] ?? ''),
                'type' => isset($row['release_group_primary_type']) ? strtolower((string) $row['release_group_primary_type']) : null,
                'secondary_type' => isset($row['release_group_secondary_type']) ? strtolower((string) $row['release_group_secondary_type']) : null,
                'date' => $row['release_date'] ?? null,
                'artist' => $row['artist_credit_name'] ?? null,
            ];
        }

        return $releases;
    }

    /**
     * Artists people play together with this one, closest first (at most 100). Checked live 2026-12-25: no token, a plain list of
     * `{ artist_mbid, name, score, ... }` where the score is a count of its own size per artist, so only comparable within one answer.
     *
     * @return list<array{mbid: string, name: string, score: float}>|null null when the request is refused, which is not the same as none
     */
    public function similarArtists(string $mbid): ?array
    {
        $response = MetadataHttp::get(self::LABS.'/similar-artists/json', ['artist_mbids' => $mbid, 'algorithm' => self::SIMILAR_ALGORITHM], ['Accept' => 'application/json']);
        $rows = $response->json();
        if (!$response->ok() || !is_array($rows) || !array_is_list($rows)) {
            return null;
        }

        $artists = [];
        foreach ($rows as $row) {
            if (is_string($row['name'] ?? null) && trim($row['name']) !== '' && !empty($row['artist_mbid'])) {
                $artists[] = ['mbid' => (string) $row['artist_mbid'], 'name' => trim($row['name']), 'score' => max(0.0, (float) ($row['score'] ?? 0))];
            }
        }

        return $artists;
    }

    public static function hasToken(): bool
    {
        return ServiceCredentials::isSet('listenbrainz', 'token');
    }

    public static function isMbid(?string $id): bool
    {
        return preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', (string) $id) === 1;
    }

    /**
     * Listeners and plays by MusicBrainz id; an id ListenBrainz does not count is left out.
     *
     * @param  string  $kind  artist | release-group | recording
     * @param  list<string>  $mbids
     * @return array<string, array{listeners: int, plays: int}>
     */
    public function popularity(string $kind, array $mbids): array
    {
        $field = str_replace('-', '_', $kind).'_mbid';
        $rows = $this->rows($this->request()->post($this->base()."/popularity/{$kind}", [$field.'s' => $mbids]));

        $found = [];
        foreach ($rows as $row) {
            if (isset($row[$field], $row['total_user_count'], $row['total_listen_count'])) {
                $found[strtolower($row[$field])] = ['listeners' => (int) $row['total_user_count'], 'plays' => (int) $row['total_listen_count']];
            }
        }

        return $found;
    }

    /**
     * MusicBrainz' own tags by MusicBrainz id, most votes first; tags voted down are left out.
     *
     * @param  string  $kind  artist | release-group | recording
     * @param  list<string>  $mbids
     * @return array<string, list<string>>
     */
    public function tags(string $kind, array $mbids): array
    {
        $kind = str_replace('-', '_', $kind);
        $rows = $this->rows($this->request()->get($this->base()."/metadata/{$kind}/", [$kind.'_mbids' => implode(',', $mbids), 'inc' => 'tag']));

        $found = [];
        foreach ($rows as $id => $row) {
            // Artists come as a list, the other two keyed by id.
            $tags = array_filter($row['tag'][$kind] ?? [], fn ($tag) => is_string($tag['tag'] ?? null) && ($tag['count'] ?? 0) > 0);
            usort($tags, fn ($a, $b) => $b['count'] <=> $a['count']);
            $found[strtolower((string) ($row['artist_mbid'] ?? $id))] = array_column($tags, 'tag');
        }

        return array_filter($found);
    }

    /**
     * An artist's songs by plays, most played first (often a thousand or more; about 700 bytes each on the wire). Needs a token.
     *
     * @return list<array{name: string, listeners: int, plays: int}>
     */
    public function topRecordings(string $artistMbid): array
    {
        $songs = [];
        foreach ($this->rows($this->request()->get($this->base()."/popularity/top-recordings-for-artist/{$artistMbid}")) as $row) {
            if (is_string($row['recording_name'] ?? null) && $row['recording_name'] !== '') {
                $songs[] = ['name' => $row['recording_name'], 'listeners' => (int) ($row['total_user_count'] ?? 0), 'plays' => (int) ($row['total_listen_count'] ?? 0)];
            }
        }

        return $songs;
    }

    private function base(): string
    {
        return ServiceCredentials::baseUrl('listenbrainz');
    }

    private function request(): \Illuminate\Http\Client\PendingRequest
    {
        $token = ServiceCredentials::value('listenbrainz', 'token');

        return MetadataHttp::request(['Accept' => 'application/json'] + ($token ? ['Authorization' => 'Token '.$token] : []))->timeout(30);
    }

    /** The decoded answer. Anything but a success throws: a refusal must never look like "nothing known". @return array<int|string, mixed> */
    private function rows(Response $response): array
    {
        $rows = $response->throw()->json();
        if (!is_array($rows)) {
            throw new \RuntimeException('ListenBrainz gave an unreadable answer.');
        }

        return array_filter($rows, 'is_array');
    }
}

<?php

namespace App\Domain\Catalogue;

use App\Domain\Artwork\LibraryItemArtwork;
use App\Domain\Availability\Providers;
use App\Domain\Library\LibrarySources;
use App\Domain\Library\Normalizer;
use App\Domain\Library\Rediscover;
use App\Domain\Library\SpotifyImages;
use App\Jobs\LookupSuggestedArtist;
use App\Models\Media\Artist;
use App\Models\Media\PhysicalItem;
use App\Models\Media\SuggestedArtist;
use App\Models\Media\Track;
use App\Models\Play;
use App\Services\ListenBrainz\ListenBrainzClient;
use App\Services\SpotifyTokenService;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * "Artists you don't have yet" (docs/architecture/streaming-discovery.md): ListenBrainz says who is played together with the artists
 * played most, the ones the library has are left out, and Spotify only gives a photo and a page to listen on. Refilled every night;
 * nothing is requested while a page loads. The numbers are in config/discover.php (`suggested_artists`).
 */
final class SuggestedArtists
{
    public function __construct(private readonly ListenBrainzClient $listenbrainz, private readonly SpotifyTokenService $spotify) {}

    /**
     * Reads the similar artists of every seed and replaces the suggestions; dismissed ones stay dismissed.
     *
     * @return int the number of suggestions
     */
    public function refresh(): int
    {
        $seeds = $this->seeds();
        $asked = array_values(array_filter($seeds, fn (array $seed) => $seed['mbid'] !== null));
        $candidates = [];
        $answers = 0;
        foreach ($asked as $seed) {
            $found = $this->similar($seed['mbid']);
            $answers += $found === null ? 0 : 1;

            foreach ($found ?? [] as $similar) {
                $key = Normalizer::artist($similar['name']);
                if ($key === '' || mb_strlen($similar['name']) > 255) {
                    continue;
                }
                $candidates[$key] ??= ['name' => $similar['name'], 'mbid' => $similar['mbid'], 'score' => 0.0, 'seeds' => []];
                $points = $similar['match'] * $seed['weight'];
                $candidates[$key]['score'] += $points;
                $candidates[$key]['seeds'][$seed['name']] = $points;
            }
        }

        if ($asked !== [] && $answers === 0) {
            Log::warning('Suggested artists: ListenBrainz refused every request, the suggestions stay as they are.');

            return SuggestedArtist::whereNull('dismissed_at')->count();
        }

        $candidates = array_diff_key($candidates, array_flip(array_column($seeds, 'key')));
        $candidates = array_diff_key($candidates, array_flip(self::ownedKeys(array_map('strval', array_keys($candidates)))));
        $dismissed = SuggestedArtist::whereNotNull('dismissed_at')->pluck('name_key')->all();
        $candidates = array_diff_key($candidates, array_flip($dismissed));

        uasort($candidates, fn (array $a, array $b) => $b['score'] <=> $a['score']);
        $candidates = array_slice($candidates, 0, (int) config('discover.suggested_artists.keep'), true);

        foreach ($candidates as $key => $candidate) {
            arsort($candidate['seeds']);
            SuggestedArtist::updateOrCreate(['name_key' => (string) $key], [
                'name' => $candidate['name'],
                'mbid' => $candidate['mbid'],
                'score' => round($candidate['score'], 4),
                'seeds' => array_map('strval', array_slice(array_keys($candidate['seeds']), 0, 3)),
            ]);
        }

        SuggestedArtist::whereNull('dismissed_at')->whereNotIn('name_key', array_map('strval', array_keys($candidates)))->delete();
        $this->queueLookups();

        return count($candidates);
    }

    /**
     * The artists played on the most different days lately, topped up with favorite artists. The weight grows with the logarithm
     * of the days, so one artist played every day does not fill the shelf. Only a seed with a MusicBrainz id can be asked about.
     *
     * @return list<array{name: string, key: string, mbid: ?string, weight: float}>
     */
    public function seeds(): array
    {
        $limit = (int) config('discover.suggested_artists.seeds');
        $days = Play::query()->join('tracks', 'tracks.id', '=', 'plays.track_id')
            ->whereNotNull('tracks.artist_id')
            ->where('plays.played_at', '>=', now()->subDays((int) config('discover.suggested_artists.seed_days')))
            ->groupBy('tracks.artist_id')
            ->selectRaw('tracks.artist_id, COUNT(DISTINCT DATE(plays.played_at)) AS play_days')
            ->orderByDesc('play_days')->orderBy('tracks.artist_id')
            ->limit($limit)->pluck('play_days', 'artist_id');

        $favorites = Artist::whereNotNull('favorited_at')->whereNotIn('id', $days->keys())
            ->orderByDesc('favorited_at')->limit(max(0, $limit - $days->count()))->pluck('id');

        $artists = Artist::whereIn('id', $days->keys()->merge($favorites))->get()->keyBy('id');

        $seeds = [];
        foreach ($days->keys()->merge($favorites) as $id) {
            $artist = $artists->get($id);
            $key = Normalizer::artist($artist?->name);
            if ($key !== '' && !isset($seeds[$key])) {
                $seeds[$key] = ['name' => $artist->name, 'key' => $key, 'mbid' => $artist->metaValue('mbid') ?: null, 'weight' => log(1 + max(1, (int) ($days[$id] ?? 1)))];
            }
        }

        return array_values($seeds);
    }

    /**
     * Kept for a while: the list hardly changes, and a retry goes on where it stopped. A refused request is never kept.
     *
     * @return list<array{name: string, mbid: string, match: float}>|null `match` is 1 for the closest artist of the answer
     */
    private function similar(string $mbid): ?array
    {
        $key = 'suggested-artists:listenbrainz:'.$mbid;
        $known = Cache::get($key);
        if (is_array($known)) {
            return $known;
        }

        Sleep::for(1)->second(); // ListenBrainz asks for at most one call a second.
        $rows = $this->listenbrainz->similarArtists($mbid);
        if ($rows === null) {
            return null;
        }

        $rows = array_slice($rows, 0, (int) config('discover.suggested_artists.similar'));
        $top = max([1.0, ...array_column($rows, 'score')]);
        $similar = array_map(fn (array $row) => ['name' => $row['name'], 'mbid' => $row['mbid'], 'match' => $row['score'] / $top], $rows);
        Cache::put($key, $similar, now()->addDays((int) config('discover.suggested_artists.similar_days')));

        return $similar;
    }

    /**
     * Which of these artist keys the household has music of: own files, DLNA or a disc on the shelf. An artist record that only
     * exists because it was streamed or on the radio does not count.
     *
     * @param  list<string>  $keys
     * @return list<string>
     */
    public static function ownedKeys(array $keys): array
    {
        $owned = [];
        foreach (array_chunk($keys, 400) as $chunk) {
            foreach (Providers::ownedLibraries() as $library) {
                $tracks = fn () => LibrarySources::availableFrom(Track::query(), $library);
                $owned[] = $tracks()->join('artists', 'artists.id', '=', 'tracks.artist_id')->whereIn('artists.name_key', $chunk)->distinct()->pluck('artists.name_key')->all();
                $owned[] = $tracks()->join('albums', 'albums.id', '=', 'tracks.album_id')->join('artists', 'artists.id', '=', 'albums.artist_id')
                    ->whereIn('artists.name_key', $chunk)->distinct()->pluck('artists.name_key')->all();
            }
            $owned[] = PhysicalItem::whereIn('artist_key', $chunk)->distinct()->pluck('artist_key')->all();
        }

        return array_values(array_unique(array_merge([], ...$owned)));
    }

    private function queueLookups(): void
    {
        if (!$this->spotify->isConnected()) {
            return;
        }

        SuggestedArtist::whereNull('dismissed_at')->whereNull('spotify_id')
            ->where(fn ($q) => $q->whereNull('spotify_checked_at')->orWhere('spotify_checked_at', '<', now()->subDays(30)))
            ->orderByDesc('score')->get()->each(fn (SuggestedArtist $artist) => LookupSuggestedArtist::dispatch($artist));
    }

    /** One Spotify search: the page to listen on and a photo, only for an artist with the same name. */
    public function lookup(SuggestedArtist $artist): void
    {
        if ($artist->spotify_id !== null || !$this->spotify->isConnected()) {
            return;
        }

        $hits = $this->spotify->makeApiClient()->search('artist:"'.str_replace('"', '', $artist->name).'"', 'artist', ['limit' => 10])['artists']['items'] ?? [];
        foreach ($hits as $hit) {
            if (!empty($hit['id']) && Normalizer::artist($hit['name'] ?? null) === $artist->name_key) {
                $artist->spotify_id = (string) $hit['id'];
                $artist->image_url = SpotifyImages::pick($hit['images'] ?? [], 320);
                break;
            }
        }

        $artist->spotify_checked_at = now();
        $artist->save();
    }

    public static function dismiss(SuggestedArtist $artist, bool $dismissed = true): void
    {
        $artist->dismissed_at = $dismissed ? ($artist->dismissed_at ?? now()) : null;
        $artist->save();
    }

    /**
     * The shelf: a pick of the day from the suggestions, without what the library got since last night.
     *
     * @return list<array<string, mixed>>
     */
    public static function shelf(int $limit, CarbonInterface $now): array
    {
        $rows = SuggestedArtist::whereNull('dismissed_at')->orderByDesc('score')->orderBy('id')->get();
        if ($rows->isEmpty()) {
            return [];
        }

        $owned = array_flip(self::ownedKeys($rows->pluck('name_key')->all()));
        $rows = $rows->reject(fn (SuggestedArtist $a) => isset($owned[$a->name_key]))->values()->all();
        $playable = app(SpotifyTokenService::class)->isConnected();

        return array_map(fn (SuggestedArtist $artist) => self::item($artist, $playable), Rediscover::dailyShuffle($rows, $limit, $now, 'suggested_artists'));
    }

    /** @return array<string, mixed> */
    private static function item(SuggestedArtist $artist, bool $playable): array
    {
        $seeds = array_slice($artist->seeds ?? [], 0, 2);

        return [
            'id' => $artist->id,
            'name' => $artist->name,
            'artwork' => LibraryItemArtwork::forUrl($artist->image_url),
            // Null without a Spotify connection: then there is no page to open and nothing to play.
            'spotify_id' => $playable ? $artist->spotify_id : null,
            'lastfm_url' => 'https://www.last.fm/music/'.rawurlencode($artist->name),
            'reason' => 'Similar to '.implode(' and ', $seeds),
        ];
    }
}

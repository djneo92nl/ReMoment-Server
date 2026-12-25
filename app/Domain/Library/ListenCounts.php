<?php

namespace App\Domain\Library;

use App\Models\Media\Album;
use App\Models\Media\Artist;
use App\Models\Media\Metadata;
use App\Models\Media\Track;
use App\Services\ListenBrainz\ListenBrainzClient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Sleep;

/**
 * How many people listen to an artist, album or track (ListenBrainz), and MusicBrainz' tags with it: asked in bulk by
 * MusicBrainz id, again after 30 days. The numbers Last.fm gave before it closed its API to free keys (December 2026)
 * are kept and shown only while ListenBrainz has none for the record; the two are never mixed, Last.fm has far more users.
 *
 * A record is marked (`listens_checked_at`) only after an answer, so a refused run leaves everything to be asked again.
 */
class ListenCounts
{
    public const LISTENERS = 'listenbrainz_listeners';

    public const PLAYS = 'listenbrainz_listens';

    public const CHECKED = 'listens_checked_at';

    /** Metadata keys of() reads: eager load these for a list. */
    public const METADATA = [self::LISTENERS, self::PLAYS, 'lastfm_listeners', 'lastfm_playcount'];

    private const LABELS = [Enrichment::LISTENBRAINZ => 'ListenBrainz', Enrichment::LASTFM => 'Last.fm'];

    private const REFRESH_DAYS = 30;

    /** Ids per request; the tag lookup is a GET, so its address must stay short. */
    private const BATCH = 50;

    /** Records of each kind per run, and artists whose songs are looked up by name: the rest follows on the next run. */
    private const MAX_RECORDS = 5000;

    private const MAX_ARTISTS = 400;

    /** Starts the mark of a track that could not be looked up by name because there is no ListenBrainz token. */
    private const NO_TOKEN = 'no-token ';

    /** Model => [the metadata key of its MusicBrainz id, ListenBrainz' name for the kind]. */
    private const KINDS = [
        Artist::class => ['mbid', 'artist'],
        Album::class => ['release_group_mbid', 'release-group'],
        Track::class => ['mbid', 'recording'],
    ];

    public function __construct(private readonly ListenBrainzClient $listenbrainz) {}

    /** @return array{listeners: ?int, playcount: ?int, listeners_source: ?string} both numbers from one service */
    public static function of(Artist|Album|Track $model): array
    {
        foreach ([Enrichment::LISTENBRAINZ => [self::LISTENERS, self::PLAYS], Enrichment::LASTFM => ['lastfm_listeners', 'lastfm_playcount']] as $source => [$listeners, $plays]) {
            if (($count = $model->metaInt($listeners)) !== null) {
                return ['listeners' => $count, 'playcount' => $model->metaInt($plays), 'listeners_source' => $source];
            }
        }

        return ['listeners' => null, 'playcount' => null, 'listeners_source' => null];
    }

    public static function label(?string $source): string
    {
        return self::LABELS[$source] ?? '';
    }

    /** How many records are waiting to be asked. */
    public static function pending(): int
    {
        return array_sum(array_map(fn (string $class) => self::due($class)->count(), array_keys(self::KINDS)));
    }

    /** Asks for everything that is due; throws when ListenBrainz refuses or is down. */
    public function refresh(): void
    {
        $byName = [];

        foreach (array_keys(self::KINDS) as $class) {
            $ids = self::due($class)->latest('id')->limit(self::MAX_RECORDS)->pluck('id');
            foreach ($ids->chunk(self::BATCH) as $chunk) {
                array_push($byName, ...$this->ask($class, $chunk->all()));
            }
        }

        $this->byName($byName);
    }

    private static function due(string $class): Builder
    {
        $token = ListenBrainzClient::hasToken();

        return $class::query()
            ->whereHas('metadata', fn ($m) => $m->where('key', self::KINDS[$class][0]))
            ->whereDoesntHave('metadata', fn ($m) => $m->where('key', self::CHECKED)
                ->where('updated_at', '>', now()->subDays(self::REFRESH_DAYS))
                ->when($token, fn ($q) => $q->where('value', 'not like', self::NO_TOKEN.'%')));
    }

    /**
     * @param  class-string<Model>  $class
     * @param  list<int>  $ids
     * @return list<int> the tracks ListenBrainz does not count under this id
     */
    private function ask(string $class, array $ids): array
    {
        [$key, $kind] = self::KINDS[$class];
        /** @var Collection<int, Artist|Album|Track> $records */
        $records = $class::whereIn('id', $ids)->with(['metadata' => fn ($q) => $q->where('key', $key)])->get();
        $mbids = $records->mapWithKeys(fn ($r) => [$r->id => strtolower((string) $r->metaValue($key))])->filter(ListenBrainzClient::isMbid(...));

        $counts = $tags = [];
        if ($mbids->isNotEmpty()) {
            Sleep::for(1)->second(); // ListenBrainz asks for at most one call a second.
            $counts = $this->listenbrainz->popularity($kind, $mbids->unique()->values()->all());
            Sleep::for(1)->second();
            $tags = $this->listenbrainz->tags($kind, $mbids->unique()->values()->all());
        }

        $uncounted = [];
        foreach ($records as $record) {
            $mbid = $mbids[$record->id] ?? null;
            if (!empty($tags[$mbid])) {
                Enrichment::saveTags($record, $tags[$mbid], Enrichment::LISTENBRAINZ);
            }

            if (isset($counts[$mbid])) {
                self::save($record, $counts[$mbid]);
            } elseif ($record instanceof Track) {
                $uncounted[] = $record->id;

                continue;
            }
            self::markChecked($record);
        }

        return $uncounted;
    }

    /**
     * MusicBrainz has several ids for one song and ListenBrainz counts under one of them, so what it does not count by id is
     * looked up by name in the artist's own list. That list needs a ListenBrainz token.
     *
     * @param  list<int>  $trackIds
     */
    private function byName(array $trackIds): void
    {
        $token = ListenBrainzClient::hasToken();
        $artists = 0;

        foreach (collect($trackIds)->chunk(500) as $chunk) {
            foreach (Track::whereIn('id', $chunk)->with('artist')->get()->groupBy('artist_id') as $tracks) {
                $artist = $tracks->first()->artist;
                $mbid = $artist ? strtolower((string) Enrichment::mbid($artist)) : '';
                $songs = [];

                if ($token && ListenBrainzClient::isMbid($mbid)) {
                    if (++$artists > self::MAX_ARTISTS) {
                        return;
                    }
                    Sleep::for(1)->second();
                    foreach ($this->listenbrainz->topRecordings($mbid) as $song) {
                        $name = Normalizer::track($song['name']);
                        if ($song['listeners'] > ($songs[$name]['listeners'] ?? -1)) {
                            $songs[$name] = $song;
                        }
                    }
                }

                foreach ($tracks as $track) {
                    if ($song = $songs[Normalizer::track($track->name)] ?? null) {
                        self::save($track, $song);
                    }
                    self::markChecked($track, $token ? '' : self::NO_TOKEN);
                }
            }
        }
    }

    /** @param  array{listeners: int, plays: int}  $counts */
    private static function save(Model $record, array $counts): void
    {
        Enrichment::save($record, self::LISTENERS, (string) $counts['listeners'], 'int', Enrichment::LISTENBRAINZ);
        Enrichment::save($record, self::PLAYS, (string) $counts['plays'], 'int', Enrichment::LISTENBRAINZ);
    }

    private static function markChecked(Model $record, string $prefix = ''): void
    {
        Enrichment::save($record, self::CHECKED, $prefix.now()->toIso8601String(), 'string', Enrichment::LISTENBRAINZ);
    }
}

<?php

namespace Tests\Feature;

use App\Domain\Library\Enrichment;
use App\Domain\Library\ListenCounts;
use App\Jobs\EnrichArtistListenBrainz;
use App\Jobs\FetchListenCounts;
use App\Models\Media\Album;
use App\Models\Media\Artist;
use App\Models\Media\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/** Similar artists, listener counts and tags from ListenBrainz, which replaced Last.fm. */
class ListenBrainzEnrichmentTest extends TestCase
{
    use RefreshDatabase;

    private const ARTIST = 'a74b1b7f-71a5-4011-9441-d0b5e4122711';

    private const GROUP = 'b1392450-e666-3926-a536-22c65f834433';

    private const SONG = '9e2ad5bc-c6f9-40d2-a36f-3122ee2072a3';

    private const OTHER = '11111111-2222-3333-4444-555555555555';

    private Artist $artist;

    private Album $album;

    private Track $counted;

    private Track $uncounted;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        config(['metadata.listenbrainz_token' => null]);

        $this->artist = Artist::create(['name' => 'Radiohead', 'source' => 'files']);
        $this->album = Album::create(['artist_id' => $this->artist->id, 'name' => 'OK Computer', 'source' => 'files']);
        $track = fn (string $name) => Track::create(['artist_id' => $this->artist->id, 'album_id' => $this->album->id, 'name' => $name, 'source' => 'files', 'external_id' => $name]);
        [$this->counted, $this->uncounted] = [$track('Karma Police'), $track('No Surprises')];
        Enrichment::save($this->artist, 'mbid', self::ARTIST, 'string', Enrichment::MUSICBRAINZ);
        Enrichment::save($this->album, 'release_group_mbid', self::GROUP, 'string', Enrichment::MUSICBRAINZ);
        Enrichment::save($this->counted, 'mbid', self::SONG, 'string', Enrichment::MUSICBRAINZ);
        Enrichment::save($this->uncounted, 'mbid', self::OTHER, 'string', Enrichment::MUSICBRAINZ);
    }

    private function fakeListenBrainz(): void
    {
        $count = fn (string $key, string $id, ?int $plays, ?int $users) => [$key => $id, 'total_listen_count' => $plays, 'total_user_count' => $users];
        Http::fake([
            '*/popularity/artist' => Http::response([$count('artist_mbid', self::ARTIST, 1000, 50)]),
            '*/popularity/release-group' => Http::response([$count('release_group_mbid', self::GROUP, 500, 40)]),
            '*/popularity/recording' => Http::response([$count('recording_mbid', self::SONG, 90, 9), $count('recording_mbid', self::OTHER, null, null)]),
            '*/metadata/artist/*' => Http::response([['artist_mbid' => self::ARTIST, 'tag' => ['artist' => [['tag' => 'shoegaze', 'count' => 1], ['tag' => 'art rock', 'count' => 9], ['tag' => 'polka', 'count' => 0]]]]]),
            '*/metadata/release_group/*' => Http::response([self::GROUP => ['tag' => ['release_group' => [['tag' => 'dream pop', 'count' => 2]]]]]),
            '*/metadata/recording/*' => Http::response([self::SONG => ['tag' => []]]),
            '*/top-recordings-for-artist/*' => Http::response([
                ['recording_name' => 'No Surprises', 'total_listen_count' => 70, 'total_user_count' => 7],
                ['recording_name' => 'No Surprises', 'total_listen_count' => 5, 'total_user_count' => 2],
            ]),
        ]);
    }

    public function test_counts_and_tags_come_in_bulk_and_are_asked_once(): void
    {
        $this->fakeListenBrainz();

        FetchListenCounts::dispatchSync();

        $details = $this->artist->fresh()->details();
        $this->assertSame([50, 1000, 'listenbrainz'], [$details['listeners'], $details['playcount'], $details['listeners_source']]);
        $this->assertSame(['Art Rock', 'Shoegaze'], $details['tags'], 'most votes first, voted down left out');
        $this->assertSame(['Art Rock', 'Shoegaze'], $this->artist->genres(), 'tags stand in while there are no genres');
        $this->assertSame(40, $this->album->fresh()->details()['listeners']);
        $this->assertSame(['Dream Pop'], $this->album->fresh()->details()['tags']);
        $this->assertSame(9, $this->counted->fresh()->details()['listeners']);
        $this->assertNull($this->uncounted->fresh()->details()['listeners']);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'top-recordings'));
        $this->assertSame(0, ListenCounts::pending());

        $this->travel(31)->days();
        $this->assertSame(4, ListenCounts::pending(), 'asked again after a month');
    }

    public function test_with_a_token_the_other_tracks_are_found_by_name(): void
    {
        $this->fakeListenBrainz();
        FetchListenCounts::dispatchSync();

        config(['metadata.listenbrainz_token' => 'secret-token']);
        $this->assertSame(1, ListenCounts::pending(), 'only the track that could not be looked up by name');
        $this->travel(2)->seconds();   // the limiter lets one job a second through
        FetchListenCounts::dispatchSync();

        $this->assertSame([7, 70], array_slice(array_values(ListenCounts::of($this->uncounted->fresh())), 0, 2), 'the best counted recording of that name');
        $this->assertSame(0, ListenCounts::pending());
        Http::assertSent(fn ($r) => str_contains($r->url(), 'top-recordings') && $r->hasHeader('Authorization', 'Token secret-token'));
    }

    public function test_a_refusal_throws_and_marks_nothing(): void
    {
        Http::fake(['*' => Http::response(['code' => 401, 'error' => 'you need to provide an Auth token'], 401)]);

        try {
            FetchListenCounts::dispatchSync();
            $this->fail('Expected the refusal to be thrown.');
        } catch (RequestException) {
        }
        $this->assertSame(4, ListenCounts::pending());

        $this->travel(2)->seconds();
        $refused = null;
        try {
            EnrichArtistListenBrainz::dispatchSync($this->artist);
        } catch (\RuntimeException $e) {
            $refused = $e->getMessage();
        }
        $this->assertStringContainsString('refused', (string) $refused);
        $this->assertFalse(Enrichment::isDone($this->artist, Enrichment::LISTENBRAINZ));
    }

    public function test_similar_artists_replace_the_ones_lastfm_gave_which_stay_until_then(): void
    {
        Enrichment::save($this->artist, 'similar_artists', json_encode(['Old']), 'json', Enrichment::LASTFM);
        $this->assertSame(['Old'], $this->artist->similarArtists());
        Http::fake(['labs.api.listenbrainz.org/*' => Http::response([['artist_mbid' => self::OTHER, 'name' => 'Muse', 'score' => 9]])]);

        EnrichArtistListenBrainz::dispatchSync($this->artist);

        $this->assertSame(['Muse'], $this->artist->similarArtists());
        $this->assertTrue(Enrichment::isDone($this->artist, Enrichment::LISTENBRAINZ));
    }

    public function test_an_earlier_lastfm_count_is_shown_only_without_a_listenbrainz_one(): void
    {
        Enrichment::save($this->artist, 'lastfm_listeners', '1200', 'int', Enrichment::LASTFM);
        Enrichment::save($this->artist, 'lastfm_playcount', '99000', 'int', Enrichment::LASTFM);
        $this->assertSame(['listeners' => 1200, 'playcount' => 99000, 'listeners_source' => 'lastfm'], ListenCounts::of($this->artist->fresh()));

        Enrichment::save($this->artist, ListenCounts::LISTENERS, '50', 'int', Enrichment::LISTENBRAINZ);
        $this->assertSame(['listeners' => 50, 'playcount' => null, 'listeners_source' => 'listenbrainz'], ListenCounts::of($this->artist->fresh()), 'never a number of each');
    }

    public function test_the_daily_command_queues_the_counts_and_the_dry_run_does_not(): void
    {
        Queue::fake();
        $this->artisan('library:enrich --only=metadata --dry-run')->expectsOutputToContain('4 record(s) are due for listener counts')->assertSuccessful();
        Queue::assertNotPushed(FetchListenCounts::class);

        $this->artisan('library:enrich --only=metadata')->assertSuccessful();
        Queue::assertPushed(FetchListenCounts::class, 1);
        Queue::assertPushed(EnrichArtistListenBrainz::class);
    }
}

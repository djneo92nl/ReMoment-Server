<?php

namespace Tests\Feature;

use App\Domain\Catalogue\SuggestedArtists;
use App\Domain\Library\Enrichment;
use App\Jobs\LookupSuggestedArtist;
use App\Jobs\RefreshSuggestedArtists;
use App\Livewire\DiscoverHub;
use App\Mcp\Servers\ReMomentServer;
use App\Mcp\Tools;
use App\Models\Device;
use App\Models\Media\Album;
use App\Models\Media\Artist;
use App\Models\Media\PhysicalItem;
use App\Models\Media\SuggestedArtist;
use App\Models\Media\Track;
use App\Models\Play;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Livewire\Livewire;
use Tests\Support\FakesSpotify;
use Tests\Support\MakesLibraryTracks;
use Tests\TestCase;

/** "Artists you don't have yet": the scoring, what is left out, the shelf and dismissing (docs/architecture/streaming-discovery.md). */
class SuggestedArtistsTest extends TestCase
{
    use FakesSpotify, MakesLibraryTracks, RefreshDatabase;

    /** @var array<string, list<array{0: string, 1: float}>> what ListenBrainz answers per artist */
    private array $similar = [];

    private bool $refused = false;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        Cache::flush();
        Sleep::fake();
        $this->disconnectSpotify();

        Http::fake(['labs.api.listenbrainz.org/*' => function ($request) {
            if ($this->refused) {
                return Http::response(['error' => 'no'], 403);
            }
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $name = substr($query['artist_mbids'], strlen('mbid-'));

            return Http::response(array_map(fn ($r) => ['name' => $r[0], 'artist_mbid' => 'mbid-'.$r[0], 'score' => (int) ($r[1] * 10000)], $this->similar[$name] ?? []));
        }]);
    }

    private function artist(string $name, array $extra = []): Artist
    {
        $artist = Artist::create(['name' => $name] + $extra);
        Enrichment::save($artist, 'mbid', 'mbid-'.$name, 'string', Enrichment::MUSICBRAINZ);

        return $artist;
    }

    /** An own artist, played on this many different days. */
    private function played(string $name, int $days): Artist
    {
        $artist = $this->artist($name, ['source' => 'files']);
        $track = $this->makeLibraryTrack(Album::create(['artist_id' => $artist->id, 'name' => $name.' LP', 'source' => 'files']), $name.' song');
        $device = Device::first() ?? Device::factory()->create();
        for ($i = 1; $i <= $days; $i++) {
            Play::create(['device_id' => $device->id, 'track_id' => $track->id, 'played_at' => now()->subDays($i)]);
        }

        return $artist;
    }

    private function refresh(): void
    {
        app(SuggestedArtists::class)->refresh();
    }

    public function test_an_artist_close_to_several_played_ones_ranks_first_with_the_reason(): void
    {
        $this->played('Radiohead', 10);
        $this->played('Feist', 4);
        $this->similar = [
            'Radiohead' => [['Shared', 0.6], ['Only Radiohead', 0.7], ['Feist', 0.9]],
            'Feist' => [['Radiohead', 0.9], ['Shared', 0.6]],
        ];

        $this->refresh();

        $this->assertSame(['Shared', 'Only Radiohead'], SuggestedArtist::orderByDesc('score')->pluck('name')->all(), 'a played artist is never suggested');
        $item = collect($this->getJson('/api/library/discover?sections=suggested_artists')->assertOk()->json('data.0.items'))->firstWhere('name', 'Shared');
        $this->assertSame('Similar to Radiohead and Feist', $item['reason']);
        $this->assertNull($item['spotify_id']);
        $this->assertSame('https://www.last.fm/music/Shared', $item['lastfm_url']);
    }

    public function test_owned_artists_are_left_out_but_a_streamed_one_stays(): void
    {
        $this->played('Radiohead', 3);
        $this->played('Owned', 0);
        PhysicalItem::create(['artist' => 'On Vinyl', 'title' => 'LP', 'medium' => 'vinyl']);
        $streamed = Artist::create(['name' => 'Streamed']);
        $album = Album::create(['artist_id' => $streamed->id, 'name' => 'Heard once']);
        Track::create(['artist_id' => $streamed->id, 'album_id' => $album->id, 'name' => 'Hit', 'source' => 'spotify', 'external_id' => 'spotify:track:1']);
        $this->similar = ['Radiohead' => [['Owned', 0.9], ['On Vinyl', 0.9], ['Streamed', 0.5]]];

        $this->refresh();
        $this->assertSame(['Streamed'], SuggestedArtist::pluck('name')->all());

        // Bought since last night: gone from the shelf at once.
        $this->makeLibraryTrack($album, 'Ripped');
        $this->assertSame([], SuggestedArtists::shelf(18, now()));
    }

    public function test_a_favorite_artist_is_a_start_without_history(): void
    {
        $this->artist('Loved', ['favorited_at' => now()]);
        $this->similar = ['Loved' => [['Neighbour', 0.8]]];

        $this->refresh();
        $this->assertSame(['Neighbour'], SuggestedArtist::pluck('name')->all());
    }

    public function test_a_refresh_replaces_suggestions_and_keeps_dismissed_ones_away(): void
    {
        $this->played('Radiohead', 3);
        $this->similar = ['Radiohead' => [['One', 0.9], ['Two', 0.8]]];
        $this->refresh();

        $one = SuggestedArtist::where('name', 'One')->first();
        $this->putJson("/api/library/suggested-artists/{$one->id}/dismissed", ['dismissed' => true])->assertOk()->assertExactJson(['dismissed' => true]);

        Cache::flush();
        $this->similar = ['Radiohead' => [['One', 0.9], ['Three', 0.8]]];
        $this->refresh();

        $this->assertEqualsCanonicalizing(['One', 'Three'], SuggestedArtist::pluck('name')->all(), 'Two is gone, One is remembered as dismissed');
        $this->assertSame(['Three'], array_column(SuggestedArtists::shelf(18, now()), 'name'));

        ReMomentServer::tool(Tools\Catalogue::class, ['action' => 'undismiss_artist', 'id' => $one->id])->assertOk();
        $this->assertCount(2, SuggestedArtists::shelf(18, now()));
        $this->putJson("/api/library/suggested-artists/{$one->id}/dismissed", ['dismissed' => true, 'client' => 'token'])->assertStatus(403);
    }

    public function test_listenbrainz_is_asked_once_per_artist_in_two_weeks(): void
    {
        $this->played('Radiohead', 3);
        $this->similar = ['Radiohead' => [['One', 0.9]]];
        $this->refresh();
        $this->refresh();

        Http::assertSentCount(1);
    }

    public function test_a_refusal_is_not_remembered_and_keeps_the_shelf(): void
    {
        $this->played('Radiohead', 3);
        SuggestedArtist::create(['name' => 'Earlier', 'name_key' => 'earlier', 'score' => 1, 'seeds' => ['Radiohead']]);
        $this->similar = ['Radiohead' => [['One', 0.9]]];

        $this->refused = true;
        $this->refresh();
        $this->assertSame(['Earlier'], SuggestedArtist::pluck('name')->all());

        $this->refused = false;
        $this->refresh();
        $this->assertSame(['One'], SuggestedArtist::pluck('name')->all());
    }

    public function test_spotify_gives_the_page_and_photo_of_an_artist_with_the_same_name(): void
    {
        $api = $this->connectSpotify();
        $this->played('Radiohead', 3);
        $this->similar = ['Radiohead' => [['One', 0.9]]];
        $this->refresh();
        Queue::assertPushed(LookupSuggestedArtist::class, 1);

        $api->shouldReceive('search')->once()->andReturn(['artists' => ['items' => [
            ['id' => 'other12345', 'name' => 'One Direction', 'images' => []],
            ['id' => 'one1234567', 'name' => 'One', 'images' => [['url' => 'https://i.scdn.co/one', 'width' => 640]]],
        ]]]);
        $one = SuggestedArtist::first();
        app()->call([new LookupSuggestedArtist($one), 'handle']);

        $this->assertSame(['one1234567', 'https://i.scdn.co/one'], [$one->fresh()->spotify_id, $one->fresh()->image_url]);
        Livewire::test(DiscoverHub::class)->assertSee('Artists you don\'t have yet')->assertSeeHtml('/external/spotify/artists/one1234567')
            ->call('dismissArtist', $one->id)->assertDontSee('Artists you don\'t have yet');
    }

    public function test_the_shelf_is_not_for_client_tokens_and_the_command_queues(): void
    {
        SuggestedArtist::create(['name' => 'One', 'name_key' => 'one', 'score' => 1, 'seeds' => ['Radiohead']]);
        $this->assertSame('external_artist', $this->getJson('/api/library/discover?sections=suggested_artists')->assertOk()->json('data.0.kind'));
        $this->assertSame([], $this->getJson('/api/library/discover?sections=suggested_artists&client=x')->json('data') ?? []);

        $this->artisan('catalogue:suggest-artists')->assertSuccessful();
        Queue::assertPushed(RefreshSuggestedArtists::class, 1);
    }
}

<?php

namespace Tests\Feature;

use App\Domain\Catalogue\WantedTracks;
use App\Domain\Device\State;
use App\Jobs\LookupWantedTrack;
use App\Livewire\Catalogue;
use App\Livewire\ExternalAlbum;
use App\Mcp\Servers\ReMomentServer;
use App\Mcp\Tools;
use App\Models\Device;
use App\Models\DeviceMeta;
use App\Models\Media\Artist;
use App\Models\Media\WantedTrack;
use App\Support\SelectedDevice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery;
use SpotifyWebAPI\SpotifyWebAPI;
use Tests\Support\FakeLibraryPlaybackDriver;
use Tests\Support\FakesSpotify;
use Tests\Support\MakesLibraryTracks;
use Tests\TestCase;

/** Wished songs can be listened to: their Spotify id, playing one and playing all (docs/architecture/streaming-discovery.md). */
class WishlistPlaybackTest extends TestCase
{
    use FakesSpotify, MakesLibraryTracks, RefreshDatabase;

    private const URI = 'spotify:track:4uLU6hMCjMI75M1A2tKUQC';

    private Device $device;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        Cache::flush();
        FakeLibraryPlaybackDriver::reset();
        $this->device = Device::factory()->inState(State::Playing)->create(['device_name' => 'Kitchen', 'device_driver' => FakeLibraryPlaybackDriver::class]);
        DeviceMeta::create(['device_id' => $this->device->id, 'key' => 'spotify_connect_name', 'value' => 'Kitchen Connect']);
    }

    private function api(): SpotifyWebAPI
    {
        $api = Mockery::mock(SpotifyWebAPI::class);
        $api->shouldReceive('getMyDevices')->andReturn(['devices' => [['id' => 'connect-1', 'name' => 'Kitchen Connect']]]);
        $api->shouldReceive('shuffle')->andReturn(true);

        return $this->connectSpotify($api);
    }

    private function hit(string $id, string $name, string $artist): array
    {
        return ['id' => $id, 'name' => $name, 'artists' => [['name' => $artist]]];
    }

    public function test_a_wish_from_a_spotify_page_keeps_its_id_and_needs_no_lookup(): void
    {
        $this->api();

        Livewire::test(ExternalAlbum::class, ['provider' => 'spotify', 'albumId' => ''])
            ->call('toggleWant', ['title' => 'Song', 'artist' => 'Band', 'spotify_id' => '4uLU6hMCjMI75M1A2tKUQC']);

        $this->assertSame(self::URI, WantedTrack::first()->spotify_uri);
        Queue::assertNotPushed(LookupWantedTrack::class);
    }

    public function test_a_malformed_id_is_never_stored(): void
    {
        $this->assertNull(WantedTracks::wish('Band', 'Song', spotifyUri: 'spotify:track:x?y=1')->spotify_uri);
        $this->postJson('/api/library/wanted-tracks', ['artist' => 'Band', 'title' => 'Song', 'spotify_uri' => 'spotify:album:abc'])->assertStatus(422);
    }

    public function test_any_other_wish_is_looked_up_and_only_an_exact_match_is_stored(): void
    {
        $api = $this->api();
        $song = WantedTracks::wish('The Band', 'Song (Remastered 2011)');
        Queue::assertPushed(LookupWantedTrack::class, 1);

        $api->shouldReceive('search')->once()->andReturn(['tracks' => ['items' => [
            $this->hit('wrongartist', 'Song', 'Tribute Band'), $this->hit('wrongtitle', 'Song Two', 'The Band'), $this->hit('right', 'Song', 'The Band'),
        ]]]);
        app()->call([new LookupWantedTrack($song), 'handle']);

        $this->assertSame('spotify:track:right', $song->fresh()->spotify_uri);
        $this->assertNotNull($song->fresh()->spotify_checked_at);
    }

    public function test_the_nightly_command_backfills_and_retries_after_thirty_days(): void
    {
        WantedTrack::create(['artist' => 'A', 'title' => 'Never checked', 'wanted_at' => now()]);
        WantedTrack::create(['artist' => 'B', 'title' => 'Checked', 'wanted_at' => now(), 'spotify_checked_at' => now()->subDays(5)]);
        WantedTrack::create(['artist' => 'C', 'title' => 'Checked long ago', 'wanted_at' => now(), 'spotify_checked_at' => now()->subDays(31)]);
        WantedTrack::create(['artist' => 'D', 'title' => 'Owned', 'wanted_at' => now(), 'fulfilled_at' => now()]);

        $this->disconnectSpotify();
        $this->artisan('catalogue:wanted-tracks')->assertSuccessful();
        Queue::assertNothingPushed();

        $this->api();
        $this->artisan('catalogue:wanted-tracks')->assertSuccessful();
        Queue::assertPushed(LookupWantedTrack::class, 2);
    }

    public function test_play_all_plays_newest_first_and_counts_what_it_skipped(): void
    {
        $api = $this->api();
        WantedTrack::create(['artist' => 'A', 'title' => 'Old', 'wanted_at' => now()->subDay(), 'spotify_uri' => 'spotify:track:old']);
        WantedTrack::create(['artist' => 'B', 'title' => 'New', 'wanted_at' => now(), 'spotify_uri' => 'spotify:track:new']);
        WantedTrack::create(['artist' => 'C', 'title' => 'Unknown', 'wanted_at' => now()]);
        WantedTrack::create(['artist' => 'D', 'title' => 'Owned', 'wanted_at' => now(), 'fulfilled_at' => now(), 'spotify_uri' => 'spotify:track:owned']);

        $api->shouldReceive('play')->twice()->with('connect-1', ['uris' => ['spotify:track:new', 'spotify:track:old']])->andReturn(true);

        $this->postJson("/api/devices/{$this->device->id}/library/play-wishlist")->assertOk()->assertExactJson(['status' => 'ok', 'queued' => 2, 'skipped' => 1]);

        ReMomentServer::tool(Tools\PlayFromLibrary::class, ['device_id' => $this->device->id, 'type' => 'wishlist'])->assertOk()->assertSee('skipped');
    }

    public function test_one_song_plays_the_librarys_copy_before_spotify(): void
    {
        $api = $this->api();
        $artist = Artist::create(['name' => 'Band']);
        $own = $this->makeLibraryTrack(null, 'Song', artistId: $artist->id);
        $linked = WantedTrack::create(['artist' => 'Band', 'title' => 'Song', 'wanted_at' => now(), 'track_id' => $own->id, 'spotify_uri' => self::URI]);
        $streamed = WantedTrack::create(['artist' => 'Band', 'title' => 'Other', 'wanted_at' => now(), 'spotify_uri' => self::URI]);
        $url = "/api/devices/{$this->device->id}/library/play-wishlist";

        $api->shouldReceive('play')->once()->with('connect-1', ['uris' => [self::URI]])->andReturn(true);

        $this->postJson($url, ['song_id' => $linked->id])->assertOk();
        $this->postJson($url, ['song_id' => $streamed->id])->assertOk();
    }

    public function test_nothing_to_play_and_client_devices_are_refused(): void
    {
        $this->api();
        $song = WantedTrack::create(['artist' => 'C', 'title' => 'Unknown', 'wanted_at' => now()]);
        $url = "/api/devices/{$this->device->id}/library/play-wishlist";

        $this->postJson($url)->assertStatus(422)->assertJsonPath('error', 'not_playable');
        $this->postJson($url, ['song_id' => $song->id])->assertStatus(422)->assertJsonPath('error', 'not_playable');
        $this->postJson($url, ['client' => 'token'])->assertStatus(403);
    }

    public function test_the_wishlist_page_plays_and_says_what_it_left_out(): void
    {
        $api = $this->api();
        $found = WantedTrack::create(['artist' => 'A', 'title' => 'Found', 'wanted_at' => now(), 'spotify_uri' => self::URI]);
        $absent = WantedTrack::create(['artist' => 'B', 'title' => 'Absent', 'wanted_at' => now(), 'spotify_checked_at' => now()]);

        Livewire::test(Catalogue::class)->assertSeeHtml('play-song-'.$found->id)->assertDontSeeHtml('play-song-'.$absent->id)
            ->assertSee('Not found on Spotify')->call('playSongs')->assertSee('Pick a player');

        $this->mock(SelectedDevice::class, fn ($mock) => $mock->shouldReceive('device')->andReturn($this->device));
        $api->shouldReceive('play')->once()->andReturn(true);
        Livewire::test(Catalogue::class)->call('playSongs')->assertSee('Playing 1 of 2 songs.');
    }

    public function test_without_spotify_there_is_no_play_button(): void
    {
        $this->disconnectSpotify();
        $song = WantedTrack::create(['artist' => 'A', 'title' => 'Found', 'wanted_at' => now(), 'spotify_uri' => self::URI]);

        Livewire::test(Catalogue::class)->assertSee('Found')->assertDontSeeHtml('play-song-'.$song->id)->assertDontSeeHtml('play-wishlist');
    }
}

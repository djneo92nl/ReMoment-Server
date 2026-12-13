<?php

namespace Tests\Feature\Api;

use App\Domain\Device\DeviceCache;
use App\Domain\Device\State;
use App\Domain\Media\AlbumData;
use App\Domain\Media\ArtistData;
use App\Domain\Media\NowPlaying;
use App\Domain\Media\Radio;
use App\Domain\Media\Source;
use App\Domain\Media\TrackData;
use App\Models\Client;
use App\Models\Device;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** `now_playing` (NowPlayingSummary) on the device lists: from the cache only, nothing heavy (docs/reference/rest-api.md). */
class DeviceListNowPlayingTest extends TestCase
{
    use RefreshDatabase;

    private function playing(NowPlaying $nowPlaying, State $state = State::Playing): Device
    {
        $device = Device::factory()->create();
        DeviceCache::updateState($device->id, $state);
        DeviceCache::updateNowPlaying($device->id, $nowPlaying);

        return $device;
    }

    public function test_a_track_is_summarised(): void
    {
        $device = $this->playing(new NowPlaying(
            track: new TrackData(id: 'spotify:track:1', name: 'Teardrop', source: 'spotify', artist: new ArtistData(name: 'Massive Attack'), duration: 330),
            album: new AlbumData(name: 'Mezzanine'),
            state: 'playing',
            position: 42,
            type: 'music',
            platform: 'media',
            source: new Source(name: 'Spotify'),
        ));

        $this->getJson('/api/devices')->assertOk()
            ->assertJsonPath('data.0.id', $device->id)
            ->assertJsonPath('data.0.now_playing.kind', 'track')
            ->assertJsonPath('data.0.now_playing.title', 'Teardrop')
            ->assertJsonPath('data.0.now_playing.subtitle', 'Massive Attack')
            ->assertJsonPath('data.0.now_playing.album', 'Mezzanine')
            ->assertJsonPath('data.0.now_playing.source', 'Spotify')
            ->assertJsonPath('data.0.now_playing.library', 'spotify')
            ->assertJsonPath('data.0.now_playing.position', 42)
            ->assertJsonPath('data.0.now_playing.duration', 330)
            ->assertJsonPath('data.0.now_playing.artwork.kind', 'source');
    }

    public function test_it_carries_none_of_the_heavy_fields(): void
    {
        $this->playing(new NowPlaying(
            track: new TrackData(name: 'Teardrop', artist: new ArtistData(name: 'Massive Attack'), duration: 330, meta: ['x' => 'y']),
            platform: 'media',
        ));

        $summary = $this->getJson('/api/devices')->json('data.0.now_playing');

        $this->assertSame(['kind', 'title', 'subtitle', 'album', 'artwork', 'source', 'library', 'position', 'duration'], array_keys($summary));
    }

    public function test_a_radio_station_is_summarised_by_its_name_and_genre(): void
    {
        $this->playing(new NowPlaying(
            track: new TrackData(name: 'Artist - Song'),
            platform: 'radio',
            radio: new Radio(name: 'Radio 1', genre: 'Pop'),
        ));

        $this->getJson('/api/devices')
            ->assertJsonPath('data.0.now_playing.kind', 'radio')
            ->assertJsonPath('data.0.now_playing.title', 'Radio 1')
            ->assertJsonPath('data.0.now_playing.subtitle', 'Pop')
            ->assertJsonPath('data.0.now_playing.album', null)
            ->assertJsonPath('data.0.now_playing.library', 'radio')
            ->assertJsonPath('data.0.now_playing.position', null)
            ->assertJsonPath('data.0.now_playing.artwork.kind', 'radio');
    }

    public function test_an_input_is_summarised_by_its_source_name(): void
    {
        $this->playing(new NowPlaying(type: 'video', platform: 'media', source: new Source(name: 'HDMI 2', sourceType: 'HDMI')));

        $this->getJson('/api/devices')
            ->assertJsonPath('data.0.now_playing.kind', 'source')
            ->assertJsonPath('data.0.now_playing.title', 'HDMI 2')
            ->assertJsonPath('data.0.now_playing.subtitle', null)
            ->assertJsonPath('data.0.now_playing.library', null);
    }

    public function test_it_is_null_in_standby_unreachable_or_without_a_cache_entry(): void
    {
        $track = fn () => new NowPlaying(track: new TrackData(name: 'Stale'), platform: 'media');
        $standby = $this->playing($track(), State::Standby);
        $unreachable = $this->playing($track(), State::Unreachable);
        $empty = Device::factory()->create();
        DeviceCache::updateState($empty->id, State::Playing);

        $rows = collect($this->getJson('/api/devices')->assertOk()->json('data'))->keyBy('id');

        foreach ([$standby, $unreachable, $empty] as $device) {
            $this->assertArrayHasKey('now_playing', $rows[$device->id]);
            $this->assertNull($rows[$device->id]['now_playing']);
        }
    }

    public function test_the_detail_keeps_its_full_now_playing(): void
    {
        $device = $this->playing(new NowPlaying(track: new TrackData(name: 'Teardrop', artist: new ArtistData(name: 'Massive Attack')), platform: 'media', position: 7));

        $this->getJson("/api/devices/{$device->id}")
            ->assertJsonPath('data.now_playing.track.name', 'Teardrop')
            ->assertJsonPath('data.now_playing.position', 7)
            ->assertJsonMissingPath('data.now_playing.title');
    }

    public function test_the_client_device_list_has_it_too(): void
    {
        $device = $this->playing(new NowPlaying(track: new TrackData(name: 'Teardrop', artist: new ArtistData(name: 'Massive Attack')), platform: 'media'));
        $client = Client::create([
            'status' => 'approved',
            'type' => 'multi',
            'registration_token' => Client::generateToken(),
            'api_token' => Client::generateToken(),
        ]);
        $client->devices()->attach($device->id);

        $this->getJson("/api/clients/{$client->api_token}/devices")
            ->assertOk()
            ->assertJsonPath('devices.0.now_playing.title', 'Teardrop')
            ->assertJsonPath('devices.0.now_playing.subtitle', 'Massive Attack');
    }
}

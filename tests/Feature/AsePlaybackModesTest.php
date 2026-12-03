<?php

namespace Tests\Feature;

use App\Domain\Device\Cache\Modes;
use App\Domain\Device\DeviceCache;
use App\Domain\Device\DeviceCapabilities;
use App\Domain\Device\PlaybackModes;
use App\Domain\Device\RepeatMode;
use App\Domain\Device\State;
use App\Events\Device\PlaybackModesUpdated;
use App\Integrations\BangOlufsen\Ase\MusicPlayerDriver;
use App\Integrations\BangOlufsen\Ase\Services\DeviceListener;
use App\Integrations\BangOlufsen\Ase\VideoPlayerDriver;
use App\Integrations\Common\UnsupportedOperationException;
use App\Models\Device;
use App\Models\Media\Album;
use App\Models\Media\Artist;
use App\Models\Media\Metadata;
use App\Models\Media\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\Support\FakeAseConnector;
use Tests\TestCase;

/**
 * Queue jump, seek, shuffle and repeat on an ASE speaker. The answers are the ones the BeoSound Moment gave on
 * 2026-12-03 (docs/architecture/ase-moment-features.md): the queue reports `random` and `repeat`, only the
 * `List/Shuffle` and `List/Repeat` toggles change them, PlayPointer takes the item id and a position in seconds.
 */
class AsePlaybackModesTest extends TestCase
{
    use RefreshDatabase;

    private const QUEUE = 'BeoZone/Zone/PlayQueue?offset=0&count=0';

    /** @return array{0: MusicPlayerDriver, 1: FakeAseConnector} */
    private function ase(string $random = 'off', string $repeat = 'off', string $playing = 'plid-1'): array
    {
        $device = Device::factory()->create(['ip_address' => '10.0.0.20', 'device_driver' => MusicPlayerDriver::class, 'device_driver_name' => 'ASE', 'device_product_type' => 'BeoSound Moment']);
        DeviceCache::updateState($device->id, State::Playing);
        $driver = $device->driver;
        $driver->deviceApi = $api = new FakeAseConnector;
        $api->seed(self::QUEUE, ['playQueue' => ['playNowId' => $playing, 'random' => $random, 'repeat' => $repeat]]);

        return [$driver, $api];
    }

    /** A toggle POST steps the value in the queue to the next of $cycle, as the speaker does. */
    private function toggles(FakeAseConnector $api, string $path, string $field, array $cycle): void
    {
        $api->onPut($path, function ($body, FakeAseConnector $api) use ($field, $cycle) {
            $queue = $api->route(self::QUEUE);
            $at = array_search($queue['playQueue'][$field], $cycle, true);
            $queue['playQueue'][$field] = $cycle[($at + 1) % count($cycle)];
            $api->replace(self::QUEUE, $queue);
        });
    }

    private function track(string $name, string $url): Track
    {
        $artist = Artist::firstOrCreate(['name' => 'Nirvana']);
        $album = Album::firstOrCreate(['name' => 'Unplugged', 'artist_id' => $artist->id]);
        $track = Track::create(['album_id' => $album->id, 'artist_id' => $artist->id, 'external_id' => uniqid('dlna:', true), 'name' => $name, 'source' => 'dlna', 'duration' => 200]);
        Metadata::create(['metadatable_type' => Track::class, 'metadatable_id' => $track->id, 'key' => 'dlna_url', 'value' => $url, 'type' => 'url', 'source' => 'dlna:1']);

        return $track;
    }

    public function test_every_ase_music_model_reports_the_four_capabilities_and_a_tv_box_does_not(): void
    {
        foreach (['BeoSound Moment', 'BeoSound Essence', 'Beoplay M5', 'Beoplay M3'] as $product) {
            $device = Device::factory()->create(['device_driver' => MusicPlayerDriver::class, 'device_driver_name' => 'ASE', 'device_product_type' => $product]);

            $this->assertEqualsCanonicalizing(['seek', 'queue_jump', 'shuffle', 'repeat'], array_intersect(['seek', 'queue_jump', 'shuffle', 'repeat'], DeviceCapabilities::for($device)), $product);
        }

        $v1 = Device::factory()->create(['device_driver' => VideoPlayerDriver::class, 'device_driver_name' => 'ASE', 'device_product_type' => 'Beoplay V1']);
        $this->assertSame([], array_intersect(['seek', 'queue_jump', 'shuffle', 'repeat'], DeviceCapabilities::for($v1)));
    }

    public function test_the_modes_are_read_from_the_queue(): void
    {
        [$driver] = $this->ase('random', 'repeatAll');
        $this->assertTrue($driver->getPlaybackModes()->equals(new PlaybackModes(true, RepeatMode::All)));

        [$driver, $api] = $this->ase('off', 'repeatCurrentItem');
        $this->assertTrue($driver->getPlaybackModes()->equals(new PlaybackModes(false, RepeatMode::One)));

        $api->seed(self::QUEUE, ['playQueue' => []]);
        $this->assertTrue($driver->getPlaybackModes()->equals(new PlaybackModes(null, null)));
    }

    public function test_seek_sends_seconds_with_the_id_of_the_playing_item(): void
    {
        [$driver, $api] = $this->ase(playing: 'plid-7');

        $driver->seek(30);

        $this->assertSame('POST BeoZone/Zone/PlayQueue/PlayPointer', array_values(array_filter($api->requests, fn ($r) => str_starts_with($r, 'POST')))[0]);
        $this->assertSame(['playPointer' => ['playQueueItemId' => 'plid-7', 'position' => 30]], $api->bodies[0]);
    }

    public function test_seek_needs_a_playing_queue_item_and_a_positive_position(): void
    {
        [$driver, $api] = $this->ase(playing: '');

        try {
            $driver->seek(10);
            $this->fail('Nothing plays, so nothing can be sought in.');
        } catch (UnsupportedOperationException) {
            $this->assertSame([], $api->bodies, 'nothing is sent');
        }

        $this->expectException(\InvalidArgumentException::class);
        $driver->seek(-1);
    }

    public function test_jump_goes_to_the_queue_item_at_the_listed_position(): void
    {
        $this->track('One', 'http://dlna.test/1.flac');
        $this->track('Two', 'http://dlna.test/2.flac');
        [$driver, $api] = $this->ase();
        $items = [
            ['id' => 'plid-11', 'track' => ['dlna' => ['url' => 'http://dlna.test/unknown.flac']]],
            ['id' => 'plid-12', 'track' => ['dlna' => ['url' => 'http://dlna.test/1.flac']]],
            ['id' => 'plid-13', 'track' => ['dlna' => ['url' => 'http://dlna.test/2.flac']]],
        ];
        $api->seed('BeoZone/Zone/PlayQueue?offset=1&count=1000', ['playQueue' => ['playQueueItem' => $items]]);

        $driver->skipToQueuePosition(2);

        // up-next position 2 is plid-13: plid-11 is not in the library and is not counted, as in getUpNext()
        $this->assertSame(['playPointer' => ['playQueueItemId' => 'plid-13']], $api->bodies[0]);

        $this->expectException(\InvalidArgumentException::class);
        $driver->skipToQueuePosition(3);
    }

    public function test_shuffle_toggles_once_when_it_differs_and_not_at_all_when_it_does_not(): void
    {
        [$driver, $api] = $this->ase('off');
        $this->toggles($api, 'BeoZone/Zone/List/Shuffle', 'random', ['off', 'random']);

        $driver->setShuffle(false);
        $this->assertSame([], $api->bodies, 'already off: no toggle');

        $driver->setShuffle(true);
        $this->assertCount(1, $api->bodies);
        $this->assertSame('random', $api->route(self::QUEUE)['playQueue']['random']);
    }

    public function test_repeat_all_is_one_toggle_and_repeat_one_is_refused_where_the_cycle_has_none(): void
    {
        [$driver, $api] = $this->ase(repeat: 'off');
        $this->toggles($api, 'BeoZone/Zone/List/Repeat', 'repeat', ['off', 'repeatAll']);

        $driver->setRepeat(RepeatMode::All);
        $this->assertSame('repeatAll', $api->route(self::QUEUE)['playQueue']['repeat']);
        $this->assertCount(1, $api->bodies);

        // the Moment's cycle is off, repeatAll: asking for one ends where it started
        try {
            $driver->setRepeat(RepeatMode::One);
            $this->fail('This cycle has no repeat-one.');
        } catch (UnsupportedOperationException) {
            $this->assertSame('repeatAll', $api->route(self::QUEUE)['playQueue']['repeat'], 'put back where it was');
        }
    }

    public function test_repeat_one_is_reached_where_the_cycle_has_it(): void
    {
        [$driver, $api] = $this->ase(repeat: 'off');
        $this->toggles($api, 'BeoZone/Zone/List/Repeat', 'repeat', ['off', 'repeatAll', 'repeatCurrentItem']);

        $driver->setRepeat(RepeatMode::One);

        $this->assertSame('repeatCurrentItem', $api->route(self::QUEUE)['playQueue']['repeat']);
        $this->assertCount(2, $api->bodies);
    }

    public function test_a_speaker_that_ignores_the_toggle_is_not_toggled_forever(): void
    {
        [$driver, $api] = $this->ase('off');
        $api->ignoreWrites = true;

        try {
            $driver->setShuffle(true);
            $this->fail('The speaker never changed.');
        } catch (UnsupportedOperationException) {
            $this->assertLessThanOrEqual(3, count($api->bodies));
        }
    }

    public function test_the_listener_announces_a_changed_mode_once(): void
    {
        Event::fake([PlaybackModesUpdated::class]);
        [$driver, $api] = $this->ase('random', 'off');
        $listener = new class('http://example.test', $driver) extends DeviceListener
        {
            public function __construct(string $url, private readonly MusicPlayerDriver $driver)
            {
                parent::__construct($url);
            }

            protected function driverFor(string $deviceId): mixed
            {
                return $this->driver;
            }

            public function notify(array $payload, string $id): void
            {
                $this->applyNotification($payload, $id);
            }
        };
        $id = (string) $driver->device->id;
        $notification = ['notification' => ['type' => 'PLAY_QUEUE_CHANGED', 'data' => ['revision' => 9, 'playQueueId' => 'music']]];

        $listener->notify($notification, $id);
        Event::assertDispatchedTimes(PlaybackModesUpdated::class, 1);
        Event::assertDispatched(PlaybackModesUpdated::class, fn ($e) => $e->modes->shuffle === true && $e->modes->repeat === RepeatMode::Off);

        // the cache listener is faked, so say it was stored, then the same queue again says nothing new
        Modes::put($driver->device->id, new PlaybackModes(true, RepeatMode::Off));
        $listener->notify($notification, $id);
        Event::assertDispatchedTimes(PlaybackModesUpdated::class, 1);
    }
}

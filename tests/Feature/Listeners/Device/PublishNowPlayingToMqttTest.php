<?php

namespace Tests\Feature\Listeners\Device;

use App\Domain\Artwork\SourceLogo;
use App\Domain\Media\AlbumData;
use App\Domain\Media\ArtistData;
use App\Domain\Media\NowPlaying;
use App\Domain\Media\Radio;
use App\Domain\Media\Source;
use App\Domain\Media\TrackData;
use App\Events\Device\NowPlayingUpdated;
use App\Listeners\Device\PublishNowPlayingToMqtt;
use App\Services\MqttService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class PublishNowPlayingToMqttTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_publishes_now_playing_data_to_mqtt()
    {
        $deviceId = '1';
        $trackName = 'Bohemian Rhapsody';
        $artistName = 'Queen';

        $track = new TrackData(name: $trackName, artist: new ArtistData(name: $artistName), duration: 354);
        $nowPlaying = new NowPlaying(track: $track, album: new AlbumData(name: 'A Night at the Opera'));

        // A track without an image gets the generated music-note logo.
        $this->mock(MqttService::class, function (MockInterface $mock) use ($deviceId, $trackName, $artistName) {
            $mock->shouldReceive('publish')
                ->once()
                ->with("remoment/player/{$deviceId}/data", Mockery::on(function (string $json) use ($trackName, $artistName) {
                    $payload = json_decode($json, true);

                    return $payload['track'] === $trackName
                        && $payload['artist'] === $artistName
                        && $payload['album'] === 'A Night at the Opera'
                        && $payload['duration'] === 354
                        && $payload['artwork']['kind'] === 'source'
                        && str_contains($payload['artwork']['proxy_320'], md5(SourceLogo::url('music')));
                }), 0, true);
        });

        $event = new NowPlayingUpdated($deviceId, $nowPlaying, 'media');
        $listener = app(PublishNowPlayingToMqtt::class);
        $listener->handle($event);
    }

    public function test_a_station_or_input_change_with_an_identical_payload_is_still_published(): void
    {
        $this->mock(MqttService::class, function (MockInterface $mock) {
            $mock->shouldReceive('publish')->times(3)->with('remoment/player/7/data', Mockery::type('string'), 0, true);
        });
        $listener = app(PublishNowPlayingToMqtt::class);
        $station = fn (string $name) => new NowPlaying(track: new TrackData(name: 'Live'), platform: 'radio', radio: new Radio(name: $name));

        $listener->publish(7, $station('Radio 1'));
        $listener->publish(7, $station('Radio 1')); // same: skipped
        $listener->publish(7, $station('Radio 2')); // another station, same /data fields
        $listener->publish(7, new NowPlaying(source: new Source(name: 'HDMI 1', sourceType: 'HDMI')));
    }
}

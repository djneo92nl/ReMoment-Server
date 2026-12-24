<?php

namespace App\Integrations\BangOlufsen\Ase\Services;

use App\Domain\Artwork\LibraryArtwork;
use App\Domain\Device\Cache\Modes;
use App\Domain\Device\Cache\MultiRoom;
use App\Domain\Device\DeviceCache;
use App\Domain\Device\ListenerStatus;
use App\Domain\Device\PlaybackModes;
use App\Domain\Device\State;
use App\Domain\Library\DlnaTrackLookup;
use App\Domain\Library\LibraryIdentity;
use App\Domain\Media\AlbumData;
use App\Domain\Media\ArtistData;
use App\Domain\Media\NowPlaying;
use App\Domain\Media\Radio;
use App\Domain\Media\Source;
use App\Domain\Media\TrackData;
use App\Events\Device\MultiRoomUpdated;
use App\Events\Device\NowPlayingEnded;
use App\Events\Device\NowPlayingUpdated;
use App\Events\Device\PlaybackModesUpdated;
use App\Events\Device\ProgressUpdated;
use App\Events\Device\VolumeUpdated;
use App\Integrations\BangOlufsen\Ase\MusicPlayerDriver;
use App\Integrations\Common\ListenerBackoff;
use App\Integrations\Contracts\DeviceListenerInterface;
use App\Integrations\Contracts\MultiRoomStatusInterface;
use App\Models\Device;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\Log;

class DeviceListener implements DeviceListenerInterface
{
    protected string $url;

    public static function forDevice(Device $device): ?static
    {
        return new static('http://'.$device->ip_address.':8080/BeoNotify/Notifications');
    }

    protected Client $http;

    public function __construct(string $url)
    {
        $this->url = $url;
        $this->http = new Client([
            'timeout' => 0,        // allow hanging
            'read_timeout' => 0,   // allow streaming
            'stream' => true,
        ]);
    }

    public function listen(string $deviceId)
    {
        $backoff = new ListenerBackoff;

        DeviceCache::updateState($deviceId, State::Unreachable);

        while (true) {
            DeviceCache::markListenerAlive($deviceId);

            $hadError = false;

            try {
                $response = $this->http->get($this->url, ['stream' => true]);
                $body = $response->getBody();

                // Connection established — device is reachable. Assume standby until
                // a playing event arrives.
                DeviceCache::updateState($deviceId, State::Standby);
                ListenerStatus::recovered($deviceId);

                $this->startKeepAlive($deviceId);

                $buffer = '';
                $lastMultiRoomCheck = 0;
                $this->refreshMultiRoom($deviceId);
                $this->refreshModes($deviceId);

                while (!$body->eof()) {
                    $chunk = $body->read(1024);

                    if ($chunk === '') {
                        usleep(100000);

                        // continue;
                    }

                    $buffer .= $chunk;

                    // Notifications are separated by \r\n\r\n (empty line)
                    while (strpos($buffer, "\r\n\r\n") !== false) {
                        [$json, $buffer] = explode("\r\n\r\n", $buffer, 2);

                        $json = trim($json);

                        if ($json === '') {
                            continue;
                        }

                        $decoded = json_decode($json, true);
                        if ($decoded !== null) {
                            $this->applyNotification($decoded, $deviceId);
                        }
                    }

                    DeviceCache::markListenerAlive($deviceId);

                    // Joining or leaving a session doesn't show in the notifications we read: look now and then.
                    if (time() - $lastMultiRoomCheck >= self::MULTIROOM_CHECK_SECONDS) {
                        $lastMultiRoomCheck = time();
                        $this->refreshMultiRoom($deviceId);
                    }
                }
            } catch (\Throwable $e) {
                $hadError = true;
                ListenerStatus::error($deviceId, $e);
                Log::error("ASE listener [{$deviceId}] error: {$e->getMessage()}", [
                    'exception' => $e,
                    'url' => $this->url,
                ]);
            } finally {
                $this->stopKeepAlive();
                DeviceCache::forgetListener($deviceId);
                MultiRoom::forget((int) $deviceId);
                DeviceCache::updateState($deviceId, State::Unreachable);
            }

            sleep($backoff->next($hadError));
        }

    }

    private const MULTIROOM_CHECK_SECONDS = 5;

    private const KEEPALIVE_SECONDS = 4;

    /**
     * An idle speaker sends nothing for minutes and the stream read blocks, so neither the listener heartbeat (10 s)
     * nor the cached state (1 h) would be renewed and the UI showed a working device as unavailable. A timer signal
     * renews both whether or not a read returns.
     */
    private function startKeepAlive(string $deviceId): void
    {
        if (!function_exists('pcntl_alarm')) {
            return;
        }

        pcntl_async_signals(true);
        pcntl_signal(SIGALRM, function () use ($deviceId) {
            DeviceCache::markListenerAlive($deviceId);
            DeviceCache::updateState((int) $deviceId, DeviceCache::hasState((int) $deviceId) ? DeviceCache::getState((int) $deviceId) : State::Standby);
            pcntl_alarm(self::KEEPALIVE_SECONDS);
        });
        pcntl_alarm(self::KEEPALIVE_SECONDS);
    }

    private function stopKeepAlive(): void
    {
        if (function_exists('pcntl_alarm')) {
            pcntl_alarm(0);
        }
    }

    /** Reads the device's multiroom role and announces it when it changed. */
    protected function refreshMultiRoom(string $deviceId): void
    {
        try {
            $driver = Device::find($deviceId)?->driver;
            if (!($driver instanceof MultiRoomStatusInterface)) {
                return;
            }

            $status = $driver->getMultiRoomStatus();
            if (MultiRoom::get((int) $deviceId)?->toArray() !== $status->toArray()) {
                event(new MultiRoomUpdated($deviceId, $status));
            }
        } catch (\Throwable $e) {
            Log::debug("ASE listener [{$deviceId}] multiroom status failed: {$e->getMessage()}");
        }
    }

    /**
     * Reads shuffle and repeat from the play queue and announces them when they changed (the speaker reports them only
     * there, and signals every change, also a toggle, with PLAY_QUEUE_CHANGED). A model whose driver has no play queue is skipped.
     */
    protected function refreshModes(string $deviceId): void
    {
        try {
            $driver = $this->driverFor($deviceId);
            if (!($driver instanceof MusicPlayerDriver)) {
                return;
            }

            $read = $driver->getPlaybackModes();
            $current = Modes::get((int) $deviceId);
            $modes = new PlaybackModes($read->shuffle, $read->repeat, $current->liked);

            if (!$modes->equals($current)) {
                event(new PlaybackModesUpdated(deviceId: $deviceId, modes: $modes));
            }
        } catch (\Throwable $e) {
            Log::debug("ASE listener [{$deviceId}] play queue modes failed: {$e->getMessage()}");
        }
    }

    protected function driverFor(string $deviceId): mixed
    {
        return Device::find($deviceId)?->driver;
    }

    protected function applyNotification(array $payload, string $deviceId): void
    {
        $n = $payload['notification'];
        $data = $n['data'] ?? [];

        switch ($n['type']) {
            case 'NOW_PLAYING_NET_RADIO':
                event(new NowPlayingUpdated(
                    deviceId: $deviceId,
                    nowPlaying: $this->parseNetRadio($data),
                    sourceType: 'radio',
                    timestamp: isset($n['timestamp']) ? (int) $n['timestamp'] : null,
                ));
                break;

            case 'NOW_PLAYING_STORED_MUSIC':
                event(new NowPlayingUpdated(
                    deviceId: $deviceId,
                    nowPlaying: $this->parseStoredMusic($this->withLibraryNames($data, $deviceId)),
                    sourceType: 'music',
                ));
                break;
            case 'NOW_PLAYING_ENDED':
                DeviceCache::updateState($deviceId, State::Standby);
                event(new NowPlayingEnded(deviceId: $deviceId));

                break;
            case 'VOLUME':
                event(new VolumeUpdated(
                    deviceId: $deviceId,
                    volume: $data['speaker']['level'],
                    muted: isset($data['speaker']['muted']) ? (bool) $data['speaker']['muted'] : null,
                ));
                break;
            case 'SOURCE':
                if ($data === []) {
                    event(new NowPlayingEnded(deviceId: $deviceId));
                } else {
                    event(new NowPlayingUpdated(
                        deviceId: $deviceId,
                        nowPlaying: $this->parseSource($data),
                        sourceType: 'media',
                    ));
                }
                break;
            case 'PLAY_QUEUE_CHANGED':
                $this->refreshModes($deviceId);
                break;
            case 'PROGRESS_INFORMATION':
                if (($data['state'] ?? '') === 'stop') {
                    break;
                }
                event(new ProgressUpdated(deviceId: $deviceId, progress: $data['position'] ?? 0));
                break;
        }
    }

    public function parseNetRadio(array $payload): NowPlaying
    {
        $radio = new Radio(
            name: $payload['name'],
            images: $payload['image'],
            id: $payload['stationId'] ?? $payload['id'] ?? null,
        );

        if (str_contains($payload['liveDescription'], ' - ')) {
            $artist = new ArtistData(name: explode(' - ', $payload['liveDescription'])[0]);

            $track = new TrackData(
                name: explode(' - ', $payload['liveDescription'])[1],
                artist: $artist,
                images: $payload['image']
            );

            $nowPlaying = new NowPlaying(
                track: $track,
                type: 'music',
                platform: 'radio',
                radio: $radio,
            );
        } else {
            $nowPlaying = new NowPlaying(
                track: new TrackData(
                    name: $payload['liveDescription'], images: $payload['image']
                ),
                radio: $radio
            );
        }

        return $nowPlaying;

    }

    public function parseStoredMusic(array $payload): NowPlaying
    {
        $artist = new ArtistData(name: $payload['artist']);
        [$trackImages, $albumImages] = $this->withLibraryCovers($payload);
        $album = new AlbumData(name: $payload['album'], images: $albumImages, artist: $artist);
        $source = null;
        $meta = [];
        $trackId = isset($payload['trackId']) ? urldecode($payload['trackId']) : null;
        if ($trackId && str_contains($trackId, 'spotify:')) {
            $source = 'spotify';
            $meta['spotifyId'] = $trackId;
        }

        if (isset($payload['sampleRate'])) {
            $meta['sampleRate'] = $payload['sampleRate'];
        }

        if (isset($payload['bitDepth'])) {
            $meta['bitDepth'] = $payload['bitDepth'];
        }

        $track = new TrackData(
            name: $payload['name'],
            source: $source,
            artist: $artist,
            duration: $payload['duration'],
            images: $trackImages,
            meta: $meta
        );

        $nowPlaying = new NowPlaying(
            track: $track,
            album: $album,
            type: 'music',
            platform: 'media',
        );

        return $nowPlaying;
    }

    /**
     * Fills an empty artist or album of a stored-music notification from the library. The speaker refuses both on a
     * DLNA queue item, so it only knows them when it reads them from the stream's own tags, and often reports ''. The
     * queue item it names still has our stream URL, which leads to the track.
     */
    private function withLibraryNames(array $payload, string $deviceId): array
    {
        $payload['artist'] ??= '';
        $payload['album'] ??= '';
        $itemId = $payload['playQueueItemId'] ?? '';

        if ($itemId === '' || ($payload['artist'] !== '' && $payload['album'] !== '')) {
            return $payload;
        }

        try {
            $driver = $this->driverFor($deviceId);
            $url = $driver instanceof MusicPlayerDriver ? $driver->playingItemUrl($itemId) : null;
            $track = $url ? DlnaTrackLookup::byUrl($url) : null;
        } catch (\Throwable $e) {
            Log::debug("ASE listener [{$deviceId}] library lookup of the playing item failed: {$e->getMessage()}");

            return $payload;
        }

        $payload['artist'] = $payload['artist'] ?: ($track?->artist?->name ?? '');
        $payload['album'] = $payload['album'] ?: ($track?->album?->name ?? '');

        return $payload;
    }

    /**
     * The track and album images of a stored-music notification. A DLNA track starts without any
     * (the player only has its stream URL), so the cover comes from the library's copy of it.
     *
     * @return array{0: array, 1: array}
     */
    private function withLibraryCovers(array $payload): array
    {
        $trackImages = $payload['trackImage'] ?? [];
        $albumImages = $payload['albumImage'] ?? [];

        if ($trackImages || $albumImages) {
            return [$trackImages, $albumImages];
        }

        try {
            $track = LibraryIdentity::lookupTrack($payload['artist'], $payload['album'] ?? null, $payload['name'], null, null, $payload['duration'] ?? null);
            $cover = $track ? (LibraryArtwork::coverUrl($track->images) ?? LibraryArtwork::coverUrl($track->album?->images)) : null;
        } catch (\Throwable $e) {
            Log::debug("ASE listener: library cover lookup failed: {$e->getMessage()}");
            $cover = null;
        }

        return $cover ? [[$cover], [$cover]] : [[], []];
    }

    protected function parseSource(mixed $data): NowPlaying
    {
        $source = new Source(
            name: $data['primaryExperience']['source']['friendlyName'],
            category: $data['primaryExperience']['source']['category'],
            jid: $data['primaryExperience']['source']['id'],
            sourceType: $data['primaryExperience']['source']['sourceType']['type'],
            connector: $data['primaryExperience']['source']['sourceType']['connector'] ?? '',
        );

        $nowPlaying = new NowPlaying(
            type: 'video',
            platform: 'media',
            source: $source
        );

        return $nowPlaying;
    }
}

<?php

namespace App\Providers;

use App\Domain\Library\IdAliases;
use App\Domain\Library\LibraryCache;
use App\Events\Device\BatteryUpdated;
use App\Events\Device\DeviceStateChanged;
use App\Events\Device\MultiRoomUpdated;
use App\Events\Device\NowPlayingEnded;
use App\Events\Device\NowPlayingUpdated;
use App\Events\Device\PlaybackModesUpdated;
use App\Events\Device\ProgressUpdated;
use App\Events\Device\QueueUpdated;
use App\Events\Device\VolumeUpdated;
use App\Listeners\Device\ClosePlaybackHistory;
use App\Listeners\Device\DispatchArtworkProcessing;
use App\Listeners\Device\EnforceVolumeLimit;
use App\Listeners\Device\HoldOwnModesWhileSpotifyRouted;
use App\Listeners\Device\PublishBatteryToMqtt;
use App\Listeners\Device\PublishModesToMqtt;
use App\Listeners\Device\PublishMultiRoomToMqtt;
use App\Listeners\Device\PublishNowPlayingToMqtt;
use App\Listeners\Device\PublishProgressToMqtt;
use App\Listeners\Device\PublishQueueToMqtt;
use App\Listeners\Device\PublishStateToMqtt;
use App\Listeners\Device\PublishVolumeToMqtt;
use App\Listeners\Device\RecordPlaybackPosition;
use App\Listeners\Device\StorePlaybackHistory;
use App\Listeners\Device\SwitchToDefaultSource;
use App\Listeners\Device\SyncGroupMirror;
use App\Listeners\Device\SyncNowPlayingDataWithState;
use App\Listeners\Device\TrackSubDeviceLinks;
use App\Listeners\Device\UpdateDeviceCache;
use App\Services\MqttService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(MqttService::class);
        $this->app->bind(\App\Domain\Push\PushSender::class, \App\Domain\Push\WebPushSender::class);
        $this->app->scoped(\App\Support\SelectedDevice::class);
        $this->app->scoped(\App\Domain\Owner\CurrentOwner::class);
        $this->app->scoped(\App\Domain\Artwork\ArtworkEntryMemo::class);
        $this->app->scoped(\App\Domain\Library\IdAliases::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->bindLibraryIds();

        // Queues that can be paused without restarting a worker, and the last-finished time per queue (docs/architecture/queue-management.md).
        $this->app['queue']->addConnector('redis', fn () => new \App\Queue\PausableRedisConnector($this->app['redis']));
        $this->app['queue']->addConnector('database', fn () => new \App\Queue\PausableDatabaseConnector($this->app['db']));
        Event::listen([\Illuminate\Queue\Events\JobProcessed::class, \Illuminate\Queue\Events\JobFailed::class], \App\Domain\Health\QueueProgress::class);

        // A SQLite file on a bind mount or network share corrupts (Control profile): say so in the log, once a day.
        if (config('database.default') === 'sqlite' && !$this->app->runningUnitTests()) {
            \App\Domain\Profile\SqliteGuard::logOnce();
        }

        // MusicBrainz asks for at most one request per second; shared by every enrichment worker.
        RateLimiter::for('musicbrainz', fn () => Limit::perSecond(1));
        // ListenBrainz asks for at most one call a second.
        RateLimiter::for('listenbrainz', fn () => Limit::perSecond(1));
        // TheAudioDB's free key allows about 30 requests a minute, Discogs 60 with a token.
        RateLimiter::for('audiodb', fn () => Limit::perMinute(25));
        RateLimiter::for('discogs', fn () => Limit::perMinute(50));
        // LRCLIB has no published limit but answers 503 when hammered; one request a second, shared by every worker.
        RateLimiter::for('lrclib', fn () => Limit::perSecond(1));

        // Spotify answers 429 for a few seconds' worth of bursts; Last.fm allows about 5 requests a second per key.
        RateLimiter::for('spotify', fn () => Limit::perSecond(3));
        RateLimiter::for('lastfm', fn () => Limit::perSecond(4));

        // Writes to the library tables mark the cached library overviews stale (LibraryCache).
        Event::listen(QueryExecuted::class, fn (QueryExecuted $query) => LibraryCache::observe($query->sql));

        Event::listen(NowPlayingUpdated::class, [UpdateDeviceCache::class, 'handle']);
        Event::listen(NowPlayingUpdated::class, TrackSubDeviceLinks::class);
        Event::listen(NowPlayingUpdated::class, [StorePlaybackHistory::class, 'handle']);
        Event::listen(NowPlayingUpdated::class, PublishNowPlayingToMqtt::class);
        Event::listen(NowPlayingUpdated::class, DispatchArtworkProcessing::class);
        // After UpdateDeviceCache: it reads the cache those events just wrote.
        Event::listen(NowPlayingUpdated::class, SyncGroupMirror::class);

        Event::listen(ProgressUpdated::class, UpdateDeviceCache::class);
        Event::listen(ProgressUpdated::class, PublishProgressToMqtt::class);
        Event::listen(ProgressUpdated::class, SyncGroupMirror::class);
        Event::listen(ProgressUpdated::class, RecordPlaybackPosition::class); // the resume position of long tracks and episodes (8.3)
        Event::listen(NowPlayingEnded::class, UpdateDeviceCache::class);
        Event::listen(NowPlayingEnded::class, TrackSubDeviceLinks::class);
        Event::listen(NowPlayingEnded::class, [ClosePlaybackHistory::class, 'handle']);
        Event::listen(NowPlayingEnded::class, RecordPlaybackPosition::class);
        // First: a device above its volume limit is set back (VolumeLimits); the report itself still goes on.
        Event::listen(VolumeUpdated::class, EnforceVolumeLimit::class);
        Event::listen(VolumeUpdated::class, UpdateDeviceCache::class);
        Event::listen(VolumeUpdated::class, PublishVolumeToMqtt::class);
        Event::listen(BatteryUpdated::class, UpdateDeviceCache::class);
        Event::listen(BatteryUpdated::class, PublishBatteryToMqtt::class);
        // Must stay first: it holds back a speaker's own modes while Spotify is routed to it.
        Event::listen(PlaybackModesUpdated::class, HoldOwnModesWhileSpotifyRouted::class);
        Event::listen(PlaybackModesUpdated::class, UpdateDeviceCache::class);
        Event::listen(PlaybackModesUpdated::class, PublishModesToMqtt::class);

        Event::listen(QueueUpdated::class, PublishQueueToMqtt::class);

        Event::listen(MultiRoomUpdated::class, UpdateDeviceCache::class);
        Event::listen(MultiRoomUpdated::class, PublishMultiRoomToMqtt::class);
        // The state goes out first: RecordDeviceEvent recomputes the health of the whole fleet, which takes seconds.
        Event::listen(DeviceStateChanged::class, PublishStateToMqtt::class);
        Event::listen(DeviceStateChanged::class, SyncNowPlayingDataWithState::class);
        Event::listen(DeviceStateChanged::class, \App\Listeners\Device\RecordDeviceEvent::class);
        Event::listen(DeviceStateChanged::class, SwitchToDefaultSource::class);
        Event::listen(DeviceStateChanged::class, TrackSubDeviceLinks::class);
        Event::listen(DeviceStateChanged::class, SyncGroupMirror::class);

        // Scene triggers: a device changed state or source (docs/api/scenes.md).
        Event::listen(NowPlayingUpdated::class, [\App\Listeners\Device\TriggerScenes::class, 'handleNowPlaying']);
        Event::listen(DeviceStateChanged::class, [\App\Listeners\Device\TriggerScenes::class, 'handleState']);

        // Home Assistant discovery (opt-in): playback events, and the client and device entities that follow the records.
        Event::listen(NowPlayingUpdated::class, [\App\Listeners\Device\PublishHomeAssistantEvents::class, 'handleNowPlaying']);
        Event::listen(DeviceStateChanged::class, [\App\Listeners\Device\PublishHomeAssistantEvents::class, 'handleState']);
        \App\Models\Client::saved(fn (\App\Models\Client $client) => \App\Domain\HomeAssistant\Hooks::client($client));
        \App\Models\Client::deleted(fn () => \App\Domain\HomeAssistant\Hooks::clientDeleted());
        \App\Models\Device::saved(fn (\App\Models\Device $device) => $device->wasRecentlyCreated || $device->wasChanged('device_name') ? \App\Domain\HomeAssistant\Hooks::device() : null);
        \App\Models\Device::deleted(fn () => \App\Domain\HomeAssistant\Hooks::device());
    }

    /**
     * Route parameters {artist} {album} {track} {playlist}: an id that `library:merge-duplicates` merged away resolves to
     * the surviving record (IdAliases). A plain page GET redirects to the canonical URL (301); the API and other
     * methods serve the survivor. DELETE never follows an alias: a stale id must not remove the record it became.
     */
    private function bindLibraryIds(): void
    {
        $plural = ['artist' => 'artists', 'album' => 'albums', 'track' => 'tracks', 'playlist' => 'playlists', 'catalogue_album' => 'catalogue'];

        foreach (IdAliases::MODELS as $entity => $class) {
            Route::bind($entity, function (string $value) use ($entity, $class, $plural) {
                $request = request();

                if (ctype_digit($value) && $class::query()->whereKey($value)->exists()) {
                    return $class::query()->find($value);
                }

                $notFound = (new ModelNotFoundException)->setModel($class, [$value]);
                if ($request->isMethod('DELETE') || !ctype_digit($value)) {
                    throw $notFound;
                }

                $id = app(IdAliases::class)->resolve($entity, (int) $value);
                if ($id === (int) $value) {
                    throw $notFound;
                }

                if ($request->isMethod('GET') && !$request->is('api/*', 'stream/*')) {
                    $path = preg_replace('#/'.$plural[$entity].'/'.$value.'(?=/|$|\.)#', '/'.$plural[$entity].'/'.$id, $request->getPathInfo(), 1);
                    $query = $request->getQueryString();

                    throw new HttpResponseException(redirect()->to($request->getSchemeAndHttpHost().$path.($query ? '?'.$query : ''), 301));
                }

                return $class::query()->findOrFail($id);
            });
        }
    }
}

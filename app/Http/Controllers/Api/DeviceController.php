<?php

namespace App\Http\Controllers\Api;

use App\Domain\Artwork\LibraryItemArtwork;
use App\Domain\Catalogue\WishlistPlayback;
use App\Domain\Device\Cache\Modes;
use App\Domain\Device\Cache\Volume;
use App\Domain\Device\DeviceRouting;
use App\Domain\Device\MultiRoomPeers;
use App\Domain\Device\PlaybackModes;
use App\Domain\Device\RepeatMode;
use App\Domain\Device\SourceSync;
use App\Domain\Device\SpotifyRouting;
use App\Domain\Device\VolumeLimits;
use App\Domain\Library\ArtistTour;
use App\Domain\Library\DailyMix;
use App\Domain\Library\IdAliases;
use App\Domain\Library\Journey;
use App\Domain\Library\LeadingSource;
use App\Domain\Library\LibraryPlayback;
use App\Domain\Library\LibrarySources;
use App\Domain\Library\ListeningModes;
use App\Domain\Library\NotPlayableException;
use App\Domain\Library\PlaybackFailedException;
use App\Domain\Library\PlaybackResult;
use App\Domain\Library\PlaylistMode;
use App\Domain\Library\SimilarTracks;
use App\Domain\Library\SoundFilter;
use App\Domain\Library\SpotifyUri;
use App\Domain\Playback\NotMovableException;
use App\Domain\Playback\PlaybackMover;
use App\Domain\Radio\Relay\RadioRelay;
use App\Domain\Radio\StationNowPlaying;
use App\Domain\Radio\StreamTitles;
use App\Domain\SubDevices\SubDeviceSources;
use App\Events\Device\PlaybackModesUpdated;
use App\Http\Controllers\Api\Concerns\GuardsDeviceAccess;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\DeviceDetailResource;
use App\Http\Resources\Api\DeviceListResource;
use App\Integrations\Contracts\LikeInterface;
use App\Integrations\Contracts\MediaControlsInterface;
use App\Integrations\Contracts\MultiRoomInterface;
use App\Integrations\Contracts\PowerInterface;
use App\Integrations\Contracts\QueueInterface;
use App\Integrations\Contracts\QueueJumpInterface;
use App\Integrations\Contracts\RadioControlInterface;
use App\Integrations\Contracts\RepeatInterface;
use App\Integrations\Contracts\SeekInterface;
use App\Integrations\Contracts\ShuffleInterface;
use App\Integrations\Contracts\SourceActivationInterface;
use App\Integrations\Contracts\SourcesInterface;
use App\Integrations\Contracts\VolumeControlInterface;
use App\Models\Client;
use App\Models\Device;
use App\Models\Media\Album;
use App\Models\Media\Artist;
use App\Models\Media\Playlist;
use App\Models\Media\Track;
use App\Models\Media\WantedTrack;
use App\Models\RadioStation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

class DeviceController extends Controller
{
    use GuardsDeviceAccess;

    /** Players the housekeeping hid (stale reinstalls) are left out unless `include_hidden=1`; see docs/api/players.md. */
    public function index(Request $request): AnonymousResourceCollection
    {
        return DeviceListResource::collection(SpotifyRouting::visible(\App\Domain\Players\PlayerHousekeeping::visible(Device::all(), $request->boolean('include_hidden'))));
    }

    public function show(Device $device): DeviceDetailResource
    {
        return new DeviceDetailResource($device);
    }

    public function action(Device $device, string $action): JsonResponse
    {
        return $this->withDriver($device, MediaControlsInterface::class, 'media_controls', function (MediaControlsInterface $driver) use ($action) {
            match ($action) {
                'play' => $driver->play(),
                'pause' => $driver->pause(),
                'stop' => $driver->stop(),
                'next' => $driver->next(),
                'previous' => $driver->previous(),
            };

            return ['status' => 'ok', 'action' => $action];
        });
    }

    public function seek(Request $request, Device $device): JsonResponse
    {
        $request->validate(['position' => ['required', 'integer', 'min:0']]);

        return $this->withDriver($device, SeekInterface::class, 'seek', function (SeekInterface $driver) use ($request) {
            $driver->seek($request->integer('position'));

            return ['status' => 'ok', 'position' => $request->integer('position')];
        });
    }

    public function queue(Request $request, Device $device): JsonResponse
    {
        $request->validate(['limit' => ['nullable', 'integer', 'min:1', 'max:100']]);

        return $this->withDriver($device, QueueInterface::class, 'queue', function (QueueInterface $driver) use ($request) {
            $upNext = $driver->getUpNext($request->integer('limit', 20));
            LibraryItemArtwork::preload(array_map(fn ($item) => $item->image, $upNext));

            return [
                'up_next' => array_map(
                    fn ($item) => $item->toArray() + ['artwork' => LibraryItemArtwork::forUrl($item->image)],
                    $upNext,
                ),
            ];
        });
    }

    /** Plays the queue entry `position` places ahead (1 = the first of `up_next`). */
    public function queueJump(Request $request, Device $device): JsonResponse
    {
        $request->validate(['position' => ['required', 'integer', 'min:1', 'max:100']]);

        return $this->withDriver($device, QueueJumpInterface::class, 'queue_jump', function (QueueJumpInterface $driver) use ($request) {
            $driver->skipToQueuePosition($request->integer('position'));

            return ['status' => 'ok', 'position' => $request->integer('position')];
        });
    }

    public function setShuffle(Request $request, Device $device): JsonResponse
    {
        $request->validate(['shuffle' => ['required', 'boolean']]);
        $shuffle = $request->boolean('shuffle');

        return $this->changeMode($device, ShuffleInterface::class, 'shuffle',
            fn (ShuffleInterface $driver) => $driver->setShuffle($shuffle),
            fn (PlaybackModes $modes) => $modes->withShuffle($shuffle),
            ['shuffle' => $shuffle],
        );
    }

    public function setRepeat(Request $request, Device $device): JsonResponse
    {
        $request->validate(['repeat' => ['required', 'string', Rule::enum(RepeatMode::class)]]);
        $repeat = RepeatMode::from($request->string('repeat')->value());

        return $this->changeMode($device, RepeatInterface::class, 'repeat',
            fn (RepeatInterface $driver) => $driver->setRepeat($repeat),
            fn (PlaybackModes $modes) => $modes->withRepeat($repeat),
            ['repeat' => $repeat->value],
        );
    }

    public function setLike(Request $request, Device $device): JsonResponse
    {
        $request->validate(['liked' => ['required', 'boolean']]);
        $liked = $request->boolean('liked');

        return $this->changeMode($device, LikeInterface::class, 'like',
            fn (LikeInterface $driver) => $driver->setLiked($liked),
            fn (PlaybackModes $modes) => $modes->withLiked($liked),
            ['liked' => $liked],
        );
    }

    public function setPower(Request $request, Device $device): JsonResponse
    {
        $request->validate(['on' => ['required', 'boolean']]);
        $on = $request->boolean('on');

        // A device that can be woken over the network (Wake-on-LAN) is unreachable exactly while it sleeps.
        $wakeable = $on && rescue(fn () => method_exists($device->driver, 'canWakeOnLan') && $device->driver->canWakeOnLan(), false, false);

        return $this->withDriver($device, PowerInterface::class, 'power', function (PowerInterface $driver) use ($on) {
            $on ? $driver->powerOn() : $driver->standby();

            return ['on' => $on];
        }, reachable: !$wakeable);
    }

    /**
     * Applies a shuffle/repeat/like change, then records it right away (cache
     * + MQTT `/modes`) instead of waiting for the device listener to see it.
     * On the speaker Spotify is routed to, the Spotify driver applies it.
     */
    private function changeMode(Device $device, string $contract, string $capability, \Closure $apply, \Closure $update, array $response): JsonResponse
    {
        return $this->withDriver($device, $contract, $capability, function ($driver) use ($device, $contract, $apply, $update, $response) {
            $apply($driver);

            // A sub device behind the host's selected input reports its own modes; while Spotify is routed to a speaker, its modes are reported for the speaker.
            $modesDeviceId = DeviceRouting::modesDeviceId($device, $contract);
            event(new PlaybackModesUpdated((string) $modesDeviceId, $update(Modes::get($modesDeviceId)), routed: SpotifyRouting::routedDeviceId() === $modesDeviceId));

            return $response;
        });
    }

    public function favoriteRadio(Request $request, RadioStation $station): JsonResponse
    {
        $request->validate(['favorite' => ['required', 'boolean']]);

        return response()->json(['favorite' => $station->setFavorite($request->boolean('favorite'))]);
    }

    /** What the station plays now, with or without a device on it. Asking keeps the title fresh for a minute and a half. */
    public function radioNow(RadioStation $station): JsonResponse
    {
        StreamTitles::touch($station->loadMissing('meta'));

        return response()->json(['now' => StationNowPlaying::for($station)?->toArray()]);
    }

    /** The stations playRadio() accepts for this device, in /radio's order (by name). */
    public function radioStations(Request $request, Device $device): JsonResponse
    {
        $request->validate(['client' => ['nullable', 'string', 'max:100']]);
        $client = $request->filled('client') ? Client::byApiToken((string) $request->query('client')) : null;

        return $this->withDriver($device, RadioControlInterface::class, 'radio_control', function (RadioControlInterface $driver) use ($client) {
            if (in_array('radio', LibrarySources::hiddenFor($client), true)) {
                return ['stations' => []];
            }

            return ['stations' => RadioStation::query()
                ->with('meta')
                ->orderBy('name')
                ->get()
                ->filter(fn (RadioStation $station) => $driver->canPlayRadioStation($station))
                ->map(fn (RadioStation $station) => $station->apiItem())
                ->values()];
        });
    }

    public function playRadio(Device $device, RadioStation $station): JsonResponse
    {
        return $this->withDriver($device, RadioControlInterface::class, 'radio_control', function (RadioControlInterface $driver) use ($station, $device) {
            $driver->playRadioStation($station);
            $station->markPlayed();

            return ['status' => 'ok', 'station' => $station->name] + (RadioRelay::playedVia($device, $station) ? ['relay' => true] : []);
        });
    }

    public function sources(Request $request, Device $device): JsonResponse
    {
        return $this->withDriver($device, SourcesInterface::class, 'source_control', function (SourcesInterface $driver) use ($device, $request) {
            $sources = $driver->getSources();
            SourceSync::store($device, $sources);

            $stored = $device->deviceSources()->get()->keyBy('source_id');
            // The links of a host are entries of its list (the stored sources stay what the driver reported).
            $rows = collect(SubDeviceSources::decorate($device, $sources))->map(fn ($s) => $s->toArray() + [
                'hidden' => (bool) ($stored[$s->sourceId]->hidden ?? false),
                'sort_order' => (int) ($stored[$s->sourceId]->sort_order ?? SubDeviceSources::SORT_AFTER),
            ]);

            if ($request->boolean('visible')) {
                $rows = $rows->reject(fn ($r) => $r['hidden']);
            }

            return ['sources' => $rows->sortBy('sort_order')->values()->all()];
        }, reachable: false);
    }

    /** Admin: show/hide or reorder one source (household-wide). */
    public function updateSource(Request $request, Device $device, string $sourceId): JsonResponse
    {
        $data = $request->validate([
            'hidden' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:65535'],
        ]);

        $source = $device->deviceSources()->where('source_id', $sourceId)->firstOrFail();
        $source->update($data);

        return response()->json([
            'source_id' => $source->source_id,
            'hidden' => $source->hidden,
            'sort_order' => (int) $source->sort_order,
        ]);
    }

    public function activateSource(Request $request, Device $device): JsonResponse
    {
        $request->validate(['source_id' => ['required', 'string']]);

        return $this->withDriver($device, SourceActivationInterface::class, 'source_activation', function (SourceActivationInterface $driver) use ($request) {
            $driver->activateSource($request->string('source_id'));

            return ['status' => 'ok', 'source_id' => $request->string('source_id')];
        }, reachable: false);
    }

    public function getVolume(Device $device): JsonResponse
    {
        return $this->withDriver($device, VolumeControlInterface::class, 'volume_control',
            fn (VolumeControlInterface $driver) => ['volume' => $driver->getVolume()]);
    }

    public function setVolume(Request $request, Device $device): JsonResponse
    {
        $request->validate(['volume' => ['required', 'integer', 'min:0', 'max:100']]);

        // Never above the device's limit (VolumeLimits); the answer is the level that was set.
        $volume = VolumeLimits::clamp($device, $request->integer('volume'));

        return $this->withDriver($device, VolumeControlInterface::class, 'volume_control', function (VolumeControlInterface $driver) use ($device, $volume) {
            $set = $driver->setVolume($volume);
            Volume::updateVolume($device->id, (int) $set);

            return ['volume' => $set];
        });
    }

    public function getVolumeLimits(Device $device): JsonResponse
    {
        return response()->json(VolumeLimits::get($device) + ['limit' => VolumeLimits::capFor($device)]);
    }

    public function setVolumeLimits(Request $request, Device $device): JsonResponse
    {
        $data = $request->validate([
            'max' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100'],
            'quiet_max' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100'],
            'quiet_from' => ['sometimes', 'nullable', 'date_format:H:i'],
            'quiet_until' => ['sometimes', 'nullable', 'date_format:H:i'],
        ]);

        return response()->json(VolumeLimits::set($device, $data) + ['limit' => VolumeLimits::capFor($device)]);
    }

    public function getMute(Device $device): JsonResponse
    {
        return $this->withDriver($device, VolumeControlInterface::class, 'volume_control',
            fn (VolumeControlInterface $driver) => ['muted' => $driver->isMuted()]);
    }

    public function setMute(Request $request, Device $device): JsonResponse
    {
        $request->validate(['muted' => ['required', 'boolean']]);
        $muted = $request->boolean('muted');

        return $this->withDriver($device, VolumeControlInterface::class, 'volume_control', function (VolumeControlInterface $driver) use ($muted) {
            $muted ? $driver->mute() : $driver->unmute();

            return ['muted' => $muted];
        });
    }

    public function multiroom(Device $device): JsonResponse
    {
        return $this->withDriver($device, MultiRoomInterface::class, 'multi_room', function (MultiRoomInterface $driver) use ($device) {
            $peerIds = $driver->getJoinablePeerIds();
            $listenerIds = $driver->getCurrentPeerIds();

            $describe = fn ($d) => ['id' => $d->id, 'device_name' => $d->device_name, 'state' => $d->state?->value];

            return [
                'joinable' => MultiRoomPeers::devices($peerIds, $device)->map($describe)->values(),
                'listeners' => MultiRoomPeers::devices($listenerIds, $device)->map($describe)->values(),
            ];
        }, reachable: false);
    }

    public function multiroomJoin(Request $request, Device $device): JsonResponse
    {
        $request->validate(['host_device_id' => ['required', 'integer', 'exists:devices,id']]);

        $hostDevice = Device::findOrFail($request->integer('host_device_id'));

        return $this->withDriver($device, MultiRoomInterface::class, 'multi_room', function (MultiRoomInterface $driver) use ($hostDevice) {
            $driver->joinSession($hostDevice);

            return ['status' => 'ok', 'joined' => $hostDevice->device_name];
        }, reachable: false);
    }

    public function multiroomLeave(Device $device): JsonResponse
    {
        return $this->withDriver($device, MultiRoomInterface::class, 'multi_room', function (MultiRoomInterface $driver) {
            $driver->leaveSession();

            return ['status' => 'ok'];
        }, reachable: false);
    }

    /**
     * Moves what $device plays to another device ("Move playback to…"); see docs/api/playback-move.md.
     * The device that plays is stopped afterwards unless `stop_source` is false.
     */
    public function move(Request $request, Device $device, PlaybackMover $mover): JsonResponse
    {
        $data = $request->validate([
            'to_device_id' => ['required', 'integer', 'exists:devices,id', Rule::notIn([$device->id])],
            'stop_source' => ['nullable', 'boolean'],
        ]);

        $target = Device::findOrFail($data['to_device_id']);

        if ($error = $this->assertReachable($device) ?? $this->assertReachable($target)) {
            return $error;
        }

        try {
            $result = $mover->move($device, $target, $request->boolean('stop_source', true));
        } catch (NotMovableException $e) {
            return response()->json(['error' => 'not_movable', 'message' => $e->getMessage()], 422);
        } catch (NotPlayableException $e) {
            return response()->json(['error' => 'not_playable', 'message' => $e->getMessage()], 422);
        } catch (PlaybackFailedException $e) {
            return response()->json(['error' => 'driver_error', 'message' => $e->getMessage()], 502);
        }

        return response()->json(['status' => 'ok', 'to' => $target->device_name] + $result);
    }

    public function libraryPlay(Request $request, Device $device, LibraryPlayback $library): JsonResponse
    {
        app(IdAliases::class)->resolveInput($request, ['track_id' => 'track']);
        $request->validate([
            'track_id' => ['required_without:spotify_track_id', 'nullable', 'integer', 'exists:tracks,id'],
            'spotify_track_id' => ['required_without:track_id', 'nullable', 'string', 'regex:/^[A-Za-z0-9]+$/'],
        ]);

        if ($error = $this->assertReachable($device)) {
            return $error;
        }

        if (!LibraryPlayback::availableFor($device)) {
            return $this->unsupported('library_playback');
        }

        // A Spotify track the library doesn't hold (a row of an album's Spotify side).
        if (!$request->filled('track_id')) {
            $uri = SpotifyUri::track($request->string('spotify_track_id')->toString());

            return $this->playFromLibrary(fn () => $library->playSpotifyUri($device, $uri), ['spotify_track_id' => $request->string('spotify_track_id')->toString()]);
        }

        $track = Track::with('metadata', 'artist', 'album')->findOrFail($request->integer('track_id'));

        return $this->playFromLibrary(fn () => $library->playTrack($device, $track), ['track' => $track->name],
            // Kept for DLNA devices, which answered this before Spotify playback existed.
            LibraryPlayback::canPlayDlna($device) ? ['error' => 'no_dlna_url', 'message' => 'This track has no DLNA stream URL.'] : null,
        );
    }

    /** Plays a library playlist, optionally from a track of it and shuffled; see docs/api/library.md. */
    public function libraryPlayPlaylist(Request $request, Device $device, LibraryPlayback $library): JsonResponse
    {
        app(IdAliases::class)->resolveInput($request, ['playlist_id' => 'playlist', 'start_track_id' => 'track']);
        $data = $request->validate([
            'playlist_id' => ['required', 'integer', 'exists:playlists,id'],
            'start_track_id' => ['nullable', 'integer', Rule::exists('playlist_track', 'track_id')->where('playlist_id', $request->integer('playlist_id'))],
            'shuffle' => ['nullable', 'boolean'],
            'library' => ['nullable', 'string', Rule::in(LibrarySources::libraryIds())],
        ]);

        if ($error = $this->assertReachable($device)) {
            return $error;
        }

        if (!LibraryPlayback::availableFor($device)) {
            return $this->unsupported('library_playback');
        }

        $playlist = Playlist::findOrFail($data['playlist_id']);
        $start = isset($data['start_track_id']) ? Track::with('metadata')->find($data['start_track_id']) : null;

        return $this->playFromLibrary(
            fn () => $library->playPlaylist($device, $playlist, $start, $request->boolean('shuffle'), $data['library'] ?? null),
            ['playlist' => $playlist->name],
            withResult: fn (PlaybackResult $result) => $result->mode === PlaylistMode::LOCAL
                ? ['queued' => $result->playable, 'skipped' => $result->skipped, 'mode' => $result->mode]
                : ['mode' => $result->mode],
        );
    }

    /** Plays a listening mode (a random selection of analysed tracks that fit it); see docs/architecture/listening-modes.md. */
    public function libraryPlayListeningMode(Request $request, Device $device, LibraryPlayback $library): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['required_without:filter', 'nullable', 'string', Rule::in(ListeningModes::keys())],
            // A custom mode: the same sound filter as GET /library/tracks, instead of a preset (docs/api/sound-query.md).
            'filter' => ['required_without:mode', 'nullable', 'array'],
        ] + SoundFilter::rules('filter.'));

        $criteria = isset($data['filter']) ? SoundFilter::criteria($data['filter']) : null;
        if (isset($data['filter']) && !isset($data['mode']) && $criteria === []) {
            throw \Illuminate\Validation\ValidationException::withMessages(['filter' => 'The filter needs at least one criterion.']);
        }

        if ($error = $this->assertReachable($device)) {
            return $error;
        }

        if (!LibraryPlayback::availableFor($device)) {
            return $this->unsupported('library_playback');
        }

        $query = isset($data['mode'])
            ? ListeningModes::tracks($data['mode'], $device)
            : ListeningModes::customTracks($criteria, $device);
        $tracks = $query->with(['metadata', 'artist'])->get();
        if ($tracks->count() < ListeningModes::MIN_TRACKS) {
            return response()->json(['error' => 'not_playable', 'message' => 'Not enough analysed tracks fit this mode on this device.'], 422);
        }

        return $this->playFromLibrary(
            fn () => $library->playTracks($device, $tracks),
            (isset($data['mode']) ? ['mode' => $data['mode']] : []) + ['queued' => $tracks->count()],
        );
    }

    /**
     * "Similar tracks radio": the seed track, then up to `similar.radio_length` - 1 of the tracks that sound most like it
     * (App\Domain\Library\SimilarTracks, most similar first), in that order, once (no refill). docs/api/similar-tracks.md.
     */
    public function libraryPlaySimilar(Request $request, Device $device, LibraryPlayback $library): JsonResponse
    {
        app(IdAliases::class)->resolveInput($request, ['track_id' => 'track']);
        $request->validate([
            'track_id' => ['required', 'integer', 'exists:tracks,id'],
            'client' => ['nullable', 'string', 'max:100'],
            'scope' => ['nullable', 'in:'.implode(',', LeadingSource::apiScopes())],
        ]);
        $seed = Track::findOrFail($request->integer('track_id'));

        if ($error = $this->assertReachable($device)) {
            return $error;
        }

        if (!LibraryPlayback::availableFor($device)) {
            return $this->unsupported('library_playback');
        }

        $client = $request->filled('client') ? Client::byApiToken((string) $request->input('client')) : null;
        $similar = new SimilarTracks($seed, LibrarySources::hiddenForRequest($client, $request->input('scope')), $device);

        if ($similar->source() === null) {
            return response()->json(['error' => 'not_analysed', 'message' => 'This track has no sound embedding yet (the audio analysis with the ML models has not run for it).'], 422);
        }

        if (!LibraryPlayback::trackPlayable($seed, $device)) {
            return response()->json(['error' => 'not_playable', 'message' => "This track can not be played on {$device->device_name}."], 422);
        }

        $tracks = $similar->radio();
        if ($tracks->count() <= ListeningModes::MIN_TRACKS) {
            return response()->json(['error' => 'not_playable', 'message' => 'Not enough similar tracks this device can play.'], 422);
        }

        return $this->playFromLibrary(
            fn () => $library->playTracks($device, $tracks, $seed),
            ['seed' => $seed->id, 'queued' => $tracks->count()],
        );
    }

    /** Plays a journey from one track to another through the sound space (`Journey`), once. */
    public function libraryPlayJourney(Request $request, Device $device, LibraryPlayback $library): JsonResponse
    {
        app(IdAliases::class)->resolveInput($request, ['from_track_id' => 'track', 'to_track_id' => 'track']);
        $data = $request->validate([
            'from_track_id' => ['required', 'integer', 'exists:tracks,id'],
            'to_track_id' => ['required', 'integer', 'exists:tracks,id', 'different:from_track_id'],
            'length' => ['nullable', 'integer', 'between:'.Journey::MIN_LENGTH.','.Journey::MAX_LENGTH],
            'client' => ['nullable', 'string', 'max:100'],
            'scope' => ['nullable', 'in:'.implode(',', LeadingSource::apiScopes())],
        ]);

        if ($error = $this->assertReachable($device)) {
            return $error;
        }

        if (!LibraryPlayback::availableFor($device)) {
            return $this->unsupported('library_playback');
        }

        $client = $request->filled('client') ? Client::byApiToken((string) $request->input('client')) : null;
        $from = Track::findOrFail($data['from_track_id']);
        $to = Track::findOrFail($data['to_track_id']);
        $journey = new Journey($from, $to, LibrarySources::hiddenForRequest($client, $request->input('scope')), $device);

        if ($end = $journey->missing()) {
            return response()->json(['error' => 'not_analysed', 'message' => "The {$end} track has no sound embedding yet.", 'track' => $end], 422);
        }

        foreach ([$from, $to] as $end) {
            if (!LibraryPlayback::trackPlayable($end, $device)) {
                return response()->json(['error' => 'not_playable', 'message' => "{$end->name} can not be played on {$device->device_name}."], 422);
            }
        }

        $steps = $journey->steps(isset($data['length']) ? (int) $data['length'] : null);
        if ($steps === []) {
            return response()->json(['error' => 'not_playable', 'message' => 'Not enough analysed tracks this device can play to build this journey.'], 422);
        }

        $tracks = Journey::tracks($steps);

        return $this->playFromLibrary(
            fn () => $library->playTracks($device, $tracks, $from),
            ['from' => $from->id, 'to' => $to->id, 'queued' => $tracks->count()],
        );
    }

    /** Plays a tour through one artist's tracks (`ArtistTour`), once. */
    public function libraryPlayArtistTour(Request $request, Device $device, LibraryPlayback $library): JsonResponse
    {
        app(IdAliases::class)->resolveInput($request, ['artist_id' => 'artist']);
        $data = $request->validate([
            'artist_id' => ['required', 'integer', 'exists:artists,id'],
            'length' => ['nullable', 'integer', 'between:4,60'],
            'client' => ['nullable', 'string', 'max:100'],
            'scope' => ['nullable', 'in:'.implode(',', LeadingSource::apiScopes())],
        ]);

        if ($error = $this->assertReachable($device)) {
            return $error;
        }

        if (!LibraryPlayback::availableFor($device)) {
            return $this->unsupported('library_playback');
        }

        $client = $request->filled('client') ? Client::byApiToken((string) $request->input('client')) : null;
        $picks = ArtistTour::picks(Artist::findOrFail($data['artist_id']), LibrarySources::hiddenForRequest($client, $request->input('scope')), $device, isset($data['length']) ? (int) $data['length'] : null);
        if ($picks === []) {
            return response()->json(['error' => 'not_playable', 'message' => 'This artist has too few tracks this device can play for a tour.'], 422);
        }

        $tracks = ArtistTour::tracks($picks);

        return $this->playFromLibrary(
            fn () => $library->playTracks($device, $tracks),
            ['artist' => (int) $data['artist_id'], 'queued' => $tracks->count()],
        );
    }

    /** Plays today's daily mix (`DailyMix`): songs you loved, deep cuts and albums you never played, in turns. */
    public function libraryPlayDailyMix(Request $request, Device $device, LibraryPlayback $library): JsonResponse
    {
        $request->validate([
            'client' => ['nullable', 'string', 'max:100'],
            'scope' => ['nullable', 'in:'.implode(',', LeadingSource::apiScopes())],
        ]);

        if ($error = $this->assertReachable($device)) {
            return $error;
        }

        if (!LibraryPlayback::availableFor($device)) {
            return $this->unsupported('library_playback');
        }

        $client = $request->filled('client') ? Client::byApiToken((string) $request->input('client')) : null;
        $tracks = DailyMix::tracks(DailyMix::picks(LibrarySources::hiddenForRequest($client, $request->input('scope')), null, $device));
        if ($tracks->isEmpty()) {
            return response()->json(['error' => 'not_playable', 'message' => 'There is no daily mix this device can play (nothing forgotten or unplayed yet).'], 422);
        }

        return $this->playFromLibrary(
            fn () => $library->playTracks($device, $tracks),
            ['queued' => $tracks->count()],
        );
    }

    /** Plays the wished songs Spotify has (docs/architecture/streaming-discovery.md), or one of them. */
    public function libraryPlayWishlist(Request $request, Device $device, WishlistPlayback $wishlist): JsonResponse
    {
        $data = $request->validate([
            'song_id' => ['nullable', 'integer', 'exists:wanted_tracks,id'],
            'shuffle' => ['nullable', 'boolean'],
        ]);

        // Like the wishlist itself: for the household's apps, never for a registered client device.
        if ($request->filled('client')) {
            return response()->json(['error' => 'forbidden', 'message' => 'The catalogue is not available to client devices.'], 403);
        }

        if ($error = $this->assertReachable($device)) {
            return $error;
        }

        if (!LibraryPlayback::availableFor($device)) {
            return $this->unsupported('library_playback');
        }

        return $this->playFromLibrary(
            fn () => isset($data['song_id'])
                ? $wishlist->song($device, WantedTrack::findOrFail($data['song_id']))
                : $wishlist->all($device, $request->boolean('shuffle')),
            [],
            withResult: fn (PlaybackResult $result) => ['queued' => $result->playable, 'skipped' => $result->skipped],
        );
    }

    /** Shuffles the whole library: a random sample of the tracks of the scope this device can play. */
    public function libraryPlayTracks(Request $request, Device $device, LibraryPlayback $library): JsonResponse
    {
        $request->validate([
            'client' => ['nullable', 'string', 'max:100'],
            'scope' => ['nullable', 'in:'.implode(',', LeadingSource::apiScopes())],
        ]);

        if ($error = $this->assertReachable($device)) {
            return $error;
        }

        if (!LibraryPlayback::availableFor($device)) {
            return $this->unsupported('library_playback');
        }

        $client = $request->filled('client') ? Client::byApiToken((string) $request->input('client')) : null;
        $hidden = LibrarySources::hiddenForRequest($client, $request->input('scope'));
        $tracks = LibraryPlayback::playableTracks(LibrarySources::tracks(Track::query(), $hidden), $device)
            ->inRandomOrder()->limit(\App\Http\Controllers\LibraryController::SHUFFLE_TRACKS)->with(['metadata', 'artist'])->get();
        if ($tracks->isEmpty()) {
            return response()->json(['error' => 'not_playable', 'message' => 'This device can not play any track of this library.'], 422);
        }

        return $this->playFromLibrary(
            fn () => $library->playTracks($device, $tracks, shuffle: true),
            ['queued' => $tracks->count()],
        );
    }

    /** Plays a library album by DLNA or Spotify; see docs/api/library.md. */
    public function libraryPlayAlbum(Request $request, Device $device, LibraryPlayback $library): JsonResponse
    {
        app(IdAliases::class)->resolveInput($request, ['album_id' => 'album', 'start_track_id' => 'track']);
        $data = $request->validate([
            'album_id' => ['required', 'integer', 'exists:albums,id'],
            'start_track_id' => ['nullable', 'integer', Rule::exists('tracks', 'id')->where('album_id', $request->integer('album_id'))],
            'shuffle' => ['nullable', 'boolean'],
            'source' => ['nullable', Rule::in(['files', 'dlna', 'spotify'])],
        ]);

        if ($error = $this->assertReachable($device)) {
            return $error;
        }

        $album = Album::findOrFail($data['album_id']);
        $start = isset($data['start_track_id']) ? Track::find($data['start_track_id']) : null;

        return $this->playFromLibrary(fn () => $library->playAlbum($device, $album, $start, $request->boolean('shuffle'), $data['source'] ?? null), ['album' => $album->name]);
    }

    /** Plays all library tracks of an artist by DLNA or Spotify; see docs/api/library.md. */
    public function libraryPlayArtist(Request $request, Device $device, LibraryPlayback $library): JsonResponse
    {
        app(IdAliases::class)->resolveInput($request, ['artist_id' => 'artist']);
        $data = $request->validate([
            'artist_id' => ['required', 'integer', 'exists:artists,id'],
            'shuffle' => ['nullable', 'boolean'],
            'source' => ['nullable', 'in:files,dlna,spotify'],
        ]);

        if ($error = $this->assertReachable($device)) {
            return $error;
        }

        $artist = Artist::findOrFail($data['artist_id']);

        return $this->playFromLibrary(fn () => $library->playArtist($device, $artist, $request->boolean('shuffle'), $data['source'] ?? null), ['artist' => $artist->name]);
    }

    /** Plays an item of an external catalogue (Spotify) without importing it; see docs/api/availability.md. */
    public function libraryPlayExternal(Request $request, Device $device, LibraryPlayback $library): JsonResponse
    {
        $data = $request->validate([
            'provider' => ['required', 'string', 'max:32'],
            'type' => ['required', 'in:artist,album,track,playlist'],
            'id' => ['required', 'string', 'regex:/^[A-Za-z0-9]{10,40}$/'],
            'shuffle' => ['nullable', 'boolean'],
        ]);

        if ($error = $this->assertReachable($device)) {
            return $error;
        }

        return $this->playFromLibrary(
            fn () => $library->playExternal($device, $data['provider'], $data['type'], $data['id'], $request->boolean('shuffle')),
            ['provider' => $data['provider'], 'type' => $data['type'], 'id' => $data['id']],
        );
    }

    /** Runs a LibraryPlayback call and maps its outcome to the API's responses. */
    private function playFromLibrary(\Closure $play, array $response, ?array $notPlayable = null, ?\Closure $withResult = null): JsonResponse
    {
        try {
            $result = $play();
        } catch (NotPlayableException $e) {
            return response()->json($notPlayable ?? ['error' => 'not_playable', 'message' => $e->getMessage()], 422);
        } catch (PlaybackFailedException $e) {
            return response()->json(['error' => 'driver_error', 'message' => $e->getMessage()], 502);
        }

        return response()->json(['status' => 'ok'] + $response + ($withResult ? $withResult($result) : []));
    }
}

<?php

namespace App\Domain\Catalogue;

use App\Domain\Library\LibraryPlayback;
use App\Domain\Library\NotPlayableException;
use App\Domain\Library\PlaybackResult;
use App\Domain\Library\SpotifyUri;
use App\Models\Device;
use App\Models\Media\WantedTrack;

/** Listening to the wished songs, shared by the web page and the API (docs/architecture/streaming-discovery.md). */
final class WishlistPlayback
{
    public function __construct(private readonly LibraryPlayback $library) {}

    /** The library's copy when the device plays it, else the song from Spotify. */
    public function song(Device $device, WantedTrack $song): PlaybackResult
    {
        $track = $song->track;
        if ($track !== null && LibraryPlayback::trackPlayable($track, $device)) {
            return $this->library->playTrack($device, $track, withAlbum: false);
        }

        if (!SpotifyUri::isTrack($song->spotify_uri)) {
            throw new NotPlayableException("\"{$song->title}\" was not found on Spotify.");
        }

        return $this->library->playSpotifyUri($device, $song->spotify_uri);
    }

    /**
     * Every open wish that Spotify has, newest first, as one Spotify queue (a queue never mixes local files and Spotify).
     * `skipped` counts the wishes left out: not found on Spotify, or past the most one queue holds.
     */
    public function all(Device $device, bool $shuffle = false): PlaybackResult
    {
        $songs = WantedTrack::whereNull('fulfilled_at')->orderByDesc('wanted_at')->orderByDesc('id')->pluck('spotify_uri');
        $uris = $songs->filter(SpotifyUri::isTrack(...))->unique()->values();

        if ($uris->isEmpty()) {
            throw new NotPlayableException('None of the wished songs was found on Spotify.');
        }

        // Shuffled before the cut, so a long list does not always play its newest hundred.
        $uris = ($shuffle ? $uris->shuffle() : $uris)->take(LibraryPlayback::MAX_SPOTIFY_URIS)->values();
        $this->library->playSpotifyUris($device, $uris, $shuffle);

        return new PlaybackResult(PlaybackResult::VIA_SPOTIFY, $uris->count(), $songs->count(), skipped: $songs->count() - $uris->count());
    }
}

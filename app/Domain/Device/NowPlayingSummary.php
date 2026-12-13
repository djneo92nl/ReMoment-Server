<?php

namespace App\Domain\Device;

use App\Domain\Artwork\NowPlayingArtwork;
use App\Domain\Library\LibrarySources;
use App\Domain\Media\NowPlaying;
use App\Models\Device;

/**
 * The light "what does this device play" object of `GET /api/devices` (`now_playing`, schema NowPlayingSummary).
 *
 * Read only from the device cache (state, now playing, the artwork cache entry): no driver call and no library lookup
 * per device, so a list of twenty devices costs twenty cache reads. Everything heavy (waveform, lyrics, sections, stems,
 * mood curve, modes, the library ids, the queue) stays on the detail endpoint. Like the detail it shows what the host
 * shows while a sub device's input plays (DeviceRouting).
 */
final class NowPlayingSummary
{
    /** @return array<string, mixed>|null null while nothing plays: standby, unreachable, no state yet, or an empty cache */
    public static function for(Device $device): ?array
    {
        if (in_array($device->state, [null, State::Standby, State::Unreachable], true)) {
            return null;
        }

        $nowPlaying = DeviceRouting::nowPlayingFor($device);

        return $nowPlaying === null ? null : self::from($nowPlaying);
    }

    /** @return array<string, mixed>|null */
    public static function from(NowPlaying $nowPlaying): ?array
    {
        $kind = self::kind($nowPlaying);
        if ($kind === null) {
            return null;
        }

        [$title, $subtitle, $album] = match ($kind) {
            'radio' => [self::text($nowPlaying->radio?->name) ?? self::text($nowPlaying->track?->name), self::text($nowPlaying->radio?->genre), null],
            'track' => [self::text($nowPlaying->track?->name), self::text($nowPlaying->track?->artist?->name), self::text($nowPlaying->album?->name)],
            default => [self::text($nowPlaying->source?->name), null, null],
        };

        if ($title === null) {
            return null;
        }

        $duration = $nowPlaying->track?->duration;

        $artwork = NowPlayingArtwork::resolve($nowPlaying);

        return array_filter([
            'kind' => $kind,
            'title' => $title,
            'subtitle' => $subtitle,
            'album' => $album,
            // Absent while a real image is still being processed, like now_playing.artwork on the detail.
            'artwork' => $artwork,
            'source' => self::text($nowPlaying->source?->name),
            'library' => self::library($nowPlaying, $kind),
            // Seconds, as last reported by the device's progress events (not read from the device now).
            'position' => $kind === 'track' && $duration !== null ? max(0, $nowPlaying->position) : null,
            'duration' => $kind === 'track' ? $duration : null,
        ], fn ($value, $key) => $key !== 'artwork' || $value !== null, ARRAY_FILTER_USE_BOTH);
    }

    private static function kind(NowPlaying $nowPlaying): ?string
    {
        if ($nowPlaying->radio !== null || $nowPlaying->platform === 'radio') {
            return 'radio';
        }

        if ($nowPlaying->track !== null) {
            return 'track';
        }

        return $nowPlaying->source !== null ? 'source' : null;
    }

    /**
     * The library playing, only when the track says so itself (no database lookup): `radio`, `spotify` (a Spotify track)
     * or `files` (the ReMoment Player's own files). Null otherwise, in particular for DLNA tracks, whose renderer does not tell
     * a DLNA library from a file share.
     */
    private static function library(NowPlaying $nowPlaying, string $kind): ?string
    {
        if ($kind === 'radio') {
            return LibrarySources::RADIO;
        }

        return match ($kind === 'track' ? $nowPlaying->track?->source : null) {
            'spotify' => 'spotify',
            'local' => 'files',
            default => null,
        };
    }

    private static function text(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}

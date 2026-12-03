<?php

namespace App\Integrations\BangOlufsen\Ase\Connectors;

use App\Domain\Device\PlaybackModes;
use App\Domain\Device\RepeatMode;
use App\Integrations\Common\HttpConnector;
use App\Integrations\Common\UnsupportedOperationException;

/**
 * Jump to a queue item, seek, and shuffle / repeat as a state, on the speaker's play queue
 * (docs/architecture/ase-moment-features.md, phase 0 probe, BeoSound Moment 2026-12-03):
 *
 * - `POST PlayQueue/PlayPointer {"playPointer":{"playQueueItemId", "position"?}}` jumps to an item; with the
 *   playing item's id and a `position` in seconds it seeks.
 * - The queue only *reports* `random` (`off|random`) and `repeat` (`off|repeatAll|repeatCurrentItem`). It has no
 *   `/relation/modify` link and takes no PUT. They change only through the toggles `POST List/Shuffle` and
 *   `POST List/Repeat`, which step to the next value, so a wanted value is reached by reading, toggling and
 *   reading again. (The Moment's repeat only cycles `off` and `repeatAll`; one the speaker cannot reach is refused.)
 */
trait PlaybackModeControls
{
    abstract protected function deviceApiClient(): HttpConnector;

    /** What the queue reports now. A value the speaker does not report is null. */
    public function getPlaybackModes(): PlaybackModes
    {
        $queue = $this->deviceApiClient()->getStrict('BeoZone/Zone/PlayQueue', ['offset' => 0, 'count' => 0])['playQueue'] ?? [];

        return new PlaybackModes(
            shuffle: isset($queue['random']) ? $queue['random'] !== 'off' : null,
            repeat: match ($queue['repeat'] ?? null) {
                'off' => RepeatMode::Off,
                'repeatAll' => RepeatMode::All,
                'repeatCurrentItem' => RepeatMode::One,
                default => null,
            },
        );
    }

    /** 1 is the next track, the first of getUpNext(); items the library does not know are skipped, as there. */
    public function skipToQueuePosition(int $position): void
    {
        $entry = $this->queueEntryAt($position);

        $this->deviceApiClient()->postStrict('BeoZone/Zone/PlayQueue/PlayPointer', ['playPointer' => ['playQueueItemId' => $entry['id']]]);
    }

    /** The position is in seconds. The speaker wants the id of the item that plays, so only a queue item can be sought in. */
    public function seek(int $seconds): void
    {
        if ($seconds < 0) {
            throw new \InvalidArgumentException('A position cannot be negative.');
        }

        $playing = (string) ($this->deviceApiClient()->getStrict('BeoZone/Zone/PlayQueue', ['offset' => 0, 'count' => 0])['playQueue']['playNowId'] ?? '');

        if ($playing === '') {
            throw new UnsupportedOperationException('Nothing from the play queue is playing, so there is nothing to seek in.');
        }

        $this->deviceApiClient()->postStrict('BeoZone/Zone/PlayQueue/PlayPointer', ['playPointer' => ['playQueueItemId' => $playing, 'position' => $seconds]]);
    }

    public function setShuffle(bool $shuffle): void
    {
        $this->toggleUntil('BeoZone/Zone/List/Shuffle', fn (PlaybackModes $m) => $m->shuffle === $shuffle, fn (PlaybackModes $m) => $m->shuffle !== null, 'shuffle');
    }

    public function setRepeat(RepeatMode $mode): void
    {
        $this->toggleUntil('BeoZone/Zone/List/Repeat', fn (PlaybackModes $m) => $m->repeat === $mode, fn (PlaybackModes $m) => $m->repeat !== null, 'repeat '.$mode->value);
    }

    /**
     * Toggles until the queue reports the wanted state, reading back after each step. The toggles cycle, so a state
     * the cycle never reaches ends with the speaker back where it started and an UnsupportedOperationException.
     */
    private function toggleUntil(string $path, \Closure $reached, \Closure $known, string $what): void
    {
        $start = $this->getPlaybackModes();

        if (!$known($start)) {
            throw new UnsupportedOperationException("This speaker does not report its {$what}.");
        }

        if ($reached($start)) {
            return;
        }

        for ($step = 0; $step < 3; $step++) {
            $this->deviceApiClient()->postStrict($path, ['toBeReleased' => false]);
            $now = $this->getPlaybackModes();

            if ($reached($now)) {
                return;
            }

            if ($now->equals($start)) {
                break;
            }
        }

        throw new UnsupportedOperationException("This speaker cannot be set to {$what}.");
    }
}

<?php

namespace App\Livewire\Concerns;

use App\Domain\Library\LibraryPlayback;
use App\Domain\Library\PlaybackResult;
use App\Models\Device;
use App\Support\SelectedDevice;

/** Play an item of an external catalogue (Spotify) on the player pinned in this browser, without adding it to the library. */
trait PlaysExternal
{
    /** Shown near the buttons when Play could not start (no player pinned, not playable there). */
    public ?string $notice = null;

    public function playExternal(string $type, string $id, bool $shuffle = false): void
    {
        $this->onPinnedPlayer(fn (Device $device) => app(LibraryPlayback::class)->playExternal($device, 'spotify', $type, $id, $shuffle));
    }

    /** Runs $play with the pinned player; null, with the reason in `notice`, when it could not start. */
    protected function onPinnedPlayer(\Closure $play): ?PlaybackResult
    {
        $this->notice = null;
        $device = app(SelectedDevice::class)->device();

        if ($device === null) {
            $this->notice = 'Pick a player in the bar below first.';

            return null;
        }

        try {
            return $play($device);
        } catch (\Throwable $e) {
            $this->notice = $e->getMessage();

            return null;
        }
    }
}

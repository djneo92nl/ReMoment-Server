<?php

namespace App\Livewire;

use App\Domain\Ai\PlaylistMaker;
use App\Support\SelectedDevice;

/** The ask field beside Shuffle in the /library banner: "evening mood" starts playing on the player pinned in this browser; nothing is saved (docs/architecture/ai.md). */
class AiPlay extends AiPlaylistMaker
{
    public function mount(SelectedDevice $selected): void
    {
        // The pinned player is read when playing: it can change in the player bar while this page is open.
    }

    public function play(PlaylistMaker $maker): void
    {
        $this->deviceId = app(SelectedDevice::class)->device()?->id;

        if ($this->deviceId === null) {
            $this->playing = null;
            $this->error = 'Choose a player first.';
            $this->dispatch('open-player-panel'); // as Shuffle does without a pinned player

            return;
        }

        parent::play($maker);
    }

    public function render()
    {
        return view('livewire.ai-play');
    }
}

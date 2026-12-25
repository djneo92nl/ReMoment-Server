<?php

namespace App\Livewire;

use App\Domain\Ai\Ai;
use App\Domain\Ai\AiException;
use App\Domain\Ai\PlaylistMaker;
use App\Domain\Ai\PlaylistRequest;
use App\Domain\Device\State;
use App\Domain\Library\NotPlayableException;
use App\Domain\Library\PlaybackFailedException;
use App\Models\Device;
use App\Support\SelectedDevice;
use Livewire\Component;

/** "Ask AI" on /playlists: a sentence becomes a playlist or a mood that opens, or just plays on a speaker (docs/architecture/ai.md). */
class AiPlaylistMaker extends Component
{
    public string $prompt = '';

    /** `playlist` (smart), `mood` or `pick` (tracks picked by name; only when names are shared). */
    public string $kind = 'playlist';

    /** The speaker "Just play" fills; the pinned player to begin with. */
    public ?int $deviceId = null;

    public ?string $error = null;

    public ?string $playing = null;

    public function mount(SelectedDevice $selected): void
    {
        $devices = Device::libraryCapable();
        $this->deviceId = ($devices->firstWhere('id', $selected->device()?->id) ?? $devices->first())?->id;
    }

    public function make(PlaylistMaker $maker): void
    {
        $wish = $this->wish();

        try {
            $playlist = $maker->make($wish);
        } catch (AiException $e) {
            $this->error = $e->getMessage();

            return;
        }

        session()->flash('success', 'Created "'.$playlist->name.'".');
        $this->redirectRoute('playlists.show', $playlist);
    }

    /** Fills the speaker's queue and starts it; no playlist is made. */
    public function play(PlaylistMaker $maker): void
    {
        $wish = $this->wish();
        $device = $this->deviceId ? Device::find($this->deviceId) : null;

        if ($device === null || $device->state === State::Unreachable) {
            $this->error = $device === null ? 'Choose a speaker first.' : "{$device->device_name} is not reachable.";

            return;
        }

        try {
            $played = $maker->play($wish, $device);
            $this->playing = "Playing \"{$played['name']}\" on {$device->device_name}: {$played['queued']} ".str('track')->plural($played['queued']).'.';
        } catch (AiException|NotPlayableException|PlaybackFailedException $e) {
            $this->error = $e->getMessage();
        }
    }

    private function wish(): PlaylistRequest
    {
        $this->error = $this->playing = null;
        $this->validate([
            'prompt' => ['required', 'string', 'min:3', 'max:'.PlaylistRequest::MAX_PROMPT],
            'kind' => ['required', 'in:playlist,mood,pick'],
        ]);

        return new PlaylistRequest(trim($this->prompt), mood: $this->kind === 'mood', pick: $this->kind === 'pick');
    }

    public function render()
    {
        return view('livewire.ai-playlist-maker', ['ai' => Ai::status(), 'devices' => Device::libraryCapable()]);
    }
}

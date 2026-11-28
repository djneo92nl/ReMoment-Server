<?php

namespace App\Livewire;

use App\Domain\Rooms\Rooms;
use App\Models\Device;
use App\Models\Room;
use Livewire\Component;

/** /rooms: make, edit and delete rooms, put devices in them, pause a whole room. Shares `Domain\Rooms\Rooms` with the API. */
class RoomManager extends Component
{
    /** null: the form is closed; 0: a new room; else the id of the room being edited. */
    public ?int $editing = null;

    public string $name = '';

    public ?int $maxVolume = null;

    /** @var array<int> */
    public array $deviceIds = [];

    public ?string $feedback = null;

    public bool $feedbackIsError = false;

    public function render()
    {
        $devices = Device::where('hidden', false)->orderBy('device_name')->get(['id', 'device_name', 'room_id']);

        return view('livewire.room-manager', [
            'rooms' => Rooms::all()->map(fn (Room $room) => Rooms::toArray($room)),
            'devices' => $devices,
            'roomless' => $devices->whereNull('room_id'),
            'roomNames' => Room::pluck('name', 'id'),
        ]);
    }

    public function new(): void
    {
        $this->reset('name', 'maxVolume', 'deviceIds');
        $this->resetValidation();
        $this->editing = 0;
    }

    public function edit(int $roomId): void
    {
        $room = Room::with('devices')->find($roomId);
        if (!$room) {
            return;
        }

        $this->resetValidation();
        $this->name = $room->name;
        $this->maxVolume = $room->max_volume;
        $this->deviceIds = $room->devices->pluck('id')->all();
        $this->editing = $room->id;
    }

    public function save(): void
    {
        $data = $this->validate([
            'name' => 'required|string|max:100',
            'maxVolume' => 'nullable|integer|min:0|max:100',
            'deviceIds' => 'array',
        ]);
        $payload = ['name' => $data['name'], 'max_volume' => $data['maxVolume'] === '' ? null : $data['maxVolume'], 'device_ids' => $this->deviceIds];

        if ($this->editing === 0) {
            Rooms::create($payload);
        } elseif ($room = Room::find($this->editing)) {
            Rooms::update($room, $payload);
        }

        $this->editing = null;
        $this->setFeedback('Room saved.');
    }

    public function cancel(): void
    {
        $this->editing = null;
    }

    public function delete(int $roomId): void
    {
        if ($room = Room::find($roomId)) {
            Rooms::delete($room);
            $this->setFeedback('Room deleted. Its devices are no longer in a room.');
        }
    }

    public function pause(int $roomId): void
    {
        $room = Room::with('devices')->find($roomId);
        if (!$room) {
            return;
        }

        $result = Rooms::pause($room);

        if ($result['failed']) {
            $this->setFeedback('Some devices did not pause: '.collect($result['failed'])->map(fn ($f) => $f['name'].': '.$f['message'])->implode('; '), true);
        } else {
            $this->setFeedback('"'.$room->name.'" paused.');
        }
    }

    private function setFeedback(string $message, bool $error = false): void
    {
        $this->feedback = $message;
        $this->feedbackIsError = $error;
    }
}

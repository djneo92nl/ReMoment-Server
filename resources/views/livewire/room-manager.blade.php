<div class="space-y-6">

    @if($feedback)
        <x-alert :type="$feedbackIsError ? 'error' : 'success'">{{ $feedback }}</x-alert>
    @endif

    @if($rooms->isEmpty() && $editing === null)
        <x-empty-state icon="door-open" text="No rooms yet. Group your devices by where they stand, and give a room its own volume maximum." />
    @endif

    @foreach($rooms as $room)
        <x-card compact class="px-6 py-5 flex items-center gap-4">
            <div class="flex-1 min-w-0">
                <p class="font-medium text-gray-900 dark:text-gray-100">
                    {{ $room['name'] }}
                    @if($room['max_volume'] !== null)
                        <span class="ml-2 text-xs font-normal text-gray-400 dark:text-gray-600">max volume {{ $room['max_volume'] }}</span>
                    @endif
                </p>
                <p class="text-sm text-gray-400 dark:text-gray-600 mt-0.5 truncate">
                    {{ collect($room['devices'])->pluck('name')->join(' · ') ?: 'No devices' }}
                </p>
            </div>
            <div class="flex items-center gap-2 flex-shrink-0">
                <x-secondary-button type="button" wire:click="pause({{ $room['id'] }})" wire:loading.attr="disabled" :disabled="$room['devices'] === []">
                    <i class="fa-solid fa-pause text-xs"></i>
                    Pause
                </x-secondary-button>
                <button wire:click="edit({{ $room['id'] }})" title="Edit"
                        class="p-2 rounded-xl text-gray-400 dark:text-gray-600 hover:text-gray-700 dark:hover:text-gray-300 hover:bg-gray-100 dark:hover:bg-stone-800 transition-colors">
                    <i class="fa-solid fa-pen text-sm"></i>
                </button>
                <button wire:click="delete({{ $room['id'] }})" wire:confirm="Delete this room? Its devices stay, they just no longer belong to a room."
                        class="p-2 rounded-xl text-gray-400 dark:text-gray-600 hover:text-red-500 dark:hover:text-red-400 hover:bg-red-50 dark:hover:bg-red-900/20 transition-colors">
                    <i class="fa-solid fa-trash-can text-sm"></i>
                </button>
            </div>
        </x-card>
    @endforeach

    @if($editing !== null)
        <x-card compact class="p-6">
            <h3 class="text-sm font-medium uppercase tracking-wider text-gray-400 dark:text-gray-600 mb-5">{{ $editing === 0 ? 'New room' : 'Edit room' }}</h3>

            <div class="space-y-5">
                <div>
                    <x-input-label value="Name" class="mb-1.5" />
                    <x-text-input wire:model="name" type="text" placeholder="e.g. Kitchen" :invalid="$errors->has('name')" class="w-full max-w-sm" />
                    <x-input-error :messages="$errors->get('name')" class="mt-1.5" />
                </div>

                <div>
                    <x-input-label value="Maximum volume (optional)" class="mb-1.5" />
                    <x-text-input wire:model="maxVolume" type="number" min="0" max="100" placeholder="No maximum" :invalid="$errors->has('maxVolume')" class="w-40" />
                    <p class="mt-1.5 text-xs text-gray-400 dark:text-gray-600">No device in this room goes louder, next to each device's own limit.</p>
                    <x-input-error :messages="$errors->get('maxVolume')" class="mt-1.5" />
                </div>

                <div>
                    <x-input-label value="Devices" class="mb-2" />
                    <div class="space-y-2">
                        @foreach($devices as $device)
                            <label class="flex items-center gap-3 cursor-pointer group">
                                <input type="checkbox" wire:model="deviceIds" value="{{ $device->id }}"
                                       class="w-4 h-4 rounded border-gray-300 dark:border-stone-600 text-gray-900 dark:text-gray-100 focus:ring-gray-400 dark:focus:ring-stone-500">
                                <span class="text-sm text-gray-700 dark:text-gray-300 group-hover:text-gray-900 dark:group-hover:text-gray-100 transition-colors">
                                    {{ $device->device_name }}
                                    @if($device->room_id && $device->room_id !== $editing)
                                        <span class="text-xs text-gray-400 dark:text-gray-600">(now in {{ $roomNames[$device->room_id] ?? 'another room' }})</span>
                                    @endif
                                </span>
                            </label>
                        @endforeach
                    </div>
                </div>

                <div class="flex items-center gap-3 pt-1">
                    <x-primary-button size="lg" type="button" wire:click="save">Save room</x-primary-button>
                    <button wire:click="cancel" class="px-5 py-2.5 rounded-xl text-sm text-gray-500 hover:text-gray-700 dark:hover:text-gray-300 transition-colors">Cancel</button>
                </div>
            </div>
        </x-card>
    @else
        <x-secondary-button wire:click="new">
            <i class="fa-solid fa-plus text-xs"></i>
            New room
        </x-secondary-button>
    @endif

    @if($rooms->isNotEmpty() && $roomless->isNotEmpty())
        <p class="text-sm text-gray-400 dark:text-gray-600">Not in a room: {{ $roomless->pluck('device_name')->join(' · ') }}</p>
    @endif
</div>

<form wire:submit="make" class="p-6 space-y-4">
    <div>
        <x-input-label for="ai-prompt" value="What do you want to hear?" />
        <x-text-input id="ai-prompt" type="text" wire:model="prompt" class="mt-1 block w-full" maxlength="{{ \App\Domain\Ai\PlaylistRequest::MAX_PROMPT }}"
                      placeholder="Quiet jazz for a rainy Sunday morning" autocomplete="off" required />
        <x-input-error :messages="$errors->get('prompt')" class="mt-1" />
    </div>
    <div>
        <x-input-label for="ai-kind" value="Make a" />
        <x-select id="ai-kind" wire:model="kind" class="mt-1 w-full">
            <option value="playlist">Smart playlist: rules that keep it up to date</option>
            <option value="mood">Mood: a fresh pick of your own files on every play</option>
            @if($ai['shares_names'])
                <option value="pick">Hand-picked playlist: the AI chooses the tracks</option>
            @endif
        </x-select>
    </div>

    @if($error)
        <x-alert type="error">{{ $error }}</x-alert>
    @endif

    @if($playing)
        <x-alert type="success">{{ $playing }}</x-alert>
    @endif

    <x-primary-button size="md" class="w-full justify-center" wire:loading.attr="disabled" wire:target="make, play">
        <span wire:loading.remove wire:target="make">Create</span>
        <span wire:loading wire:target="make"><i class="fa-solid fa-spinner fa-spin"></i> Thinking…</span>
    </x-primary-button>

    @if($devices->isNotEmpty())
        <div class="border-t border-gray-100 dark:border-stone-800 pt-4">
            <x-input-label for="ai-device" value="Or just play it, without saving a playlist" />
            <div class="mt-1 flex items-center gap-2">
                <x-select id="ai-device" wire:model="deviceId" class="min-w-0 flex-1">
                    @foreach($devices as $device)
                        <option value="{{ $device->id }}">{{ $device->device_name }}</option>
                    @endforeach
                </x-select>
                <x-secondary-button size="md" type="button" wire:click="play" wire:loading.attr="disabled" wire:target="make, play">
                    <span wire:loading.remove wire:target="play"><i class="fa-solid fa-play"></i> Just play</span>
                    <span wire:loading wire:target="play"><i class="fa-solid fa-spinner fa-spin"></i> Thinking…</span>
                </x-secondary-button>
            </div>
            <p class="mt-1 text-xs text-gray-400 dark:text-gray-600">This replaces the speaker's queue.</p>
        </div>
    @endif
    <p class="text-xs text-gray-400 dark:text-gray-600">
        Your request goes to the AI provider with {{ $ai['shares_names'] ? 'genres, totals, and artist and track names' : 'genres and totals, never artist or track names' }} from your library.
        {{ $ai['used_today'] }} of {{ $ai['daily_limit'] }} requests used today.
    </p>
</form>

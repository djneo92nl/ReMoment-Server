<div @if($batch && $working) wire:poll.2s @endif>
    <x-secondary-button size="sm" wire:click="toggle" data-test="peer-import-toggle">
        <i class="fa-solid fa-download"></i>Import from this server
    </x-secondary-button>

    @if($open)
        <x-card class="mt-4 space-y-4 p-5 sm:p-6" data-test="peer-import-panel">
            @if($batch)
                <div class="rounded-2xl border border-gray-100 p-4 text-sm dark:border-stone-800" data-test="peer-import-progress">
                    <p class="font-medium text-gray-900 dark:text-gray-100">
                        {{ $counts['done'] ?? 0 }} imported, {{ ($counts['queued'] ?? 0) + ($counts['running'] ?? 0) }} waiting,
                        {{ $counts['failed'] ?? 0 }} failed, {{ $counts['skipped'] ?? 0 }} skipped
                    </p>
                </div>
                @if($working)
                    <x-secondary-button size="sm" wire:click="cancel">Cancel what is still waiting</x-secondary-button>
                @else
                    <x-secondary-button size="sm" wire:click="another">Import something else</x-secondary-button>
                @endif
            @else
                <div class="grid gap-4 sm:grid-cols-3">
                    <div>
                        <x-input-label for="peer-artist-{{ $peerId }}" value="Artist contains (optional)" />
                        <x-text-input id="peer-artist-{{ $peerId }}" wire:model="artist" class="w-full" />
                    </div>
                    <div>
                        <x-input-label for="peer-album-{{ $peerId }}" value="Album contains (optional)" />
                        <x-text-input id="peer-album-{{ $peerId }}" wire:model="album" class="w-full" />
                    </div>
                    <div>
                        <x-input-label for="peer-owner-{{ $peerId }}" value="Into the library of" />
                        <x-select id="peer-owner-{{ $peerId }}" wire:model="owner" class="w-full">
                            <option value="">Nobody in particular</option>
                            @foreach($owners as $o)<option value="{{ $o->id }}">{{ $o->name }}</option>@endforeach
                        </x-select>
                    </div>
                </div>

                <x-secondary-button size="md" wire:click="check" data-test="peer-import-check">Check what would be imported</x-secondary-button>

                @if($error)<x-alert type="error" data-test="peer-import-error">{{ $error }}</x-alert>@endif

                @if($plan)
                    <div class="rounded-2xl border border-gray-100 p-4 text-sm dark:border-stone-800" data-test="peer-import-plan">
                        <p class="font-medium text-gray-900 dark:text-gray-100">
                            {{ $plan['download'] }} to download ({{ $plan['bytes'] >= 1024 ** 3 ? number_format($plan['bytes'] / 1024 ** 3, 2).' GB' : number_format($plan['bytes'] / 1024 ** 2, 1).' MB' }}),
                            {{ $plan['mapped'] }} already here (only filled in with analysis and metadata), of {{ $plan['total'] }} {{ Str::plural('track', $plan['total']) }} there.
                        </p>
                        <p class="mt-1 text-gray-600 dark:text-gray-400">Free on the library: {{ $plan['free_bytes'] === null ? 'unknown' : number_format($plan['free_bytes'] / 1024 ** 3, 1).' GB' }}.</p>
                        @if($plan['skipped'])
                            <p class="mt-1 text-xs text-gray-500">Skipped: {{ collect($plan['skipped'])->map(fn ($n, $r) => $n.' '.str_replace('_', ' ', $r))->implode(', ') }}</p>
                        @endif
                    </div>
                    @unless($plan['enough_space'])
                        <x-alert type="warning">This does not fit on the library location (a margin is kept free).</x-alert>
                    @endunless
                    <x-primary-button size="md" wire:click="start" :disabled="$plan['download'] + $plan['mapped'] === 0 || !$plan['enough_space']" data-test="peer-import-start"><i class="fa-solid fa-play"></i>Start import</x-primary-button>
                @endif
            @endif
        </x-card>
    @endif
</div>

<div @if($batch && $working) wire:poll.2s @endif>
    <x-secondary-button size="sm" wire:click="toggle" data-test="import-toggle">
        <i class="fa-solid fa-download"></i>Import to local library
    </x-secondary-button>

    @if($open)
        <x-card class="mt-4 space-y-4 p-5 sm:p-6" data-test="import-panel">
            @if($batch)
                <div class="rounded-2xl border border-gray-100 p-4 text-sm dark:border-stone-800" data-test="import-progress">
                    <p class="font-medium text-gray-900 dark:text-gray-100">
                        {{ $counts['done'] ?? 0 }} imported, {{ ($counts['queued'] ?? 0) + ($counts['running'] ?? 0) }} waiting,
                        {{ $counts['failed'] ?? 0 }} failed, {{ $counts['skipped'] ?? 0 }} skipped
                    </p>
                    @if($failed->isNotEmpty())
                        <ul class="mt-2 space-y-0.5 text-xs text-gray-500">
                            @foreach($failed as $item)<li>{{ $item->title }} <span class="text-gray-400">({{ str_replace('_', ' ', $item->reason) }})</span></li>@endforeach
                        </ul>
                    @endif
                </div>
                @if($working)
                    <x-secondary-button size="sm" wire:click="cancel" data-test="import-cancel">Cancel what is still waiting</x-secondary-button>
                @else
                    <x-secondary-button size="sm" wire:click="another" data-test="import-another">Import something else</x-secondary-button>
                @endif
            @else
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <x-input-label for="import-root-{{ $serverId }}" value="Folder (optional)" />
                        <x-text-input id="import-root-{{ $serverId }}" wire:model="root" class="w-full" placeholder="Muziek/Albums" />
                    </div>
                    <div>
                        <x-input-label for="import-album-{{ $serverId }}" value="Album contains (optional)" />
                        <x-text-input id="import-album-{{ $serverId }}" wire:model="album" class="w-full" />
                    </div>
                </div>

                <x-secondary-button size="md" wire:click="check" data-test="import-check">Check what would be imported</x-secondary-button>

                @if($error)<x-alert type="error" data-test="import-error">{{ $error }}</x-alert>@endif

                @if($plan)
                    <div class="rounded-2xl border border-gray-100 p-4 text-sm dark:border-stone-800" data-test="import-plan">
                        <p class="font-medium text-gray-900 dark:text-gray-100">
                            {{ $plan['importable'] }} of {{ $plan['total'] }} {{ Str::plural('track', $plan['total']) }} will be copied,
                            {{ $plan['bytes'] >= 1024 ** 3 ? number_format($plan['bytes'] / 1024 ** 3, 2).' GB' : number_format($plan['bytes'] / 1024 ** 2, 1).' MB' }}.
                        </p>
                        <p class="mt-1 text-gray-600 dark:text-gray-400">
                            Free on the library: {{ $plan['free_bytes'] === null ? 'unknown' : number_format($plan['free_bytes'] / 1024 ** 3, 1).' GB' }}.
                            The DLNA source stays linked to the copied files.
                        </p>
                        @if($plan['skipped'])
                            <details class="mt-2 text-xs text-gray-500">
                                <summary class="cursor-pointer">Skipped: {{ collect($plan['skipped'])->map(fn ($n, $r) => $n.' '.str_replace('_', ' ', $r))->implode(', ') }}</summary>
                                <ul class="mt-1 space-y-0.5">@foreach($plan['skips'] as $s)<li>{{ $s['title'] }} <span class="text-gray-400">({{ str_replace('_', ' ', $s['reason']) }})</span></li>@endforeach</ul>
                            </details>
                        @endif
                    </div>
                    @unless($plan['enough_space'])
                        <x-alert type="warning">This does not fit on the library location (a margin is kept free).</x-alert>
                    @endunless
                    <x-primary-button size="md" wire:click="start" :disabled="$plan['importable'] === 0 || !$plan['enough_space']" data-test="import-start"><i class="fa-solid fa-play"></i>Start import</x-primary-button>
                @endif
            @endif
        </x-card>
    @endif
</div>

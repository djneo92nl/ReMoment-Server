<div wire:poll.5s>
    @if($node)
        @php($label = 'text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400 mb-2')
        <section class="space-y-6" data-test="node-panel">
            <div>
                <h2 class="{{ $label }}"><i class="fa-solid fa-server mr-1.5"></i>Node</h2>
                <div class="flex flex-wrap items-center gap-2 text-sm">
                    <span class="font-medium text-gray-900 dark:text-gray-100" data-test="node-name">{{ $node->name ?: 'node #'.$node->id }}</span>
                    @if($online)
                        <x-badge variant="neutral" data-test="node-online">Online</x-badge>
                    @else
                        <x-badge variant="danger" data-test="node-offline">Offline</x-badge>
                    @endif
                    @if($node->label)<x-badge variant="outline">{{ $node->label }}</x-badge>@endif
                    @foreach($roles as $role => $on)
                        <x-badge :variant="$on ? 'outline' : 'neutral'" data-test="role-{{ $role }}">{{ \App\Domain\Node\NodeRoles::ROLES[$role] ?? $role }}{{ $on ? '' : ' (off)' }}</x-badge>
                    @endforeach
                </div>
                <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                    @if($node->last_seen_at)seen {{ $node->last_seen_at->diffForHumans() }}@else never seen @endif
                    @if(isset($status['uptime_seconds'])) · up {{ \Carbon\CarbonInterval::seconds((int) $status['uptime_seconds'])->cascade()->forHumans(['short' => true, 'parts' => 2]) }}@endif
                    @if(isset($status['disk_free_bytes'])) · {{ number_format($status['disk_free_bytes'] / 1073741824, 0) }} GB free @endif
                </p>
                @if($error)<x-alert type="error" class="mt-3" data-test="node-error">{{ $error }}</x-alert>@endif
            </div>

            @if($ripper)
                <livewire:rip-disc :node-id="$node->id" :key="'rip-'.$node->id" />
            @endif

            @if($lineIn)
                <div data-test="node-line-in"
                     x-data="{ target: '{{ $targets[0]['id'] ?? '' }}', busy: false, done: null, error: null,
                        async play() {
                            if (!this.target) return;
                            this.busy = true; this.done = null; this.error = null;
                            try {
                                const r = await fetch('{{ url('/api/devices') }}/' + this.target + '/line-in', { method: 'POST', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ node_id: {{ $node->id }} }) });
                                const body = await r.json();
                                if (r.ok) { this.done = this.target; } else { this.error = body.message || 'The line-in did not start.'; }
                            } catch (e) { this.error = 'The server could not be reached.'; }
                            this.busy = false;
                        } }">
                    <h2 class="{{ $label }}"><i class="fa-solid fa-record-vinyl mr-1.5"></i>Line-in</h2>
                    <div class="space-y-3 text-sm">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="text-gray-900 dark:text-gray-100" data-test="line-in-input">
                                {{ collect($lineIn['inputs'])->pluck('label')->filter()->join(', ') ?: 'No input chosen on the node' }}
                            </span>
                            @if($lineIn['live'])
                                <x-badge variant="neutral" data-test="line-in-live">Live · {{ $lineIn['listeners'] }} {{ \Illuminate\Support\Str::plural('listener', $lineIn['listeners']) }}</x-badge>
                            @elseif($lineIn['node_state'] === 'error')
                                <x-badge variant="danger">Error</x-badge>
                            @else
                                <x-badge variant="outline">{{ ucfirst($lineIn['node_state']) }}</x-badge>
                            @endif
                        </div>
                        @if($lineIn['node_state'] === 'error' && $lineIn['detail'])
                            <p class="text-xs text-red-600 dark:text-red-400" data-test="line-in-detail">{{ $lineIn['detail'] }}</p>
                        @endif
                        @if($listening)
                            <p class="text-xs text-gray-500 dark:text-gray-400" data-test="line-in-listening">Playing on {{ implode(', ', $listening) }}.</p>
                        @endif

                        @if($targets)
                            <div class="flex flex-wrap items-center gap-3">
                                <select x-model="target" class="rounded-xl border-gray-200 bg-white text-sm dark:border-stone-800 dark:bg-stone-900" data-test="line-in-target">
                                    @foreach($targets as $t)<option value="{{ $t['id'] }}">{{ $t['name'] }}</option>@endforeach
                                </select>
                                <x-secondary-button type="button" x-on:click="play()" x-bind:disabled="busy || !{{ $online ? 'true' : 'false' }}" data-test="line-in-play"><i class="fa-solid fa-play"></i> Play on this device</x-secondary-button>
                                @auth
                                    @if($lineIn['live'])
                                        <x-secondary-button type="button" wire:click="stopLineIn" data-test="line-in-stop"><i class="fa-solid fa-stop"></i> Stop line-in</x-secondary-button>
                                    @endif
                                @endauth
                                <span x-show="done" x-cloak class="text-xs text-emerald-600 dark:text-emerald-400">Playing</span>
                            </div>
                        @else
                            <p class="text-xs text-gray-500 dark:text-gray-400">No device that can play a stream is set up.</p>
                        @endif
                        <p x-show="busy" x-cloak class="text-xs text-gray-500">Starting the capture on the node...</p>
                        <p x-show="error" x-cloak x-text="error" class="text-xs text-red-600 dark:text-red-400"></p>
                        <p class="text-xs text-gray-500 dark:text-gray-400">Plays as a stream with 2 to 5 seconds of delay: fine for a turntable or CD player, not for TV.</p>
                    </div>
                </div>
            @endif

            @if($cd)
                <div data-test="node-cd"
                     x-data="{ target: '{{ $targets[0]['id'] ?? '' }}', busy: null, done: null, error: null,
                        async play(track) {
                            if (!this.target) return;
                            this.busy = track; this.done = null; this.error = null;
                            try {
                                const r = await fetch('{{ url('/api/devices') }}/' + this.target + '/cd-player', { method: 'POST', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ node_id: {{ $node->id }}, track: track }) });
                                const body = await r.json();
                                if (r.ok) { this.done = track; } else { this.error = body.message || 'The disc did not start.'; }
                            } catch (e) { this.error = 'The server could not be reached.'; }
                            this.busy = null;
                        } }">
                    <h2 class="{{ $label }}"><i class="fa-solid fa-compact-disc mr-1.5"></i>CD player</h2>
                    <div class="space-y-3 text-sm">
                        <div class="flex flex-wrap items-center gap-2">
                            @if($cd['live'])
                                <x-badge variant="neutral" data-test="cd-live">Playing{{ $cd['track'] ? ' from track '.$cd['track'] : '' }} · {{ $cd['listeners'] }} {{ \Illuminate\Support\Str::plural('listener', $cd['listeners']) }}</x-badge>
                            @elseif($cd['node_state'] === 'error')
                                <x-badge variant="danger">Error</x-badge>
                            @elseif($cd['disc'] === null)
                                <x-badge variant="outline" data-test="cd-unknown">Disc not checked</x-badge>
                            @elseif(!$cd['disc']['present'])
                                <x-badge variant="outline" data-test="cd-empty">No disc</x-badge>
                            @elseif(!$cd['disc']['audio'])
                                <x-badge variant="outline">Not an audio CD</x-badge>
                            @else
                                <x-badge variant="neutral" data-test="cd-ready">Audio CD · {{ count($cd['disc']['tracks']) }} tracks</x-badge>
                            @endif
                            @auth
                                <x-secondary-button size="sm" type="button" wire:click="checkDisc" data-test="cd-check"><i class="fa-solid fa-magnifying-glass"></i> Check the disc</x-secondary-button>
                                @if($cd['live'])
                                    <x-secondary-button size="sm" type="button" wire:click="stopCd" data-test="cd-stop"><i class="fa-solid fa-stop"></i> Stop CD</x-secondary-button>
                                @endif
                            @endauth
                        </div>
                        @if($cd['node_state'] === 'error' && $cd['detail'])
                            <p class="text-xs text-red-600 dark:text-red-400" data-test="cd-detail">{{ $cd['detail'] }}</p>
                        @endif
                        @if($cdListening)
                            <p class="text-xs text-gray-500 dark:text-gray-400" data-test="cd-listening">Playing on {{ implode(', ', $cdListening) }}.</p>
                        @endif

                        @if($cd['disc'] && $cd['disc']['present'] && $cd['disc']['audio'] && $cd['disc']['tracks'])
                            @if($targets)
                                <select x-model="target" class="rounded-xl border-gray-200 bg-white text-sm dark:border-stone-800 dark:bg-stone-900" data-test="cd-target">
                                    @foreach($targets as $t)<option value="{{ $t['id'] }}">{{ $t['name'] }}</option>@endforeach
                                </select>
                            @endif
                            <ul class="divide-y divide-gray-100 rounded-2xl border border-gray-100 dark:divide-stone-800/70 dark:border-stone-800" data-test="cd-tracks">
                                @foreach($cd['disc']['tracks'] as $track)
                                    <li class="flex items-center gap-3 px-4 py-2">
                                        <span class="w-6 text-right tabular-nums text-gray-400">{{ $track['number'] }}</span>
                                        <span class="flex-1 tabular-nums text-gray-500">{{ intdiv($track['seconds'], 60) }}:{{ str_pad((string) ($track['seconds'] % 60), 2, '0', STR_PAD_LEFT) }}</span>
                                        @if($targets)
                                            <x-secondary-button size="sm" type="button" x-on:click="play({{ $track['number'] }})" x-bind:disabled="busy !== null || !{{ $online ? 'true' : 'false' }}" data-test="cd-play-{{ $track['number'] }}"><i class="fa-solid fa-play"></i> Play</x-secondary-button>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                            @unless($targets)<p class="text-xs text-gray-500 dark:text-gray-400">No device that can play a stream is set up.</p>@endunless
                        @elseif($cd['disc'] === null)
                            <p class="text-xs text-gray-500 dark:text-gray-400">Put an audio CD in the drive and check the disc to see its tracks.</p>
                        @endif
                        <p x-show="busy !== null" x-cloak class="text-xs text-gray-500">Starting the disc on the node...</p>
                        <p x-show="done !== null" x-cloak class="text-xs text-emerald-600 dark:text-emerald-400">Playing</p>
                        <p x-show="error" x-cloak x-text="error" class="text-xs text-red-600 dark:text-red-400"></p>
                        <p class="text-xs text-gray-500 dark:text-gray-400">Plays as a stream with a few seconds of delay. The drive is shared with ripping: stop the CD before you rip.</p>
                    </div>
                </div>
            @endif
        </section>
    @endif
</div>

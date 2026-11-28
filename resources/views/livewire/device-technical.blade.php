<div wire:poll.5s class="space-y-12" data-test="device-technical">
    @php
        $label = 'text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400 mb-3';
        $problem = $status['problem'];
        $listener = $status['listener'];
        $stateVariant = ['playing' => 'success', 'paused' => 'warning', 'standby' => 'neutral', 'unreachable' => 'danger'][$status['state']] ?? 'neutral';
        $fmtUptime = fn ($v) => $v === null ? '—' : rtrim(rtrim(number_format($v, 1), '0'), '.').'%';
    @endphp

    @if($notice)
        <x-alert :type="$failed ? 'error' : 'success'" data-test="technical-notice">{{ $notice }}</x-alert>
    @endif

    {{-- Anchor row --}}
    <nav class="flex flex-wrap gap-x-5 gap-y-1 text-sm text-gray-500 dark:text-gray-400" aria-label="Sections">
        @foreach(['health' => 'Health', 'connection' => 'Connection', 'timeline' => 'Timeline', 'capabilities' => 'Capabilities', 'features' => 'Features', 'live' => 'Live state', 'meta' => 'Meta', 'use' => 'Use this device'] as $id => $text)
            <a href="#{{ $id }}" class="hover:text-gray-900 dark:hover:text-gray-100 transition-colors">{{ $text }}</a>
        @endforeach
    </nav>

    {{-- 1. Health strip --}}
    <section id="health" data-test="health-strip">
        <h2 class="{{ $label }}">Health</h2>
        <x-card class="p-6 space-y-5">
            <div class="flex flex-wrap items-center gap-2">
                <x-badge :variant="$stateVariant" data-test="health-state">{{ ucfirst($status['state'] ?? 'unreachable') }}</x-badge>
                <x-badge variant="outline" data-test="health-listener">Listener {{ $listener['running'] ? 'running' : ($listener['state'] ?? 'not running') }}</x-badge>
                @if($status['expected_offline'])<x-badge variant="info">Expected offline</x-badge>@endif
                @foreach($status['battery'] ? [$status['battery']] : [] as $battery)
                    <x-badge :variant="$battery['level'] <= 15 && !$battery['charging'] ? 'warning' : 'outline'">Battery {{ $battery['level'] }}%{{ $battery['charging'] ? ' charging' : '' }}</x-badge>
                @endforeach
            </div>

            <p class="text-sm {{ $problem ? 'text-red-600 dark:text-red-400' : 'text-gray-700 dark:text-gray-300' }}" data-test="health-verdict">
                {{ $problem['message'] ?? ($status['expected_offline'] ? 'Expected to be off: not counted in the fleet health.' : 'Healthy.') }}
            </p>

            <dl class="grid grid-cols-2 gap-x-6 gap-y-4 text-sm sm:grid-cols-4">
                <div><dt class="text-gray-500">Uptime 24 h</dt><dd class="tabular-nums font-medium text-gray-900 dark:text-gray-100" data-test="uptime-24">{{ $fmtUptime($status['uptime']['h24']) }}</dd></div>
                <div><dt class="text-gray-500">Uptime 7 d</dt><dd class="tabular-nums font-medium text-gray-900 dark:text-gray-100">{{ $fmtUptime($status['uptime']['d7']) }}</dd></div>
                <div><dt class="text-gray-500">Drops in 24 h</dt><dd class="tabular-nums font-medium text-gray-900 dark:text-gray-100" data-test="flaps">{{ $status['flaps_24h'] }}</dd></div>
                <div><dt class="text-gray-500">Latency (p50 / p95)</dt><dd class="tabular-nums font-medium text-gray-900 dark:text-gray-100" data-test="latency">{{ $status['latency_ms'] ? $status['latency_ms']['p50'].' / '.$status['latency_ms']['p95'].' ms' : '—' }}</dd></div>
                <div><dt class="text-gray-500">Last seen</dt><dd class="font-medium text-gray-900 dark:text-gray-100">{{ $device->last_seen?->diffForHumans() ?? 'Never' }}</dd></div>
                <div><dt class="text-gray-500">Last event</dt><dd class="font-medium text-gray-900 dark:text-gray-100">{{ $status['last_event_at'] ? \Carbon\Carbon::parse($status['last_event_at'])->diffForHumans() : '—' }}</dd></div>
                <div><dt class="text-gray-500">Listener since</dt><dd class="font-medium text-gray-900 dark:text-gray-100">{{ $listener['since'] ? \Carbon\Carbon::createFromTimestamp($listener['since'])->diffForHumans() : '—' }}</dd></div>
                <div><dt class="text-gray-500">Failures</dt><dd class="tabular-nums font-medium text-gray-900 dark:text-gray-100">{{ $listener['failures'] }}</dd></div>
            </dl>

            {{-- 7 days, one bar per hour --}}
            <div>
                <div class="flex h-6 gap-px" role="img" aria-label="Reachability of the last seven days, one bar per hour" data-test="state-strip">
                    @foreach($strip as $hour)
                        <span @class(['flex-1 rounded-sm', 'bg-emerald-500/70' => $hour === 'up', 'bg-red-500/80' => $hour === 'down', 'bg-gray-200 dark:bg-stone-800' => $hour === 'unknown'])></span>
                    @endforeach
                </div>
                <p class="mt-1 flex justify-between text-xs text-gray-400 dark:text-gray-600"><span>7 days ago</span><span>now</span></p>
            </div>

            @if($admin)
                <div class="flex flex-wrap gap-2" data-test="technical-actions">
                    <x-secondary-button size="md" wire:click="diagnose" wire:loading.attr="disabled" wire:target="diagnose"><i class="fa-solid fa-stethoscope"></i>Why is it offline?</x-secondary-button>
                    <x-secondary-button size="md" wire:click="restartListener"><i class="fa-solid fa-rotate"></i>Restart listener</x-secondary-button>
                    <x-secondary-button size="md" wire:click="refreshDevice"><i class="fa-solid fa-arrows-rotate"></i>Re-read device</x-secondary-button>
                    <x-secondary-button size="md" wire:click="rediscover" wire:loading.attr="disabled" wire:target="rediscover"><i class="fa-solid fa-magnifying-glass-location"></i>Find again</x-secondary-button>
                    <x-secondary-button size="md" wire:click="toggleExpectedOffline">{{ $status['expected_offline'] ? 'Count it again' : 'Expected offline' }}</x-secondary-button>
                </div>
            @else
                <p class="text-xs text-gray-500">The checks and restarts need the admin login.</p>
            @endif

            @if($ladder)
                <div class="space-y-2 text-sm" data-test="ladder">
                    @foreach($ladder['rungs'] as $rung)
                        <div class="flex items-start gap-3">
                            <i @class(['fa-solid mt-0.5 w-4 text-center', 'fa-circle-check text-emerald-500' => $rung['ok'] === true, 'fa-circle-xmark text-red-500' => $rung['ok'] === false, 'fa-circle-minus text-gray-400' => $rung['ok'] === null])></i>
                            <div class="min-w-0"><span class="font-medium text-gray-900 dark:text-gray-100">{{ $rung['label'] }}</span>
                                @if($rung['ms'] !== null)<span class="text-xs text-gray-400 tabular-nums"> {{ $rung['ms'] }} ms</span>@endif
                                <p class="text-xs text-gray-500 dark:text-gray-400 break-words">{{ $rung['detail'] }}</p></div>
                        </div>
                    @endforeach
                    <p class="pt-1 font-medium {{ $ladder['ok'] ? 'text-emerald-600 dark:text-emerald-400' : 'text-gray-900 dark:text-gray-100' }}" data-test="ladder-verdict">{{ $ladder['verdict'] }}</p>
                </div>
            @endif
        </x-card>
    </section>

    {{-- 2. Connection and driver lint --}}
    <section id="connection" class="flat grid gap-x-16 gap-y-8 lg:grid-cols-2">
        <div>
            <h2 class="{{ $label }}">Connection</h2>
            <dl class="divide-y divide-gray-200 dark:divide-stone-800 text-sm [&>div]:py-3">
                <x-detail-row label="Address" mono>{{ $device->ip_address ?: 'virtual' }}</x-detail-row>
                <x-detail-row label="Ports tried" mono>{{ implode(', ', $diagnostics['device']['ports']) }}</x-detail-row>
                <x-detail-row label="UUID" mono>{{ $device->uuid }}</x-detail-row>
                <x-detail-row label="Driver" mono>{{ $device->device_driver ?: '—' }}</x-detail-row>
            </dl>
            <h3 class="{{ $label }} mt-6">Address history</h3>
            @forelse($diagnostics['ip_history'] as $change)
                <p class="text-sm text-gray-700 dark:text-gray-300" data-test="ip-change"><span class="font-mono text-xs">{{ $change['from'] ?? '—' }} → {{ $change['to'] ?? '—' }}</span> <span class="text-xs text-gray-400">{{ \Carbon\Carbon::parse($change['at'])->diffForHumans() }}</span></p>
            @empty
                <p class="text-sm text-gray-500">The address has not changed since the log began.</p>
            @endforelse
            @if(count($diagnostics['ip_history']) > 1)
                <p class="mt-2 text-xs text-gray-500">The address changed more than once: a DHCP reservation for this device in your router keeps it fixed.</p>
            @endif
        </div>
        <div>
            <h2 class="{{ $label }}">Driver check</h2>
            @forelse($lint as $issue)
                <x-alert :type="$issue['level'] === 'error' ? 'error' : 'warning'" class="mb-2" data-test="lint-{{ $issue['code'] }}">{{ $issue['message'] }}</x-alert>
            @empty
                <p class="text-sm text-gray-500" data-test="lint-ok">The driver class exists, matches the model and can be built.</p>
            @endforelse
        </div>
    </section>

    {{-- 3. Timeline --}}
    <section id="timeline" data-test="timeline">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <h2 class="{{ $label }} !mb-0">Timeline</h2>
            <div class="flex flex-wrap gap-1.5">
                @foreach($kindOptions as $kind)
                    <button type="button" wire:click="$set('kinds', {{ in_array($kind, $kinds, true) ? json_encode(array_values(array_diff($kinds, [$kind]))) : json_encode([...$kinds, $kind]) }})"
                            class="rounded-full border px-2.5 py-0.5 text-xs transition-colors {{ in_array($kind, $kinds, true) ? 'border-gray-900 bg-gray-900 text-white dark:border-stone-600 dark:bg-stone-700' : 'border-gray-200 text-gray-500 hover:bg-gray-50 dark:border-stone-700 dark:hover:bg-stone-800' }}">{{ str_replace('_', ' ', $kind) }}</button>
                @endforeach
            </div>
        </div>
        <div class="mt-4 divide-y divide-gray-200 dark:divide-stone-800 text-sm">
            @forelse($events as $event)
                @php $d = $event->data ?? []; @endphp
                <div class="flex flex-wrap items-baseline gap-x-3 py-2.5" data-test="event-{{ $event->kind }}">
                    <span class="w-28 shrink-0 text-xs text-gray-400 tabular-nums" title="{{ $event->created_at }}">{{ $event->created_at->diffForHumans(null, true, true) }} ago</span>
                    <x-badge variant="outline">{{ str_replace('_', ' ', $event->kind) }}</x-badge>
                    <span class="min-w-0 text-gray-700 dark:text-gray-300 break-words">
                        @switch($event->kind)
                            @case('state'){{ ($d['from'] ?? 'unknown') }} → {{ $d['to'] ?? '?' }}@break
                            @case('listener'){{ $d['state'] ?? '' }}{{ isset($d['reason']) ? ': '.$d['reason'] : '' }}@break
                            @case('listener_error'){{ $d['message'] ?? '' }}@break
                            @case('ip_change'){{ $d['from'] ?? '—' }} → {{ $d['to'] ?? '—' }}@break
                            @case('stale')no report for {{ \Carbon\CarbonInterval::seconds((int) ($d['silent_for'] ?? 0))->cascade()->forHumans(['short' => true, 'parts' => 2]) }}, marked unreachable@break
                            @case('command'){{ $d['action'] ?? '' }} {{ $d['ms'] ?? '?' }} ms{{ isset($d['error']) ? ': '.$d['error'] : ' (slow)' }}@break
                            @case('alert'){{ $d['kind'] ?? '' }} {{ ($d['resolved'] ?? false) ? 'resolved' : 'raised' }}@break
                            @default{{ json_encode($d) }}
                        @endswitch
                    </span>
                </div>
            @empty
                <p class="py-4 text-gray-500">Nothing logged yet{{ $kinds ? ' for these kinds' : '' }}. Events are written when something changes.</p>
            @endforelse
        </div>
        <p class="mt-3 text-xs text-gray-500">Kept 30 days. <code class="font-mono">GET /api/devices/{{ $device->id }}/events</code></p>
    </section>

    {{-- 4. Capabilities with reasons --}}
    <section id="capabilities" data-test="capabilities">
        <h2 class="{{ $label }}">Capabilities</h2>
        <div class="divide-y divide-gray-200 dark:divide-stone-800 text-sm">
            @foreach($reasons as $cap)
                <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-0.5 py-2.5" data-test="cap-{{ $cap['name'] }}">
                    <span class="flex items-center gap-2 {{ $cap['supported'] ? 'text-gray-900 dark:text-gray-100' : 'text-gray-400 dark:text-gray-600' }}">
                        <i class="fa-solid {{ $cap['supported'] ? 'fa-circle-check text-emerald-500' : 'fa-circle-minus' }} w-4 text-center"></i>
                        <span class="font-mono text-xs">{{ $cap['name'] }}</span>
                    </span>
                    <span class="text-xs text-gray-500 dark:text-gray-400">{{ $cap['reason'] }}</span>
                </div>
            @endforeach
        </div>
        <p class="mt-3 text-xs text-gray-500">Nothing here is marked as verified on real hardware: much driver behaviour is untested. <code class="font-mono">GET /api/devices/{{ $device->id }}/capabilities</code></p>
    </section>

    {{-- 4b. Features: everything the device can do or tell, from its contracts and from itself --}}
    <section id="features" data-test="features" x-data="{ filter: '' }">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <h2 class="{{ $label }} !mb-0">Features</h2>
            <div class="flex items-center gap-3">
                <x-text-input type="search" x-model="filter" placeholder="Filter features" class="w-48" aria-label="Filter features" />
                @if($admin)<x-secondary-button size="sm" wire:click="scanFeatures" wire:loading.attr="disabled" wire:target="scanFeatures"><i class="fa-solid fa-radar"></i>{{ $featuresScanned ? 'Scan again' : 'Scan device' }}</x-secondary-button>@endif
            </div>
        </div>
        <p class="mt-2 text-xs text-gray-500">Standard operations of the driver contracts and what the device describes about itself. Features marked untested have not been tried on real hardware. <code class="font-mono">GET /api/devices/{{ $device->id }}/features</code></p>
        @unless($featuresScanned)
            <p class="mt-2 text-xs text-gray-500">The device has not been scanned: only standard features, manifests and custom features are listed.</p>
        @endunless

        <div class="mt-4 space-y-6">
            @foreach($features as $group => $rows)
                <div wire:key="fg-{{ $group }}">
                    <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-400 dark:text-gray-600">{{ $group }}</h3>
                    <div class="divide-y divide-gray-200 dark:divide-stone-800 text-sm">
                        @foreach($rows as $row)
                            @php($f = $row['feature'])
                            @php($result = $featureResults[$f->key] ?? null)
                            <div wire:key="f-{{ $f->key }}" x-show="!filter || {{ json_encode(mb_strtolower($f->key.' '.$f->label)) }}.includes(filter.toLowerCase())" class="py-3 {{ $row['supported'] ? '' : 'opacity-50' }}" data-test="feature-{{ $f->key }}">
                                <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
                                    <div class="min-w-0">
                                        <span class="font-medium text-gray-900 dark:text-gray-100">{{ $f->label }}</span>
                                        <span class="ml-2 inline-flex flex-wrap gap-1 align-middle">
                                            <x-badge variant="{{ ['safe' => 'neutral', 'changes_state' => 'outline', 'dangerous' => 'danger'][$f->risk] }}">{{ str_replace('_', ' ', $f->risk) }}</x-badge>
                                            <x-badge variant="{{ in_array($f->verified, ['hardware', 'household'], true) ? 'success' : 'neutral' }}">{{ $f->verified }}</x-badge>
                                            @if($f->source !== 'contract')<x-badge variant="outline">{{ $f->source }}</x-badge>@endif
                                        </span>
                                        <p class="font-mono text-xs text-gray-400 dark:text-gray-600 break-all">{{ $f->key }}</p>
                                    </div>

                                    @if($row['supported'])
                                    <div class="flex flex-wrap items-center gap-2">
                                        @if($f->writable && $f->kind !== 'readonly')
                                            @foreach($f->params as $name => $schema)
                                                @continue($schema['hidden'] ?? false)
                                                @if(($schema['type'] ?? '') === 'boolean')
                                                    <label class="flex items-center gap-2 text-xs text-gray-500"><input type="checkbox" wire:model="inputs.{{ $f->key }}.{{ $name }}" class="rounded border-gray-300 dark:border-stone-600">{{ $schema['label'] ?? ($name === 'value' ? 'on' : $name) }}</label>
                                                @elseif(($schema['type'] ?? '') === 'enum')
                                                    <x-select size="sm" wire:model="inputs.{{ $f->key }}.{{ $name }}" aria-label="{{ $schema['label'] ?? $name }}"><option value="">{{ $schema['label'] ?? $name }}…</option>@foreach($schema['options'] as $opt)<option value="{{ $opt }}">{{ $opt }}</option>@endforeach</x-select>
                                                @elseif(in_array($schema['type'] ?? '', ['integer', 'number'], true))
                                                    <x-text-input type="number" wire:model="inputs.{{ $f->key }}.{{ $name }}" class="w-24" min="{{ $schema['min'] ?? '' }}" max="{{ $schema['max'] ?? '' }}" step="{{ $schema['step'] ?? 1 }}" placeholder="{{ $schema['label'] ?? $name }}" aria-label="{{ $schema['label'] ?? $name }}" />
                                                @else
                                                    <x-text-input type="text" wire:model="inputs.{{ $f->key }}.{{ $name }}" class="w-40" placeholder="{{ $schema['label'] ?? $name }}" aria-label="{{ $schema['label'] ?? $name }}" />
                                                @endif
                                            @endforeach
                                            @if($f->risk === 'dangerous')
                                                <x-secondary-button size="sm" wire:click="runFeature('{{ $f->key }}')" wire:confirm="This can lock the device out or break it. Run {{ $f->label }}?" :disabled="!$admin" title="{{ $admin ? '' : 'Needs the admin login' }}">{{ $f->kind === 'button' ? 'Run' : 'Set' }}</x-secondary-button>
                                            @else
                                                <x-secondary-button size="sm" wire:click="runFeature('{{ $f->key }}')">{{ $f->kind === 'button' ? 'Run' : 'Set' }}</x-secondary-button>
                                            @endif
                                        @endif
                                        @if($f->readable)
                                            <x-secondary-button size="sm" wire:click="readFeature('{{ $f->key }}')" aria-label="Read {{ $f->label }}"><i class="fa-solid fa-eye"></i>Read</x-secondary-button>
                                        @endif
                                    </div>
                                    @endif
                                </div>

                                @unless($row['supported'])<p class="mt-1 text-xs text-gray-500">{{ $row['reason'] }}</p>@endunless
                                @if($result)
                                    <p class="mt-2 text-xs {{ $result['ok'] ? 'text-emerald-600 dark:text-emerald-400' : 'text-red-600 dark:text-red-400' }} break-all" data-test="feature-result">
                                        {{ $result['ok'] ? (is_scalar($result['value'] ?? null) || ($result['value'] ?? null) === null ? var_export($result['value'] ?? null, true) : json_encode($result['value'], JSON_UNESCAPED_SLASHES)) : $result['message'] }}
                                        @if($result['ok'] && $admin && $f->verified === 'untested' && $f->writable)
                                            · <button type="button" wire:click="markWorked('{{ $f->key }}')" class="underline">It worked on my hardware</button>
                                        @endif
                                    </p>
                                @endif
                                @if($admin && $row['supported'] && $f->layer === 'native')
                                    <button type="button" wire:click="hideFeature('{{ $f->key }}')" class="mt-1 text-xs text-gray-400 hover:text-gray-700 dark:hover:text-gray-300">Hide</button>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>

        {{-- The request console: one GET to the device itself --}}
        @if($admin)
            <div class="mt-8 space-y-3" data-test="console">
                <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-400 dark:text-gray-600">Request console (GET only)</h3>
                <form wire:submit="consoleGet" class="flex flex-wrap items-center gap-2">
                    <x-text-input type="text" wire:model="consolePath" class="w-72 font-mono" placeholder="/path" aria-label="Path" />
                    <x-text-input type="number" wire:model="consolePort" class="w-24" placeholder="port" aria-label="Port" />
                    <x-secondary-button size="md" type="submit">GET</x-secondary-button>
                </form>
                @if($consoleResult)
                    <p class="text-xs text-gray-500" data-test="console-status">{{ $consoleResult['status'] ?: 'no answer' }} · {{ $consoleResult['ms'] }} ms · {{ $consoleResult['content_type'] }}</p>
                    @if($pointers)
                        <div class="max-h-64 overflow-y-auto rounded-xl border border-gray-200 dark:border-stone-800 text-xs">
                            @foreach($pointers as $pointer => $preview)
                                <button type="button" wire:click="pickPointer('{{ $pointer }}')" class="flex w-full justify-between gap-4 px-3 py-1.5 text-left hover:bg-gray-50 dark:hover:bg-stone-800 {{ $newPointer === $pointer ? 'bg-gray-100 dark:bg-stone-800' : '' }}"><span class="font-mono break-all">{{ $pointer }}</span><span class="shrink-0 text-gray-500">{{ $preview }}</span></button>
                            @endforeach
                        </div>
                        <form wire:submit="makeFeature" class="flex flex-wrap items-center gap-2">
                            <x-text-input type="text" wire:model="newLabel" placeholder="Label" class="w-48" aria-label="Label" />
                            <span class="font-mono text-xs text-gray-500">{{ $newPointer !== '' ? $newPointer : 'click a field above' }}</span>
                            <x-secondary-button size="md" type="submit">Make this a feature</x-secondary-button>
                        </form>
                    @else
                        <pre class="max-h-64 overflow-auto rounded-xl border border-gray-200 p-3 text-xs dark:border-stone-800">{{ \Illuminate\Support\Str::limit((string) ($consoleResult['body'] ?? ''), 4000) }}</pre>
                    @endif
                @endif
                <p class="text-xs text-gray-500">Only GET, only to this device. Read-only features are made here; a feature that changes something is added with <code class="font-mono">POST /api/admin/devices/{{ $device->id }}/features/custom</code>.</p>
            </div>
        @endif
    </section>

    {{-- 5. Live state --}}
    <section id="live" class="flat" data-test="live-state">
        <h2 class="{{ $label }}">Live state</h2>
        <p class="mb-3 text-xs text-gray-500">What the server holds for this device right now (the cache its listener fills).</p>
        <dl class="divide-y divide-gray-200 dark:divide-stone-800 text-sm [&>div]:py-2.5">
            @foreach($diagnostics['cache'] as $key => $value)
                <div class="flex flex-col gap-1 sm:flex-row sm:justify-between sm:gap-4">
                    <dt class="font-mono text-xs text-gray-500">{{ $key }}</dt>
                    <dd class="font-mono text-xs text-gray-800 dark:text-gray-200 sm:text-right break-all">{{ $value === null ? 'not cached' : (is_scalar($value) ? var_export($value, true) : json_encode($value, JSON_UNESCAPED_SLASHES)) }}</dd>
                </div>
            @endforeach
        </dl>
        <h3 class="{{ $label }} mt-6">Latest calls</h3>
        @forelse(array_slice($diagnostics['timings'], 0, 10) as $call)
            <p class="flex justify-between text-xs tabular-nums {{ $call['ok'] ? 'text-gray-600 dark:text-gray-400' : 'text-red-600 dark:text-red-400' }}"><span>{{ $call['at'] }} {{ $call['action'] }}</span><span>{{ $call['ms'] }} ms{{ $call['ok'] ? '' : ' failed' }}</span></p>
        @empty
            <p class="text-sm text-gray-500">No call went through the server yet.</p>
        @endforelse
    </section>

    {{-- 6. Meta --}}
    <section id="meta" class="flat" data-test="meta">
        <h2 class="{{ $label }}">Meta</h2>
        @if($diagnostics['meta'])
            <dl class="divide-y divide-gray-200 dark:divide-stone-800 text-sm [&>div]:py-2.5">
                @foreach($diagnostics['meta'] as $row)
                    <x-detail-row :label="$row['key']" mono>{{ preg_match('/pass|secret|token|psk|key/i', $row['key']) ? '[hidden]' : $row['value'] }}</x-detail-row>
                @endforeach
            </dl>
        @else
            <p class="text-sm text-gray-500">No meta stored for this device.</p>
        @endif
    </section>

    {{-- 7. Use this device --}}
    <section id="use" class="flat" data-test="use-this-device" x-data="{ copied: null, copy(text, i) { navigator.clipboard?.writeText(text); this.copied = i; setTimeout(() => this.copied = null, 1500); } }">
        <h2 class="{{ $label }}">Use this device</h2>
        <p class="mb-3 text-xs text-gray-500">The same device from your own scripts, generated from the routes of this server.</p>
        <div class="divide-y divide-gray-200 dark:divide-stone-800 text-sm">
            @foreach($usage as $i => $row)
                <div class="flex items-center justify-between gap-3 py-2.5">
                    <div class="min-w-0">
                        <span class="text-gray-900 dark:text-gray-100">{{ $row['label'] }}</span>
                        <p class="font-mono text-xs text-gray-500 break-all"><span class="text-gray-400">{{ $row['method'] }}</span> {{ $row['url'] }}</p>
                    </div>
                    <x-secondary-button size="sm" x-on:click="copy({{ json_encode($row['curl']) }}, {{ $i }})" aria-label="Copy {{ $row['label'] }}"><i class="fa-solid fa-copy"></i><span x-text="copied === {{ $i }} ? 'Copied' : 'Copy'"></span></x-secondary-button>
                </div>
            @endforeach
        </div>
    </section>
</div>

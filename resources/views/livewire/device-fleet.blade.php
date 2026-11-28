<div @if($view === 'table') wire:poll.10s @endif class="space-y-6" data-test="device-fleet">
    @php
        $chip = 'rounded-full border px-3 py-1 text-sm transition-colors';
        $chipOn = 'border-gray-900 bg-gray-900 text-white dark:border-stone-600 dark:bg-stone-700';
        $chipOff = 'border-gray-200 text-gray-600 hover:bg-gray-50 dark:border-stone-700 dark:text-gray-400 dark:hover:bg-stone-800';
        $variants = ['playing' => 'success', 'paused' => 'warning', 'standby' => 'neutral', 'unreachable' => 'danger'];
    @endphp

    {{-- Summary strip: each number filters --}}
    <div class="flex flex-wrap items-center gap-2" data-test="fleet-summary">
        <button type="button" wire:click="filterState('')" class="{{ $chip }} {{ !$filtering ? $chipOn : $chipOff }}">{{ $summary['total'] }} {{ \Illuminate\Support\Str::plural('device', $summary['total']) }}</button>
        @foreach(['playing' => 'playing', 'paused' => 'paused', 'standby' => 'standby', 'unreachable' => 'unreachable'] as $key => $text)
            @if($summary[$key] > 0)
                <button type="button" wire:click="filterState('{{ $key }}')" class="{{ $chip }} {{ $state === $key ? $chipOn : $chipOff }}">{{ $summary[$key] }} {{ $text }}</button>
            @endif
        @endforeach
        @if($summary['problems'] > 0)
            <button type="button" wire:click="filterState('problems')" class="{{ $chip }} {{ $problems ? $chipOn : $chipOff }}" data-test="fleet-problems">{{ $summary['problems'] }} {{ \Illuminate\Support\Str::plural('problem', $summary['problems']) }}</button>
        @endif
        @if($summary['expected_offline'] > 0)
            <span class="text-sm text-gray-400 dark:text-gray-600">{{ $summary['expected_offline'] }} expected off</span>
        @endif
        <a href="{{ route('devices.events') }}" class="ml-auto text-sm text-gray-500 hover:text-gray-800 dark:hover:text-gray-200 transition-colors">Timeline &rarr;</a>
        <a href="{{ route('devices.matrix') }}" class="text-sm text-gray-500 hover:text-gray-800 dark:hover:text-gray-200 transition-colors">Capability matrix &rarr;</a>
    </div>

    {{-- Toolbar --}}
    <div class="flex flex-wrap items-center gap-3">
        <div class="w-full sm:w-64"><x-text-input type="search" wire:model.live.debounce.300ms="search" placeholder="Search name, address, model" class="w-full" aria-label="Search devices" /></div>
        <x-select wire:model.live="brand" aria-label="Brand"><option value="">All brands</option>@foreach($brands as $b)<option value="{{ $b }}">{{ $b }}</option>@endforeach</x-select>
        <x-select wire:model.live="room" aria-label="Room"><option value="">All rooms</option><option value="none">No room</option>@foreach($rooms as $r)<option value="{{ $r->id }}">{{ $r->name }}</option>@endforeach</x-select>
        <x-select wire:model.live="capability" aria-label="Capability"><option value="">Any capability</option>@foreach(['media_controls', 'volume_control', 'queue', 'multi_room', 'source_control', 'seek', 'sound_adjustment', 'bluetooth', 'battery', 'remote_control', 'stream_url'] as $c)<option value="{{ $c }}">{{ str_replace('_', ' ', $c) }}</option>@endforeach</x-select>
        @if($filtering)<button type="button" wire:click="clearFilters" class="text-sm text-gray-500 hover:text-gray-800 dark:hover:text-gray-200">Clear filters</button>@endif

        <div class="ml-auto flex items-center gap-2">
            @if($view === 'cards')
                <label class="flex items-center gap-2 text-sm text-gray-500"><input type="checkbox" wire:model.live="byRoom" class="rounded border-gray-300 dark:border-stone-600"> by room</label>
            @endif
            <div class="inline-flex rounded-xl border border-gray-200 p-0.5 dark:border-stone-700" role="group" aria-label="View">
                @foreach(['cards' => 'grip', 'table' => 'table-list'] as $mode => $icon)
                    <button type="button" wire:click="$set('view', '{{ $mode }}')" x-on:click="document.cookie = 'devices_view={{ $mode }}; path=/; max-age=31536000; samesite=lax'"
                            aria-label="{{ ucfirst($mode) }} view" aria-pressed="{{ $view === $mode ? 'true' : 'false' }}"
                            class="rounded-[10px] px-3 py-1.5 text-sm transition-colors {{ $view === $mode ? 'bg-gray-900 text-white dark:bg-stone-700' : 'text-gray-500 hover:text-gray-800 dark:hover:text-gray-200' }}"><i class="fa-solid fa-{{ $icon }}"></i></button>
                @endforeach
            </div>
        </div>
    </div>

    @if($feedback)<x-alert :type="$feedbackIsError ? 'error' : 'success'" data-test="fleet-feedback">{{ $feedback }}</x-alert>@endif

    @if($rows->isEmpty())
        <x-empty-state icon="tv"
                       :title="$filtering ? 'No device matches' : ($hiddenCount > 0 ? 'No visible devices' : 'No devices yet')"
                       :text="$filtering ? 'Change or clear the filters.' : ($hiddenCount > 0 ? 'All your devices are hidden: use the link below to show them.' : 'Add a device to start controlling your audio/video setup.')">
            @unless($filtering)
                <x-primary-button href="{{ route('devices.create') }}" size="xl"><i class="fa-solid fa-plus"></i>Add your first device</x-primary-button>
            @endunless
        </x-empty-state>
    @elseif($view === 'table')
        {{-- Bulk bar --}}
        @if(count($selected) > 0)
            <div class="flex flex-wrap items-center gap-2 text-sm" data-test="bulk-bar">
                <span class="text-gray-500">{{ count($selected) }} selected</span>
                <x-secondary-button size="sm" wire:click="bulk('pause')">Pause</x-secondary-button>
                <x-secondary-button size="sm" wire:click="bulk('standby')">Standby</x-secondary-button>
                <x-secondary-button size="sm" wire:click="bulk('{{ $hidden ? 'unhide' : 'hide' }}')">{{ $hidden ? 'Unhide' : 'Hide' }}</x-secondary-button>
                @if($admin)<x-secondary-button size="sm" wire:click="bulk('restart_listeners')">Restart listeners</x-secondary-button>@endif
                <x-select x-on:change="$wire.bulk('room', $event.target.value ? parseInt($event.target.value) : null); $event.target.selectedIndex = 0" aria-label="Move to room"><option value="" selected disabled>Move to room…</option><option value="">No room</option>@foreach($rooms as $r)<option value="{{ $r->id }}">{{ $r->name }}</option>@endforeach</x-select>
            </div>
        @endif

        <div class="overflow-x-auto rounded-2xl border border-gray-200/70 bg-white dark:border-stone-800 dark:bg-stone-900" data-test="device-table">
            <table class="min-w-full text-sm">
                <thead class="text-left text-xs uppercase tracking-wider text-gray-400 dark:text-gray-600">
                    <tr class="border-b border-gray-200 dark:border-stone-800">
                        <th class="w-10 px-4 py-3"><input type="checkbox" aria-label="Select all" x-on:change="$wire.set('selected', $event.target.checked ? {{ json_encode($rows->pluck('device.id')->all()) }} : [])" class="rounded border-gray-300 dark:border-stone-600"></th>
                        @foreach(['name' => 'Device', 'state' => 'State'] as $col => $text)
                            <th class="px-4 py-3"><button type="button" wire:click="sortBy('{{ $col }}')" class="font-semibold uppercase tracking-wider">{{ $text }}@if($sort === $col) {{ $dir === 'asc' ? '↑' : '↓' }}@endif</button></th>
                        @endforeach
                        <th class="px-4 py-3">Address</th>
                        <th class="px-4 py-3">Driver</th>
                        <th class="px-4 py-3">Listener</th>
                        @foreach(['uptime' => 'Uptime 24 h', 'latency' => 'Latency', 'room' => 'Room'] as $col => $text)
                            <th class="px-4 py-3"><button type="button" wire:click="sortBy('{{ $col }}')" class="font-semibold uppercase tracking-wider whitespace-nowrap">{{ $text }}@if($sort === $col) {{ $dir === 'asc' ? '↑' : '↓' }}@endif</button></th>
                        @endforeach
                        <th class="px-4 py-3">Problem</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-stone-800">
                    @foreach($rows as $row)
                        @php($d = $row['device'])
                        @php($s = $row['status'])
                        <tr wire:key="row-{{ $d->id }}" class="{{ $d->hidden ? 'opacity-50' : '' }}" data-test="device-row">
                            <td class="px-4 py-3"><input type="checkbox" value="{{ $d->id }}" wire:model.live="selected" aria-label="Select {{ $d->device_name }}" class="rounded border-gray-300 dark:border-stone-600"></td>
                            <td class="px-4 py-3"><a href="{{ route('devices.show', $d) }}" class="font-medium text-gray-900 hover:underline dark:text-gray-100">{{ $d->device_name }}</a><p class="text-xs text-gray-500">{{ $d->device_brand_name }}{{ $d->device_product_type ? ' · '.$d->device_product_type : '' }}</p></td>
                            <td class="px-4 py-3"><x-badge :variant="$variants[$row['state']] ?? 'neutral'">{{ ucfirst($row['state']) }}</x-badge>@if($d->expected_offline)<x-badge variant="info" class="ml-1">expected off</x-badge>@endif</td>
                            <td class="px-4 py-3 font-mono text-xs text-gray-600 dark:text-gray-400">{{ $d->ip_address ?: 'virtual' }}</td>
                            <td class="px-4 py-3 text-xs text-gray-600 dark:text-gray-400">{{ $d->device_driver_name ?: '—' }}</td>
                            <td class="px-4 py-3 text-xs text-gray-600 dark:text-gray-400">{{ $s['listener']['running'] ? 'running' : ($s['listener']['state'] ?? '—') }}</td>
                            <td class="px-4 py-3 tabular-nums text-gray-700 dark:text-gray-300">{{ ($s['uptime']['h24'] ?? null) === null ? '—' : rtrim(rtrim(number_format($s['uptime']['h24'], 1), '0'), '.').'%' }}</td>
                            <td class="px-4 py-3 tabular-nums text-gray-700 dark:text-gray-300">{{ $s['latency_ms'] ? $s['latency_ms']['p50'].' ms' : '—' }}</td>
                            <td class="px-4 py-3 text-gray-700 dark:text-gray-300">{{ $d->room?->name ?? '—' }}</td>
                            <td class="px-4 py-3 text-xs {{ $s['problem'] ? 'text-red-600 dark:text-red-400' : 'text-gray-400 dark:text-gray-600' }}" data-test="row-problem">@if($s['problem'])<a href="{{ route('devices.technical', $d) }}" class="hover:underline">{{ str_replace('_', ' ', $s['problem']['code']) }}</a>@else — @endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @elseif($groups)
        @foreach($groups as $name => $group)
            <section class="space-y-3" data-test="room-group">
                <h2 class="text-xs font-semibold uppercase tracking-wider text-gray-400 dark:text-gray-600">{{ $name !== '' ? $name : 'No room' }}</h2>
                @include('livewire.partials.device-fleet-cards', ['rows' => $group])
            </section>
        @endforeach
    @else
        @include('livewire.partials.device-fleet-cards', ['rows' => $rows])
    @endif

    @if($hiddenCount > 0)
        <div class="flex justify-center">
            <button type="button" wire:click="$toggle('hidden')" class="text-sm text-gray-400 dark:text-gray-600 hover:text-gray-600 dark:hover:text-gray-400 transition-colors">
                {{ $hidden ? 'Hide hidden devices' : "{$hiddenCount} hidden ".($hiddenCount === 1 ? 'device' : 'devices').' — show' }}
            </button>
        </div>
    @endif
</div>

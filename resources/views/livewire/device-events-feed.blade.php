<div wire:poll.15s class="space-y-4" data-test="events-feed">
    <div class="flex flex-wrap items-center gap-3">
        <x-select wire:model.live="device" aria-label="Device"><option value="">All devices</option>@foreach($devices as $d)<option value="{{ $d->id }}">{{ $d->device_name }}</option>@endforeach</x-select>
        <div class="flex flex-wrap gap-1.5">
            @foreach($kindOptions as $kind)
                <label class="cursor-pointer rounded-full border px-2.5 py-0.5 text-xs border-gray-200 text-gray-500 dark:border-stone-700 has-[:checked]:border-gray-900 has-[:checked]:bg-gray-900 has-[:checked]:text-white dark:has-[:checked]:bg-stone-700">
                    <input type="checkbox" class="sr-only" value="{{ $kind }}" wire:model.live="kinds">{{ str_replace('_', ' ', $kind) }}
                </label>
            @endforeach
        </div>
    </div>

    <div class="divide-y divide-gray-200 text-sm dark:divide-stone-800">
        @forelse($events as $event)
            @php($d = $event->data ?? [])
            <div class="flex flex-wrap items-baseline gap-x-3 py-2.5" data-test="feed-{{ $event->kind }}">
                <span class="w-28 shrink-0 text-xs tabular-nums text-gray-400" title="{{ $event->created_at }}">{{ $event->created_at->format('M j H:i:s') }}</span>
                <a href="{{ route('devices.technical', $event->device_id) }}" class="w-40 shrink-0 truncate font-medium text-gray-900 hover:underline dark:text-gray-100">{{ $event->device?->device_name ?? '#'.$event->device_id }}</a>
                <x-badge variant="outline">{{ str_replace('_', ' ', $event->kind) }}</x-badge>
                <span class="min-w-0 break-words text-gray-700 dark:text-gray-300">
                    @switch($event->kind)
                        @case('state'){{ ($d['from'] ?? 'unknown') }} → {{ $d['to'] ?? '?' }}@break
                        @case('ip_change'){{ $d['from'] ?? '—' }} → {{ $d['to'] ?? '—' }}@break
                        @case('listener'){{ $d['state'] ?? '' }}{{ isset($d['reason']) ? ': '.$d['reason'] : '' }}@break
                        @case('listener_error'){{ $d['message'] ?? '' }}@break
                        @case('command'){{ $d['action'] ?? '' }} {{ $d['ms'] ?? '?' }} ms{{ isset($d['error']) ? ': '.$d['error'] : ' (slow)' }}@break
                        @case('alert'){{ $d['kind'] ?? '' }} {{ ($d['resolved'] ?? false) ? 'resolved' : 'raised' }}@break
                        @case('stale')silent, marked unreachable@break
                        @default{{ json_encode($d) }}
                    @endswitch
                </span>
            </div>
        @empty
            <p class="py-6 text-gray-500">Nothing logged yet. Events are written when something changes.</p>
        @endforelse
    </div>
    @if($events->count() >= $limit && $limit < 200)
        <x-secondary-button size="md" wire:click="more">Show more</x-secondary-button>
    @endif
</div>

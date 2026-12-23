{{--
    Grid of six columns on a wide screen: an idle device takes a third. Playing devices come first and leave no holes:
    pairs share a row, an odd one out takes two thirds with an idle device next to it. Below 1440px a pair is stacked at
    full width, a half is too narrow there for the cover next to the controls. From 3xl it is twelve columns: a playing device takes a half, an idle one a quarter.
--}}
@php
    [$activeRows, $idleRows] = collect($rows)->partition(fn (array $row) => in_array($row['device']->state, [\App\Domain\Device\State::Playing, \App\Domain\Device\State::Paused], true)
        && \App\Domain\Device\DeviceCache::isListenerRunning($row['device']->id));
    $activeCount = $activeRows->count();
@endphp
<div class="grid gap-6 md:grid-cols-2 lg:grid-cols-6 3xl:grid-cols-12">
    @foreach($activeRows->concat($idleRows)->values() as $i => $row)
        @php
            $device = $row['device'];
            // The inner grid stretches a playing card to the height of its neighbour.
            $span = match (true) {
                $i >= $activeCount => 'lg:col-span-2 3xl:col-span-3',
                $activeCount % 2 === 1 && $i === $activeCount - 1 => 'grid grid-cols-1 md:col-span-2 lg:col-span-4 3xl:col-span-6',
                default => 'grid grid-cols-1 md:col-span-2 lg:col-span-6 min-[1440px]:col-span-3 3xl:col-span-6',
            };
        @endphp
        <div wire:key="card-{{ $device->id }}" class="min-w-0 {{ $device->hidden ? 'opacity-40' : '' }} {{ $span }}">
            <livewire:device-card :device="$device" :key="'dc-'.$device->id" />
        </div>
    @endforeach
</div>

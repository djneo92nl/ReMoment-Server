{{-- Grid: a playing device spans two columns through its wrapper (the grid item is this div). --}}
<div class="grid gap-6 md:grid-cols-2 lg:grid-cols-3">
    @foreach($rows as $row)
        @php
            $device = $row['device'];
            $active = in_array($device->state, [\App\Domain\Device\State::Playing, \App\Domain\Device\State::Paused], true)
                && \App\Domain\Device\DeviceCache::isListenerRunning($device->id);
        @endphp
        <div wire:key="card-{{ $device->id }}" class="{{ $device->hidden ? 'opacity-40' : '' }} {{ $active ? 'md:col-span-2' : '' }}">
            <livewire:device-card :device="$device" :key="'dc-'.$device->id" />
        </div>
    @endforeach
</div>

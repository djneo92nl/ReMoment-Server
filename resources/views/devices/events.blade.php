<x-app-layout>
    <x-slot name="header">
        <x-page-header title="Device timeline" subtitle="State, listener, address and error events of every device" :back="route('devices.index')" />
    </x-slot>
    <div class="max-w-5xl mx-auto"><livewire:device-events-feed /></div>
</x-app-layout>

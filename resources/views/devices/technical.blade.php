<x-app-layout>
    <x-slot name="header">
        <x-page-header :title="$device->device_name" subtitle="Technical" :back="route('devices.show', $device)" />
    </x-slot>

    <div class="max-w-6xl mx-auto">
        <livewire:device-technical :device="$device" :key="'tech-'.$device->id" />
    </div>
</x-app-layout>

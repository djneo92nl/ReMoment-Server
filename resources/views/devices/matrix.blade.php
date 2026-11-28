<x-app-layout>
    <x-slot name="header">
        <x-page-header title="Capability matrix" subtitle="What each device can do" :back="route('devices.index')" />
    </x-slot>
    <div class="max-w-6xl mx-auto"><livewire:device-matrix /></div>
</x-app-layout>

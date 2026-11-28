<x-app-layout>
    <x-slot name="header">
        <x-page-header title="Devices">
            <x-slot name="actions">
                <x-secondary-button href="{{ route('settings.devices') }}">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <span class="hidden sm:inline">Discover</span>
                </x-secondary-button>
                <x-primary-button href="{{ route('devices.create') }}">
                    <i class="fa-solid fa-plus"></i>
                    <span class="hidden sm:inline">Add Device</span>
                </x-primary-button>
            </x-slot>
        </x-page-header>
    </x-slot>

    <livewire:device-fleet />
</x-app-layout>

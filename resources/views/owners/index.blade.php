<x-app-layout>
    <x-slot name="header">
        <x-page-header title="Who is listening" subtitle="Pick the profile whose library, playlists and history this browser uses" />
    </x-slot>

    <div class="max-w-2xl space-y-6">
        @if($errors->any())
            <x-alert type="error">{{ $errors->first() }}</x-alert>
        @endif

        <x-alert type="info">
            A profile is not an account: it only says whose library and playlists these are, and the optional PIN keeps a child from acting as a parent. It never gives access to settings. Without one you are a guest: you can browse and play everything local.
        </x-alert>

        <x-card flush data-test="owner-chooser">
            @forelse($owners as $owner)
                <form method="POST" action="{{ route('owners.select') }}" class="flex flex-wrap items-center gap-3 px-8 py-4 border-b border-gray-50 dark:border-stone-800/50 last:border-0">
                    @csrf
                    <input type="hidden" name="owner" value="{{ $owner->slug }}">
                    <div class="flex-1 min-w-0">
                        <div class="text-sm font-medium text-gray-900 dark:text-gray-100 truncate">
                            {{ $owner->name }}
                            @if($current && $current->is($owner))<x-badge>In use</x-badge>@endif
                        </div>
                        @if($owner->hasPin())<div class="text-xs text-gray-500">Asks for a PIN</div>@endif
                    </div>
                    @if($owner->hasPin() && !($current && $current->is($owner)))
                        <x-text-input type="password" name="pin" inputmode="numeric" maxlength="8" size="sm" placeholder="PIN" aria-label="PIN of {{ $owner->name }}" class="w-24" />
                    @endif
                    <x-secondary-button size="sm" type="submit" :disabled="$current && $current->is($owner)">Use this profile</x-secondary-button>
                </form>
            @empty
                <x-empty-state bare icon="user" title="No profiles yet." text="The admin adds them under Settings > Profiles. Until then everyone is a guest." />
            @endforelse
        </x-card>

        @if($current)
            <form method="POST" action="{{ route('owners.clear') }}">
                @csrf
                @method('DELETE')
                <x-secondary-button type="submit" size="md">Continue as a guest</x-secondary-button>
            </form>
        @endif
    </div>
</x-app-layout>

<x-app-layout>
    <x-slot name="header">
        <x-page-header title="Profiles" subtitle="Who has a library on this server" :back="route('settings.index')" />
    </x-slot>

    <div class="max-w-3xl space-y-6">
        @if(session('success'))
            <x-alert type="success">{{ session('success') }}</x-alert>
        @endif
        @if($errors->any())
            <x-alert type="error">{{ $errors->first() }}</x-alert>
        @endif

        <x-alert type="info">
            A profile says whose library, playlists and history these are. It is not an account: nobody registers, there is no password and a profile never gives access to settings (that stays the one shared admin login). The PIN is optional and only keeps a child from acting as a parent. Choosing a profile happens in the browser and in the apps; someone who picks none is a guest and still sees everything local.
        </x-alert>

        <x-card flush data-test="owners-list">
            @foreach($owners as $owner)
                <div class="px-8 py-4 border-b border-gray-50 dark:border-stone-800/50 last:border-0">
                    <form method="POST" action="{{ route('settings.owners.update', $owner) }}" class="flex flex-wrap items-center gap-3">
                        @csrf
                        @method('PUT')
                        <x-text-input name="name" value="{{ $owner->name }}" size="sm" maxlength="60" aria-label="Name" class="w-44" :disabled="$owner->is_house" />
                        @if($owner->is_house)
                            <input type="hidden" name="name" value="{{ $owner->name }}">
                            <span class="text-xs text-gray-500 flex-1">Owns what nobody else does. Cannot be deleted.</span>
                        @else
                            <x-text-input name="pin" type="password" inputmode="numeric" maxlength="8" size="sm" placeholder="{{ $owner->hasPin() ? 'New PIN' : 'PIN (optional)' }}" aria-label="PIN" class="w-32" />
                            @if($owner->hasPin())
                                <label class="flex items-center gap-1.5 text-xs text-gray-500"><input type="checkbox" name="clear_pin" value="1" class="rounded"> remove PIN</label>
                            @endif
                            <span class="flex-1"></span>
                        @endif
                        @unless($owner->is_house)
                            <x-secondary-button size="sm" type="submit">Save</x-secondary-button>
                        @endunless
                    </form>
                    @unless($owner->is_house)
                        <form method="POST" action="{{ route('settings.owners.destroy', $owner) }}" class="mt-1 text-right">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="text-xs font-medium text-red-600 hover:text-red-700">Delete</button>
                        </form>
                    @endunless
                </div>
            @endforeach
            @if($owners->isEmpty())
                <x-empty-state bare icon="user" title="No profiles yet." text="Add the first one below." />
            @endif
        </x-card>

        <x-card class="p-5 sm:p-6">
            <h2 class="text-sm font-medium uppercase tracking-wider text-gray-400 dark:text-gray-600">Add a profile</h2>
            <form method="POST" action="{{ route('settings.owners.store') }}" class="mt-4 flex flex-wrap items-end gap-3">
                @csrf
                <div>
                    <x-input-label for="owner-name" value="Name" />
                    <x-text-input id="owner-name" name="name" value="{{ old('name') }}" maxlength="60" class="w-52" required />
                </div>
                <div>
                    <x-input-label for="owner-pin" value="PIN (optional, 4 to 8 digits)" />
                    <x-text-input id="owner-pin" name="pin" type="password" inputmode="numeric" maxlength="8" class="w-40" />
                </div>
                <x-primary-button size="md" type="submit">Add</x-primary-button>
            </form>
        </x-card>
    </div>
</x-app-layout>

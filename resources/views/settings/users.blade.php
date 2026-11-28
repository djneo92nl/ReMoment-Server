<x-app-layout>
    <x-slot name="header">
        <x-page-header title="Admin & Apps" subtitle="The shared admin login and the apps signed in with it" :back="route('settings.index')" />
    </x-slot>

    <div class="max-w-4xl">
        <x-card flush>
            <div class="flex items-center gap-4 px-8 py-5">
                <div class="w-9 h-9 rounded-xl bg-gradient-to-br from-gray-200 to-gray-300 dark:from-stone-700 dark:to-stone-600 flex items-center justify-center flex-shrink-0">
                    <i class="fa-solid fa-key text-sm text-gray-600 dark:text-gray-400"></i>
                </div>
                <div class="flex-1 min-w-0">
                    <div class="text-sm font-medium text-gray-900 dark:text-gray-100">Admin login</div>
                    <div class="text-xs text-gray-500">The one shared login for settings. Everything else is open to anyone on the network.</div>
                </div>
                <x-secondary-button size="md" href="{{ route('profile.edit') }}">Change password</x-secondary-button>
            </div>
        </x-card>

        @if($peerRequests->isNotEmpty())
            <x-card flush class="mt-6" data-test="peer-requests">
                <div class="px-8 py-5 border-b border-gray-100 dark:border-stone-800">
                    <h2 class="text-sm font-medium text-gray-900 dark:text-gray-100">Servers asking for access</h2>
                    <p class="mt-1 text-sm text-gray-500">Another ReMoment server wants to import this library. Approving signs it in like an app (it can then read and change settings, like any signed-in app) and you can sign it out below. Only approve a server you recognise.</p>
                </div>
                @foreach($peerRequests as $peer)
                    <div class="flex items-center gap-4 px-8 py-4 border-b border-gray-50 dark:border-stone-800/50 last:border-0">
                        <div class="flex-1 min-w-0">
                            <div class="text-sm font-medium text-gray-900 dark:text-gray-100 truncate">{{ $peer->name }}</div>
                            <div class="text-xs text-gray-500">Asked {{ $peer->created_at->diffForHumans() }}{{ $peer->requested_ip ? ' from '.$peer->requested_ip : '' }}</div>
                        </div>
                        <form method="POST" action="{{ route('settings.peer-requests.decide', $peer->id) }}" class="flex items-center gap-3">
                            @csrf
                            <button type="submit" name="decision" value="deny" class="text-sm font-medium text-red-600 hover:text-red-700">Deny</button>
                            <x-primary-button size="sm" type="submit" name="decision" value="approve">Approve</x-primary-button>
                        </form>
                    </div>
                @endforeach
            </x-card>
        @endif

        <x-card flush class="mt-6">
            <div class="px-8 py-5 border-b border-gray-100 dark:border-stone-800">
                <h2 class="text-sm font-medium text-gray-900 dark:text-gray-100">Signed-in apps</h2>
                <p class="mt-1 text-sm text-gray-500">Apps that signed in with the admin password. Changing the password signs them all out.</p>
            </div>

            @forelse($appTokens as $appToken)
                <div class="flex items-center gap-4 px-8 py-4 border-b border-gray-50 dark:border-stone-800/50 last:border-0">
                    <div class="flex-1 min-w-0">
                        <div class="text-sm font-medium text-gray-900 dark:text-gray-100 truncate">{{ $appToken->name ?: 'Unnamed app' }}</div>
                        <div class="text-xs text-gray-500">
                            Signed in {{ $appToken->created_at->diffForHumans() }}
                            · {{ $appToken->last_used_at ? 'last used '.$appToken->last_used_at->diffForHumans().($appToken->last_used_ip ? ' from '.$appToken->last_used_ip : '') : 'not used yet' }}
                        </div>
                    </div>
                    <form method="POST" action="{{ route('settings.app-tokens.destroy', $appToken) }}">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="text-sm font-medium text-red-600 hover:text-red-700">Sign out</button>
                    </form>
                </div>
            @empty
                <div class="px-8 py-6 text-sm text-gray-500">No apps are signed in.</div>
            @endforelse
        </x-card>
    </div>
</x-app-layout>

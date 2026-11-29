<x-app-layout>
    <x-slot name="header">
        <x-page-header title="Other servers" subtitle="ReMoment servers this one can import from" :back="route('settings.index')" />
    </x-slot>

    <div class="max-w-4xl space-y-6">
        @if(session('success'))
            <x-alert type="success">{{ session('success') }}</x-alert>
        @endif
        @if($errors->any())
            <x-alert type="error">{{ $errors->first() }}</x-alert>
        @endif

        <x-alert type="info">
            Add another ReMoment server by its address. Its admin approves the request under Settings &gt; Admin &amp; Apps (no password travels). Then you can copy its library, with the analysis and metadata it already computed. Approving signs this server in there like an app: sign it out again there when you are done.
        </x-alert>

        <x-card class="p-5 sm:p-6">
            <form method="POST" action="{{ route('settings.peers.store') }}" class="flex flex-wrap items-end gap-3">
                @csrf
                <div class="flex-1 min-w-[16rem]">
                    <x-input-label for="peer-url" value="Address" />
                    <x-text-input id="peer-url" name="url" value="{{ old('url') }}" placeholder="http://192.168.1.20:8080" class="w-full" required />
                </div>
                <x-primary-button size="md" type="submit">Ask for access</x-primary-button>
            </form>
        </x-card>

        <x-card flush data-test="peers-list">
            @if($peers->isEmpty())
                <div class="px-8 py-6 text-sm text-gray-500">No other servers yet. Add one above.</div>
            @endif
            @foreach($peers as $peer)
                <div class="px-8 py-5 border-b border-gray-50 dark:border-stone-800/50 last:border-0">
                    <div class="flex flex-wrap items-center gap-3">
                        <div class="flex-1 min-w-0">
                            <div class="text-sm font-medium text-gray-900 dark:text-gray-100 truncate">{{ $peer->name }}</div>
                            <div class="text-xs text-gray-500 font-mono truncate">{{ $peer->url }}</div>
                        </div>
                        <x-badge>{{ ['active' => 'Connected', 'pending' => 'Waiting for approval', 'denied' => 'Denied', 'expired' => 'Expired'][$peer->status] ?? $peer->status }}</x-badge>
                        @if($peer->status === 'pending')
                            <form method="POST" action="{{ route('settings.peers.refresh', $peer) }}">@csrf<x-secondary-button size="sm" type="submit">Check</x-secondary-button></form>
                        @endif
                        <form method="POST" action="{{ route('settings.peers.destroy', $peer) }}">@csrf @method('DELETE')<button type="submit" class="text-sm font-medium text-red-600 hover:text-red-700">Forget</button></form>
                    </div>
                    @if($peer->status === 'active')
                        <div class="mt-3"><livewire:peer-import-panel :peer-id="$peer->id" :key="'peer-'.$peer->id" /></div>
                    @endif
                </div>
            @endforeach
        </x-card>
    </div>
</x-app-layout>

<x-app-layout>
    <x-slot name="header">
        <x-page-header title="ReMoment Cloud" subtitle="Reach this server, and your others, from anywhere" :back="route('settings.index')" />
    </x-slot>

    <div class="max-w-4xl space-y-6">
        @if(session('success'))
            <x-alert type="success">{{ session('success') }}</x-alert>
        @endif
        @if($errors->any())
            <x-alert type="error">{{ $errors->first() }}</x-alert>
        @endif

        <x-alert type="info">
            Connect this server to your ReMoment Cloud account. The connection is made from here to the cloud, so no port is opened. The cloud can only browse the library, stream and show artwork: read-only, local files only (the one exception is marking an album, artist or track as a favourite). Make a pairing code in the cloud first.
        </x-alert>

        <x-card class="p-5 sm:p-6" data-test="cloud-status">
            @if($status === null)
                <div class="text-sm font-medium text-gray-900 dark:text-gray-100">The cloud agent is not running</div>
                <p class="mt-2 text-sm text-gray-500">It runs next to this server and keeps the connection. With Docker Compose:</p>
                <pre class="mt-2 text-xs font-mono bg-gray-50 dark:bg-stone-900 rounded p-3 overflow-x-auto">docker compose --profile cloud up -d cloud-agent</pre>
                <p class="mt-2 text-sm text-gray-500">Then reload this page.</p>
            @elseif($status['paired'])
                <div class="flex flex-wrap items-center gap-3">
                    <div class="flex-1 min-w-0">
                        <div class="text-sm font-medium text-gray-900 dark:text-gray-100">Connected to your account</div>
                        <div class="text-xs text-gray-500 font-mono truncate">{{ $status['cloud'] }}</div>
                    </div>
                    <x-badge>{{ $status['connected'] ? 'Online' : 'Connecting…' }}</x-badge>
                    <form method="POST" action="{{ route('settings.cloud.unpair') }}">@csrf<button type="submit" class="text-sm font-medium text-red-600 hover:text-red-700">Disconnect</button></form>
                </div>
                @if($status['last_error'])
                    <p class="mt-2 text-sm text-red-600">{{ $status['last_error'] }}</p>
                @endif
            @else
                <div class="text-sm font-medium text-gray-900 dark:text-gray-100">Not connected</div>
                @if($status['last_error'])
                    <p class="mt-2 text-sm text-red-600">{{ $status['last_error'] }}</p>
                @endif
            @endif
        </x-card>

        @if($status !== null && ! $status['paired'])
            <x-card class="p-5 sm:p-6">
                <form method="POST" action="{{ route('settings.cloud.pair') }}" class="flex flex-wrap items-end gap-3">
                    @csrf
                    <div class="flex-1 min-w-[16rem]">
                        <x-input-label for="cloud-url" value="Cloud address" />
                        <x-text-input id="cloud-url" name="cloud" value="{{ $cloudUrl }}" placeholder="https://cloud.example.com" class="w-full" required />
                    </div>
                    <div class="w-44">
                        <x-input-label for="cloud-code" value="Pairing code" />
                        <x-text-input id="cloud-code" name="code" value="{{ old('code') }}" placeholder="K7QF-29XM" class="w-full font-mono" autocomplete="off" required />
                    </div>
                    <x-primary-button size="md" type="submit">Connect</x-primary-button>
                </form>
            </x-card>
        @endif

        @if($status['connected'] ?? false)
            <x-card flush data-test="cloud-others">
                <div class="px-8 pt-5 text-sm font-medium text-gray-900 dark:text-gray-100">Your other servers</div>
                @if(empty($others))
                    <div class="px-8 py-5 text-sm text-gray-500">None of your other servers is online right now.</div>
                @endif
                @foreach($others as $other)
                    <div class="px-8 py-4 border-b border-gray-50 dark:border-stone-800/50 last:border-0 flex items-center gap-3">
                        <div class="flex-1 min-w-0 text-sm text-gray-900 dark:text-gray-100 truncate">{{ $other['name'] ?? 'Server' }}</div>
                        <a href="{{ route('settings.cloud.browse', $other['id']) }}" class="text-sm font-medium text-blue-600 hover:text-blue-700">Browse</a>
                    </div>
                @endforeach
            </x-card>
        @endif
    </div>
</x-app-layout>

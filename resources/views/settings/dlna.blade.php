<x-app-layout>
    <x-slot name="header">
        <x-page-header title="DLNA Library" subtitle="Media servers on your local network" :back="route('settings.index')">
            <x-slot name="actions">
                <form method="POST" action="{{ route('settings.dlna.discover') }}">
                    @csrf
                    <x-primary-button>
                        <i class="fa-solid fa-magnifying-glass"></i>
                        <span class="hidden sm:inline">Discover servers</span>
                    </x-primary-button>
                </form>
            </x-slot>
        </x-page-header>
    </x-slot>

    <div class="max-w-4xl space-y-6">

        @if(session('success'))
            <x-alert type="success">{{ session('success') }}</x-alert>
        @endif
        @if(session('error'))
            <x-alert type="error">{{ session('error') }}</x-alert>
        @endif

        <x-alert type="info">
            Click <strong>Discover servers</strong> to find DLNA/UPnP media servers on your network, then
            <strong>Scan</strong> each server to index its music into the library. Alternatively run
            <code class="font-mono">php artisan library:scan</code> from the command line. <strong>Import to local library</strong>
            copies the files themselves (the DLNA source stays linked); the command line has
            <code class="font-mono">php artisan library:import-dlna</code>.
        </x-alert>

        @if(\App\Domain\Profile\Profile::allows('library'))
            <x-card class="p-5 sm:p-6" data-test="dlna-server-card">
                <h2 class="text-sm font-medium uppercase tracking-wider text-gray-400 dark:text-gray-600">ReMoment as a DLNA server</h2>
                <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">
                    Lets any DLNA client (a TV, a hi-fi streamer, VLC, BubbleUPnP) browse and play the files in the local library without the app.
                    Only your own files are shown, never Spotify, and only devices on your private network are answered.
                </p>

                <form method="POST" action="{{ route('settings.dlna.server') }}" class="mt-4 space-y-4">
                    @csrf
                    <label class="flex items-start gap-3 cursor-pointer">
                        <input type="checkbox" name="enabled" value="1" @checked(\App\Domain\DlnaServer\DlnaServerSettings::enabled()) class="mt-1 rounded text-gray-900 dark:text-stone-500 focus:ring-gray-400" data-test="dlna-server-enabled">
                        <span>
                            <span class="block text-sm font-medium text-gray-900 dark:text-gray-100">Share the library over DLNA</span>
                            <span class="block text-xs text-gray-500">Anything on your network can then see and play the local library. Off by default.</span>
                        </span>
                    </label>
                    <div>
                        <x-input-label for="dlna-server-name" value="Name clients show" />
                        <x-text-input id="dlna-server-name" name="name" value="{{ \App\Domain\DlnaServer\DlnaServerSettings::friendlyName() }}" class="w-full sm:max-w-sm" maxlength="60" />
                    </div>
                    <p class="text-xs text-gray-500">Device description: <code class="font-mono">{{ \App\Domain\Storage\StreamUrl::base() }}/upnp/description.xml</code> (type it in a client that does not find the server by itself).</p>
                    <x-primary-button size="md" type="submit">Save</x-primary-button>
                </form>
            </x-card>
        @endif

        <x-card flush>

            @if($servers->isEmpty())
                <x-empty-state bare icon="server" title="No DLNA servers found yet." text="Use \"Discover servers\" to scan your network." />
            @else
                <div class="grid grid-cols-12 gap-4 px-8 py-4 border-b border-gray-100 dark:border-stone-800">
                    <div class="col-span-4 text-xs font-medium uppercase tracking-wider text-gray-400 dark:text-gray-600">Server</div>
                    <div class="col-span-3 text-xs font-medium uppercase tracking-wider text-gray-400 dark:text-gray-600">Address</div>
                    <div class="col-span-3 text-xs font-medium uppercase tracking-wider text-gray-400 dark:text-gray-600">Last scanned</div>
                    <div class="col-span-2"></div>
                </div>

                @foreach($servers as $server)
                    @php
                        $removing = \App\Domain\Library\DlnaServerRemover::isRemoving($server);
                        $tracks = $removing ? null : \App\Domain\Library\DlnaServerRemover::counts($server);
                    @endphp
                    <div class="grid grid-cols-12 gap-4 items-center px-8 py-5 border-b border-gray-50 dark:border-stone-800/50 last:border-0 hover:bg-gray-50/50 dark:hover:bg-stone-800/20 transition-colors">

                        <div class="col-span-4">
                            <p class="text-sm font-medium text-gray-900 dark:text-gray-100">{{ $server->friendly_name }}</p>
                        </div>

                        <div class="col-span-3">
                            <p class="text-sm text-gray-500 font-mono">{{ $server->ip }}:{{ $server->port }}</p>
                        </div>

                        <div class="col-span-3">
                            @if($server->last_scanned_at)
                                <span class="text-sm text-gray-500">{{ $server->last_scanned_at->diffForHumans() }}</span>
                            @else
                                <span class="text-sm text-gray-300 dark:text-stone-600">Never</span>
                            @endif
                        </div>

                        <div class="col-span-2 flex flex-wrap justify-end gap-2">
                            @if($removing)
                                <span class="text-sm text-gray-500">Deleting…</span>
                            @else
                            <form method="POST" action="{{ route('settings.dlna.scan', $server) }}">
                                @csrf
                                <x-secondary-button size="sm" type="submit">
                                    <i class="fa-solid fa-arrows-rotate"></i>
                                    Scan
                                </x-secondary-button>
                            </form>
                            <form method="POST" action="{{ route('settings.dlna.destroy', $server) }}"
                                  onsubmit="return confirm({{ Js::from("Delete {$server->friendly_name}? ".number_format($tracks['removed']).' tracks leave the library, with their favourites and places in playlists. '.number_format($tracks['kept']).' tracks that another library also has stay. Play history and the files on the server are kept. This cannot be undone.') }})">
                                @csrf
                                @method('DELETE')
                                <x-danger-button size="sm">
                                    <i class="fa-solid fa-trash"></i>
                                    Delete
                                </x-danger-button>
                            </form>
                            @endif
                        </div>

                        @if(!$removing && \App\Domain\Profile\Profile::allows('file_storage'))
                            <div class="col-span-12">
                                <livewire:dlna-import :server-id="$server->id" :key="'import-'.$server->id" />
                            </div>
                        @endif
                    </div>
                @endforeach
            @endif
        </x-card>
    </div>
</x-app-layout>

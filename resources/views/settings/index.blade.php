<x-app-layout>
    <x-slot name="header">
        <x-page-header title="Settings" subtitle="Manage your application configuration" />
    </x-slot>

    {{-- One column, two from xl, three from 3xl. The blocks hold about as many rows each, so the columns end level. --}}
    <div class="grid max-w-2xl items-start gap-x-6 gap-y-8 xl:max-w-none xl:grid-cols-2 3xl:grid-cols-3" data-test="settings-groups">

        <div class="space-y-8">
            <x-settings-group title="Devices">
                @if($deviceCount === 0 && \App\Models\Setting::get('setup_wizard_dismissed') === null)
                    <x-settings-row href="{{ route('setup.index') }}" icon="fa-solid fa-wand-magic-sparkles"
                                     label="Setup Wizard">
                        Get started
                    </x-settings-row>
                @endif
                <x-settings-row href="{{ route('settings.devices') }}" icon="fa-solid fa-tv"
                                 label="Devices">
                    {{ $deviceCount }} {{ $deviceCount === 1 ? 'device' : 'devices' }} &middot; add, edit, remove, discover
                </x-settings-row>
                <x-settings-row href="{{ route('settings.clients') }}" icon="fa-solid fa-microchip"
                                 label="Client Devices">
                    @if($pendingClientCount > 0)
                        <span class="text-amber-500 font-medium">{{ $pendingClientCount }} pending</span>
                    @else
                        {{ $clientCount }} {{ $clientCount === 1 ? 'client' : 'clients' }}
                    @endif
                </x-settings-row>
                <x-settings-row href="{{ route('settings.tags') }}" icon="fa-solid fa-tags"
                                 label="Tags">
                    NFC tags and QR codes that play something
                </x-settings-row>
                <x-settings-row href="{{ route('settings.announcements') }}" icon="fa-solid fa-bullhorn"
                                 label="Announcements">
                    Clips to play on speakers
                </x-settings-row>
            </x-settings-group>

            @if(\App\Domain\Profile\Profile::allows('file_storage'))
            <x-settings-group title="Music library">
                <x-settings-row href="{{ route('settings.storage') }}" icon="fa-solid fa-hard-drive"
                                 label="Files & Import">
                    Browse, import, {{ $storageLocationCount }} {{ $storageLocationCount === 1 ? 'location' : 'locations' }}
                    &middot; leads: {{ ['files' => 'Local files', 'dlna' => 'DLNA', 'spotify' => 'Spotify', 'all' => 'everything'][\App\Domain\Library\LeadingSource::leading()] }}
                </x-settings-row>
                @if(\App\Domain\Profile\Profile::allows('analysis'))
                <x-settings-row href="{{ route('settings.analysis') }}" icon="fa-solid fa-wave-square"
                                 label="Audio analysis">
                    Stages, progress and problems &middot; {{ config('analysis.enabled') ? 'on' : 'off' }}
                </x-settings-row>
                <x-settings-row href="{{ route('settings.library-health') }}" icon="fa-solid fa-stethoscope"
                                 label="Library Health">
                    @if($libraryIssueCount > 0)
                        <span class="inline-flex items-center gap-1.5">
                            <span class="w-1.5 h-1.5 rounded-full bg-amber-500"></span>{{ number_format($libraryIssueCount) }} to review
                        </span>
                    @else
                        <span class="inline-flex items-center gap-1.5">
                            <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>Nothing to review
                        </span>
                    @endif
                </x-settings-row>
                @endif
            </x-settings-group>
            @endif

        </div>

        <x-settings-group title="Other sources & services">
            @if(\App\Domain\Profile\Profile::allows('dlna'))
            <x-settings-row href="{{ route('settings.dlna') }}" icon="fa-solid fa-server"
                             label="DLNA">
                {{ $dlnaServerCount }} {{ $dlnaServerCount === 1 ? 'server' : 'servers' }}
            </x-settings-row>
            @endif
            @if(\App\Domain\Profile\Profile::allows('library'))
            <x-settings-row href="{{ route('settings.cloud') }}" icon="fa-solid fa-cloud"
                             label="ReMoment Cloud">
                {{ $cloudSummary }}
            </x-settings-row>
            @endif
            @if(\App\Domain\Profile\Profile::allows('file_storage'))
            <x-settings-row href="{{ route('settings.peers') }}" icon="fa-solid fa-network-wired"
                             label="Other ReMoment servers">
                {{ \App\Models\Peer::count() }} {{ \Illuminate\Support\Str::plural('server', \App\Models\Peer::count()) }} to import from
            </x-settings-row>
            @endif
            <x-settings-row href="{{ route('settings.services') }}" icon="fa-solid fa-key"
                             label="Services & keys">
                @php($missingServices = collect(\App\Domain\Credentials\ServiceCredentials::all())->keys()->reject(fn ($id) => \App\Domain\Credentials\ServiceCredentials::configured($id))->count())
                @if($missingServices > 0)
                    {{ $missingServices }} not set &middot; Spotify, Last.fm, ListenBrainz, Discogs, AcoustID, TheAudioDB, AI
                @else
                    <span class="inline-flex items-center gap-1.5">
                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>All keys set
                    </span>
                @endif
            </x-settings-row>
            <x-settings-row href="{{ route('settings.spotify') }}" icon="fa-brands fa-spotify"
                             label="Spotify">
                @if($spotifyConnected)
                    <span class="inline-flex items-center gap-1.5">
                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>Connected
                    </span>
                @else
                    Not Connected
                @endif
            </x-settings-row>
            <x-settings-row href="{{ route('settings.beolink') }}" icon="fa-solid fa-circle-nodes"
                             label="BeoLink stream">
                @if(\App\Domain\Beolink\BeolinkStream::enabled())
                    <span class="inline-flex items-center gap-1.5">
                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>Enabled
                    </span>
                @else
                    Off
                @endif
            </x-settings-row>
            <x-settings-row href="{{ route('settings.lastfm') }}" icon="fa-brands fa-lastfm"
                             label="Last.fm">
                @if($lastfmConnected)
                    <span class="inline-flex items-center gap-1.5">
                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>Connected
                    </span>
                @else
                    Not Connected
                @endif
            </x-settings-row>
        </x-settings-group>

        <div class="grid items-start gap-x-6 gap-y-8 xl:col-span-2 xl:grid-cols-2 3xl:col-span-1 3xl:grid-cols-1">
            <x-settings-group title="System">
                <x-settings-row href="{{ route('settings.health') }}" icon="fa-solid fa-heart-pulse"
                                 label="Health">
                    @if($healthProblems === [])
                        <span class="inline-flex items-center gap-1.5">
                            <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>Scheduler and queue running
                        </span>
                    @else
                        <span class="inline-flex items-center gap-1.5 text-red-500">
                            <span class="w-1.5 h-1.5 rounded-full bg-red-500"></span>{{ implode(' and ', $healthProblems) }} not running
                        </span>
                    @endif
                </x-settings-row>
                <x-settings-row href="{{ route('settings.manager') }}" icon="fa-solid fa-server"
                                 label="Manager">
                    Containers, restart, logs and host health
                </x-settings-row>
                <x-settings-row href="{{ route('settings.profile') }}" icon="fa-solid fa-layer-group"
                                 label="Profile">
                    {{ \App\Domain\Profile\Profile::label() }} &middot; what this server runs
                </x-settings-row>
                <x-settings-row href="{{ route('settings.mqtt') }}" icon="fa-solid fa-tower-broadcast"
                                 label="MQTT">
                    {{ config('mqtt.host') }}
                </x-settings-row>
                <x-settings-row href="{{ route('settings.developer') }}" icon="fa-solid fa-flask"
                                 label="Developer">
                    Quality test, simulate playback, MQTT, stream URLs
                </x-settings-row>
            </x-settings-group>

            <x-settings-group title="Access">
                @if(\App\Domain\Profile\Profile::allows('library'))
                    <x-settings-row href="{{ route('settings.owners') }}" icon="fa-solid fa-user-group" label="Profiles">
                        {{ \App\Models\LibraryOwner::where('is_house', false)->count() }} {{ \Illuminate\Support\Str::plural('profile', \App\Models\LibraryOwner::where('is_house', false)->count()) }} with a library
                    </x-settings-row>
                @endif
                <x-settings-row href="{{ route('settings.users') }}" icon="fa-solid fa-key"
                                 label="Admin & Apps">
                    {{ $appTokenCount }} {{ $appTokenCount === 1 ? 'app' : 'apps' }} signed in
                </x-settings-row>
            </x-settings-group>
        </div>

    </div>
</x-app-layout>

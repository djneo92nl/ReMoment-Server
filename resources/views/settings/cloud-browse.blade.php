<x-app-layout>
    <x-slot name="header">
        <x-page-header :title="$peer['name'] ?? 'Server'" subtitle="A server of your cloud account: browse it, play on a device here, or copy what you pick" :back="route('settings.cloud')" />
    </x-slot>

    <div class="max-w-4xl space-y-6">
        @if(session('success'))
            <x-alert type="success">{{ session('success') }}</x-alert>
        @endif
        @if($errors->any())
            <x-alert type="error">{{ $errors->first() }}</x-alert>
        @endif

        <x-card class="p-5 sm:p-6" data-test="cloud-mirror">
            <form method="POST" action="{{ route('settings.cloud.mirror', $peer['id']) }}" class="flex flex-wrap items-center gap-3">
                @csrf
                <input type="hidden" name="on" value="{{ $mirror ? 0 : 1 }}">
                <div class="flex-1 min-w-[16rem] text-sm text-gray-700 dark:text-gray-300">
                    Copy new music from this server automatically (every hour, newest albums first, what you already have is skipped).
                    <span class="font-medium">{{ $mirror ? 'On' : 'Off' }}</span>
                </div>
                <x-primary-button size="md" type="submit">{{ $mirror ? 'Turn off' : 'Turn on' }}</x-primary-button>
            </form>
        </x-card>

        <x-card class="p-5 sm:p-6">
            <form method="GET" action="{{ route('settings.cloud.browse', $peer['id']) }}" class="flex flex-wrap items-end gap-3">
                <div class="flex-1 min-w-[16rem]">
                    <x-input-label for="cloud-q" value="Search its library (artist, album or track)" />
                    <x-text-input id="cloud-q" name="q" value="{{ $q }}" class="w-full" />
                </div>
                <x-primary-button size="md" type="submit">Search</x-primary-button>
            </form>
        </x-card>

        @if($album)
            <x-card flush data-test="cloud-album">
                <div class="px-8 pt-5">
                    <a href="{{ route('settings.cloud.browse', ['peer' => $peer['id'], 'q' => $q ?: null]) }}" class="text-sm text-gray-500 hover:text-gray-700">&larr; Back</a>
                    <div class="mt-2 text-base font-medium text-gray-900 dark:text-gray-100">{{ $album['name'] }}</div>
                    <div class="text-sm text-gray-500">{{ $album['artist']['name'] ?? '' }}{{ ! empty($album['year']) ? ' · '.$album['year'] : '' }}</div>
                </div>

                <form id="import-form" method="POST" action="{{ route('settings.cloud.import', $peer['id']) }}">
                    @csrf
                    @foreach($album['tracks'] ?? [] as $i => $t)
                        <input type="hidden" name="tracks[{{ $i }}][id]" value="{{ $t['id'] }}">
                        <input type="hidden" name="tracks[{{ $i }}][title]" value="{{ $t['name'] }}">
                        <input type="hidden" name="tracks[{{ $i }}][artist]" value="{{ $album['artist']['name'] ?? '' }}">
                        <input type="hidden" name="tracks[{{ $i }}][album]" value="{{ $album['name'] }}">
                    @endforeach
                </form>

                <div class="mt-3">
                    @foreach($album['tracks'] ?? [] as $t)
                        <div class="px-8 py-3 border-t border-gray-50 dark:border-stone-800/50 flex flex-wrap items-center gap-3" data-test="cloud-track">
                            <input type="checkbox" form="import-form" name="pick[{{ $t['id'] }}]" value="1" class="rounded" aria-label="Copy {{ $t['name'] }}">
                            <div class="flex-1 min-w-0 text-sm text-gray-900 dark:text-gray-100 truncate">{{ $t['name'] }}</div>
                            @if(! empty($t['duration']))
                                <div class="text-xs text-gray-500 tabular-nums">{{ intdiv((int) $t['duration'], 60) }}:{{ str_pad((string) ((int) $t['duration'] % 60), 2, '0', STR_PAD_LEFT) }}</div>
                            @endif
                            @if(count($devices) > 0)
                                <form method="POST" action="{{ route('settings.cloud.play', $peer['id']) }}" class="flex items-center gap-2">
                                    @csrf
                                    <input type="hidden" name="track" value="{{ $t['id'] }}">
                                    <input type="hidden" name="title" value="{{ $t['name'] }}">
                                    <select name="device" class="rounded-md border-gray-300 dark:bg-stone-900 dark:border-stone-700 text-sm py-1" aria-label="Play {{ $t['name'] }} on">
                                        @foreach($devices as $d)
                                            <option value="{{ $d['id'] }}">{{ $d['name'] }}</option>
                                        @endforeach
                                    </select>
                                    <button type="submit" class="text-sm font-medium text-blue-600 hover:text-blue-700">Play</button>
                                </form>
                            @endif
                        </div>
                    @endforeach
                </div>
                <div class="px-8 py-4 border-t border-gray-50 dark:border-stone-800/50">
                    <x-primary-button size="md" type="submit" form="import-form">Copy the ticked tracks to this server</x-primary-button>
                </div>
            </x-card>
        @else
            <x-card flush data-test="cloud-albums">
                @if(empty($albums) && empty($tracks))
                    <div class="px-8 py-6 text-sm text-gray-500">{{ $q !== '' ? 'Nothing found.' : 'This server has no albums to show.' }}</div>
                @endif
                @foreach($albums as $a)
                    <a href="{{ route('settings.cloud.browse', ['peer' => $peer['id'], 'album' => $a['id'], 'q' => $q ?: null]) }}" class="block px-8 py-4 border-b border-gray-50 dark:border-stone-800/50 last:border-0 hover:bg-gray-50 dark:hover:bg-stone-900">
                        <div class="text-sm font-medium text-gray-900 dark:text-gray-100 truncate">{{ $a['name'] }}</div>
                        <div class="text-xs text-gray-500 truncate">{{ $a['artist_name'] ?? '' }}{{ ! empty($a['year']) ? ' · '.$a['year'] : '' }}</div>
                    </a>
                @endforeach
                @foreach($tracks as $t)
                    @if(! empty($t['album_id']))
                        <a href="{{ route('settings.cloud.browse', ['peer' => $peer['id'], 'album' => $t['album_id'], 'q' => $q ?: null]) }}" class="block px-8 py-4 border-b border-gray-50 dark:border-stone-800/50 last:border-0 hover:bg-gray-50 dark:hover:bg-stone-900">
                            <div class="text-sm text-gray-900 dark:text-gray-100 truncate">{{ $t['name'] }}</div>
                            <div class="text-xs text-gray-500 truncate">{{ $t['artist_name'] ?? '' }} · {{ $t['album_name'] ?? '' }}</div>
                        </a>
                    @endif
                @endforeach
            </x-card>
        @endif
    </div>
</x-app-layout>

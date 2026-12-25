<x-app-layout>
    <x-slot name="header">
        <x-page-header title="Insights" subtitle="Your listening stats across all devices" />
    </x-slot>

    @php
        $listeningLabel = $listeningSeconds >= 60 ? \App\Domain\Helpers\TimeHelper::humanDuration((int) $listeningSeconds) : '—';
        $skipRate       = $totalPlays > 0 ? round($skippedPlays / $totalPlays * 100) : 0;
    @endphp

    {{-- Overview numbers --}}
    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-4 mb-8">
        <x-card compact class="p-6 text-center">
            <p class="text-3xl font-medium text-gray-900 dark:text-gray-100">{{ number_format($totalPlays) }}</p>
            <p class="text-xs text-gray-400 dark:text-gray-600 mt-1 uppercase tracking-wider">Total plays</p>
        </x-card>
        <x-card compact class="p-6 text-center">
            <p class="text-3xl font-medium text-gray-900 dark:text-gray-100">{{ number_format($totalTracks) }}</p>
            <p class="text-xs text-gray-400 dark:text-gray-600 mt-1 uppercase tracking-wider">Tracks</p>
        </x-card>
        <x-card compact class="p-6 text-center">
            <p class="text-3xl font-medium text-gray-900 dark:text-gray-100">{{ number_format($totalArtists) }}</p>
            <p class="text-xs text-gray-400 dark:text-gray-600 mt-1 uppercase tracking-wider">Artists</p>
        </x-card>
        <x-card compact class="p-6 text-center">
            <p class="text-3xl font-medium text-gray-900 dark:text-gray-100">{{ $listeningLabel }}</p>
            <p class="text-xs text-gray-400 dark:text-gray-600 mt-1 uppercase tracking-wider">Listened</p>
        </x-card>
        <x-card compact class="p-6 text-center">
            <p class="text-3xl font-medium text-gray-900 dark:text-gray-100">{{ $skipRate }}%</p>
            <p class="text-xs text-gray-400 dark:text-gray-600 mt-1 uppercase tracking-wider">Skipped</p>
        </x-card>
    </div>

    @if(\App\Domain\Ai\Ai::enabled())
        <livewire:ai-listening-analysis />
    @endif

    {{-- Last 30 days trend --}}
    @php $trendMax = $last30Days->max() ?: 1; @endphp
    <x-card class="p-6 md:p-8 mb-6">
        <h2 class="text-sm font-medium uppercase tracking-wider text-gray-400 dark:text-gray-600 mb-5">Last 30 Days</h2>
        <div class="flex items-end gap-0.5 h-16">
            @foreach($last30Days as $day => $count)
                <div @class(['flex-1 rounded-t-sm transition-all', 'bg-gray-900 dark:bg-gray-300' => $count > 0, 'bg-gray-100 dark:bg-stone-800' => $count <= 0])
                     style="height: {{ $trendMax > 0 ? round($count / $trendMax * 100) : 0 }}%; min-height: {{ $count > 0 ? '2px' : '0' }};"
                     title="{{ $day }} — {{ number_format($count) }} plays"></div>
            @endforeach
        </div>
        <div class="flex mt-1.5">
            @foreach($last30Days->keys() as $i => $day)
                <div class="flex-1 text-center">
                    @if($i === 0 || $i === 14 || $i === 29)
                        <span class="text-[9px] text-gray-300 dark:text-stone-600">{{ \Carbon\Carbon::parse($day)->format('j M') }}</span>
                    @endif
                </div>
            @endforeach
        </div>
    </x-card>

    <div class="grid gap-6 lg:grid-cols-2">

        {{-- Top Artists --}}
        <x-card class="p-6 md:p-8">
            <div class="flex items-center justify-between mb-5">
                <h2 class="text-sm font-medium uppercase tracking-wider text-gray-400 dark:text-gray-600">Top Artists</h2>
                <a href="{{ route('artists.index') }}" class="text-xs text-gray-400 dark:text-gray-600 hover:text-gray-600 dark:hover:text-gray-400 transition-colors">
                    All artists &rarr;
                </a>
            </div>
            @if($topArtists->isEmpty())
                <p class="text-sm text-gray-400 dark:text-gray-600">No data yet</p>
            @else
                @php $maxPlays = $topArtists->first()->plays_count; @endphp
                <div class="space-y-3">
                    @foreach($topArtists as $i => $artist)
                        <div class="flex items-center gap-3 group">
                            <span class="w-5 text-center text-xs text-gray-300 dark:text-stone-600 flex-shrink-0">{{ $i + 1 }}</span>
                            <div class="flex-1 min-w-0">
                                <div class="flex items-center justify-between mb-1">
                                    <a href="{{ route('artists.show', $artist) }}"
                                       class="text-sm font-medium text-gray-900 dark:text-gray-100 truncate hover:underline">
                                        {{ $artist->name }}
                                    </a>
                                    <span class="text-xs text-gray-400 dark:text-gray-600 flex-shrink-0 ml-2">
                                        {{ number_format($artist->plays_count) }}
                                    </span>
                                </div>
                                <div class="h-1.5 bg-gray-100 dark:bg-stone-800 rounded-full overflow-hidden">
                                    <div class="h-full bg-gray-900 dark:bg-gray-100 rounded-full transition-all"
                                         style="width: {{ $maxPlays > 0 ? round($artist->plays_count / $maxPlays * 100) : 0 }}%"></div>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </x-card>

        {{-- Top Albums --}}
        <x-card class="p-6 md:p-8">
            <h2 class="text-sm font-medium uppercase tracking-wider text-gray-400 dark:text-gray-600 mb-5">Top Albums</h2>
            @if($topAlbums->isEmpty())
                <p class="text-sm text-gray-400 dark:text-gray-600">No data yet</p>
            @else
                @php $maxPlays = $topAlbums->first()->plays_count; @endphp
                <div class="space-y-3">
                    @foreach($topAlbums as $i => $album)
                        @php $artUrl = \App\Domain\Artwork\LibraryItemArtwork::proxy(\App\Domain\Artwork\LibraryArtwork::coverUrl($album->images), 120); $colors = $album->colors ?? []; @endphp
                        <div class="flex items-center gap-3">
                            <span class="w-5 text-center text-xs text-gray-300 dark:text-stone-600 flex-shrink-0">{{ $i + 1 }}</span>
                            <div class="w-8 h-8 rounded-xl overflow-hidden flex-shrink-0 shadow-sm"
                                 @if(count($colors) >= 2) style="background: linear-gradient(135deg, {{ $colors[0] }}, {{ $colors[1] }})" @else class="bg-gray-100 dark:bg-stone-800" @endif>
                                @if($artUrl)
                                    <img src="{{ $artUrl }}" alt="" class="w-full h-full object-cover">
                                @endif
                            </div>
                            <div class="flex-1 min-w-0">
                                <div class="flex items-center justify-between mb-1">
                                    <div class="min-w-0">
                                        <a href="{{ route('albums.show', $album) }}"
                                           class="text-sm font-medium text-gray-900 dark:text-gray-100 truncate hover:underline block">
                                            {{ $album->name }}
                                        </a>
                                        <p class="text-xs text-gray-400 dark:text-gray-600 truncate">
                                            <a href="{{ route('artists.show', $album->artist) }}" class="hover:underline">{{ $album->artist->name }}</a>
                                        </p>
                                    </div>
                                    <span class="text-xs text-gray-400 dark:text-gray-600 flex-shrink-0 ml-2">
                                        {{ number_format($album->plays_count) }}
                                    </span>
                                </div>
                                <div class="h-1.5 bg-gray-100 dark:bg-stone-800 rounded-full overflow-hidden">
                                    <div class="h-full bg-gray-900 dark:bg-gray-100 rounded-full"
                                         style="width: {{ $maxPlays > 0 ? round($album->plays_count / $maxPlays * 100) : 0 }}%"></div>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </x-card>

        {{-- Top Tracks --}}
        <x-card class="p-6 md:p-8">
            <h2 class="text-sm font-medium uppercase tracking-wider text-gray-400 dark:text-gray-600 mb-5">Top Tracks</h2>
            @if($topTracks->isEmpty())
                <p class="text-sm text-gray-400 dark:text-gray-600">No data yet</p>
            @else
                @php $maxPlays = $topTracks->first()->plays_count; @endphp
                <div class="space-y-3">
                    @foreach($topTracks as $i => $track)
                        <div class="flex items-center gap-3">
                            <span class="w-5 text-center text-xs text-gray-300 dark:text-stone-600 flex-shrink-0">{{ $i + 1 }}</span>
                            <div class="flex-1 min-w-0">
                                <div class="flex items-center justify-between mb-1">
                                    <div class="min-w-0">
                                        <p class="text-sm font-medium text-gray-900 dark:text-gray-100 truncate flex items-center gap-1.5">
                                            {{ $track->name }}
                                            <x-source-icon :source="$track->source" />
                                        </p>
                                        <p class="text-xs text-gray-400 dark:text-gray-600 truncate">
                                            {{ $track->artist?->name }}
                                            @if($track->album)
                                                · {{ $track->album->name }}
                                            @endif
                                        </p>
                                    </div>
                                    <span class="text-xs text-gray-400 dark:text-gray-600 flex-shrink-0 ml-2">
                                        {{ number_format($track->plays_count) }}
                                    </span>
                                </div>
                                <div class="h-1.5 bg-gray-100 dark:bg-stone-800 rounded-full overflow-hidden">
                                    <div class="h-full bg-gray-900 dark:bg-gray-100 rounded-full"
                                         style="width: {{ $maxPlays > 0 ? round($track->plays_count / $maxPlays * 100) : 0 }}%"></div>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </x-card>

        {{-- Source distribution --}}
        <x-card class="p-6 md:p-8">
            <h2 class="text-sm font-medium uppercase tracking-wider text-gray-400 dark:text-gray-600 mb-5">By Source</h2>
            @if($sourceDistribution->isEmpty())
                <p class="text-sm text-gray-400 dark:text-gray-600">No data yet</p>
            @else
                @php $sourceMax = $sourceDistribution->first()->count; @endphp
                <div class="space-y-3">
                    @foreach($sourceDistribution as $row)
                        <div class="flex items-center gap-3">
                            <div class="flex-1 min-w-0">
                                <div class="flex items-center justify-between mb-1">
                                    <span class="text-sm font-medium text-gray-900 dark:text-gray-100 capitalize">
                                        {{ $row->source_type === 'unknown' ? 'Other' : $row->source_type }}
                                    </span>
                                    <span class="text-xs text-gray-400 dark:text-gray-600 ml-2">{{ number_format($row->count) }}</span>
                                </div>
                                <div class="h-1.5 bg-gray-100 dark:bg-stone-800 rounded-full overflow-hidden">
                                    <div class="h-full bg-gray-900 dark:bg-gray-100 rounded-full"
                                         style="width: {{ $sourceMax > 0 ? round($row->count / $sourceMax * 100) : 0 }}%"></div>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </x-card>

        {{-- Plays by hour --}}
        <x-card class="p-6 md:p-8">
            <h2 class="text-sm font-medium uppercase tracking-wider text-gray-400 dark:text-gray-600 mb-5">Listening by Hour</h2>
            @php $maxHour = max($playsByHour) ?: 1; @endphp
            <div class="flex items-end gap-1 h-24">
                @foreach($playsByHour as $hour => $count)
                    <div class="flex-1 flex flex-col items-center gap-1 group">
                        <div @class(['w-full rounded-t-sm transition-all', 'bg-gray-900 dark:bg-gray-300' => $count > 0, 'bg-gray-100 dark:bg-stone-800' => $count <= 0])
                             style="height: {{ $maxHour > 0 ? round($count / $maxHour * 100) : 0 }}%; min-height: {{ $count > 0 ? '2px' : '0' }};"
                             title="{{ $hour }}:00 — {{ number_format($count) }} plays"></div>
                    </div>
                @endforeach
            </div>
            <div class="flex gap-1 mt-1">
                @foreach($playsByHour as $hour => $count)
                    <div class="flex-1 text-center">
                        @if($hour % 6 === 0)
                            <span class="text-[9px] text-gray-300 dark:text-stone-600">{{ $hour }}h</span>
                        @endif
                    </div>
                @endforeach
            </div>
        </x-card>

        {{-- Plays by day of week --}}
        <x-card class="p-6 md:p-8">
            <h2 class="text-sm font-medium uppercase tracking-wider text-gray-400 dark:text-gray-600 mb-5">Listening by Day</h2>
            @php
                $dayNames = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
                $maxDay = max($playsByDay) ?: 1;
            @endphp
            <div class="flex items-end gap-3 h-24">
                @foreach($playsByDay as $dow => $count)
                    <div class="flex-1 flex flex-col items-center gap-1">
                        <div class="w-full rounded-t-sm bg-gray-900 dark:bg-gray-300"
                             style="height: {{ $maxDay > 0 ? round($count / $maxDay * 100) : 0 }}%; min-height: {{ $count > 0 ? '2px' : '0' }};"
                             title="{{ $dayNames[$dow] }} — {{ number_format($count) }} plays"></div>
                    </div>
                @endforeach
            </div>
            <div class="flex gap-3 mt-2">
                @foreach($playsByDay as $dow => $count)
                    <div class="flex-1 text-center">
                        <span class="text-[10px] text-gray-400 dark:text-gray-600">{{ $dayNames[$dow] }}</span>
                    </div>
                @endforeach
            </div>
        </x-card>

        {{-- Device activity --}}
        @if($deviceStats->isNotEmpty())
            <x-card class="p-6 md:p-8 lg:col-span-2">
                <h2 class="text-sm font-medium uppercase tracking-wider text-gray-400 dark:text-gray-600 mb-5">Device Activity</h2>
                @php $maxDevicePlays = $deviceStats->first()['plays']; @endphp
                <div class="grid sm:grid-cols-2 gap-4">
                    @foreach($deviceStats as $stat)
                        <div class="flex items-center gap-4">
                            <div class="w-9 h-9 rounded-xl bg-gray-100 dark:bg-stone-800 flex items-center justify-center flex-shrink-0">
                                <i class="fa-solid fa-tv text-gray-400 dark:text-gray-500 text-sm"></i>
                            </div>
                            <div class="flex-1 min-w-0">
                                <div class="flex items-center justify-between mb-1">
                                    <a href="{{ route('devices.show', $stat['device']) }}"
                                       class="text-sm font-medium text-gray-900 dark:text-gray-100 truncate hover:underline">
                                        {{ $stat['device']->device_name }}
                                    </a>
                                    <span class="text-xs text-gray-400 dark:text-gray-600 ml-2 flex-shrink-0">
                                        {{ number_format($stat['plays']) }}
                                    </span>
                                </div>
                                <div class="h-1.5 bg-gray-100 dark:bg-stone-800 rounded-full overflow-hidden">
                                    <div class="h-full bg-gray-900 dark:bg-gray-100 rounded-full"
                                         style="width: {{ $maxDevicePlays > 0 ? round($stat['plays'] / $maxDevicePlays * 100) : 0 }}%"></div>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </x-card>
        @endif

        @if($insights)
            @php
                $h2 = 'text-sm font-medium uppercase tracking-wider text-gray-400 dark:text-gray-600 mb-1';
                $sub = 'text-xs text-gray-400 dark:text-gray-600 mb-5';
                $pct = fn ($v) => $v === null ? '—' : round($v * 100).'%';
                $weekMax = max(1, collect($insights['weekly'])->max(fn ($w) => $w['new'] + $w['repeat']));
            @endphp

            {{-- New against repeat per week --}}
            <x-card class="p-6 md:p-8">
                <h2 class="{{ $h2 }}">New vs Repeat</h2>
                <p class="{{ $sub }}">Tracks per week, last {{ $insights['range']['days'] }} days: first play ever against played before.</p>
                <div class="flex items-end gap-1 h-24">
                    @foreach($insights['weekly'] as $w)
                        @php $total = $w['new'] + $w['repeat']; @endphp
                        <div class="flex-1 flex flex-col justify-end h-full" title="Week of {{ $w['week'] }}: {{ number_format($w['new']) }} new, {{ number_format($w['repeat']) }} repeat">
                            <div class="w-full rounded-t-sm bg-gray-900 dark:bg-gray-300" style="height: {{ round($w['new'] / $weekMax * 100) }}%; min-height: {{ $w['new'] > 0 ? '2px' : '0' }};"></div>
                            <div class="w-full bg-gray-300 dark:bg-stone-600" style="height: {{ round($w['repeat'] / $weekMax * 100) }}%; min-height: {{ $w['repeat'] > 0 ? '2px' : '0' }};"></div>
                        </div>
                    @endforeach
                </div>
                <p class="text-[10px] text-gray-400 dark:text-gray-600 mt-2">Dark: new. Light: repeat.</p>
            </x-card>

            {{-- Skip rate per artist --}}
            <x-card class="p-6 md:p-8">
                <h2 class="{{ $h2 }}">Most Skipped Artists</h2>
                <p class="{{ $sub }}">
                    Stopped before {{ round($insights['skips']['rule']['fraction'] * 100) }}% of the track; artists with at least {{ $insights['skips']['rule']['min_plays'] }} measured plays.
                    Overall {{ $pct($insights['skips']['rate']) }}.
                </p>
                @forelse($insights['skips']['artists'] as $a)
                    <div class="flex items-center justify-between py-1.5">
                        <a href="{{ route('artists.show', $a['id']) }}" class="text-sm text-gray-900 dark:text-gray-100 truncate hover:underline">{{ $a['name'] }}</a>
                        <span class="text-xs text-gray-400 dark:text-gray-600 ml-2 flex-shrink-0">{{ $pct($a['rate']) }} · {{ $a['skipped'] }}/{{ $a['plays'] }}</span>
                    </div>
                @empty
                    <x-empty-state title="No skips to show" />
                @endforelse
            </x-card>

            {{-- Mood and tempo per part of the day --}}
            <x-card class="p-6 md:p-8">
                <h2 class="{{ $h2 }}">Mood &amp; Tempo by Time of Day</h2>
                <p class="{{ $sub }}">From analysed own files only ({{ $insights['timezone'] }} time).</p>
                @if($insights['analysis'])
                    @foreach($insights['parts_of_day'] as $p)
                        <div class="py-1.5 flex items-baseline justify-between gap-3">
                            <span class="text-sm text-gray-900 dark:text-gray-100 capitalize">{{ $p['part'] }}
                                <span class="text-[10px] text-gray-400 dark:text-gray-600">{{ sprintf('%02d–%02d', $p['hours']['from'], $p['hours']['until']) }}h</span></span>
                            <span class="text-xs text-gray-400 dark:text-gray-600 text-right">
                                @if($p['analysed_plays'] > 0)
                                    {{ $p['bpm'] !== null ? round($p['bpm']).' BPM' : '' }}{{ $p['moods'] ? ' · '.collect($p['moods'])->take(2)->pluck('name')->implode(', ') : '' }}
                                @else
                                    nothing analysed
                                @endif
                            </span>
                        </div>
                    @endforeach
                @else
                    <p class="text-sm text-gray-400 dark:text-gray-600">Needs audio analysis (Full profile).</p>
                @endif
            </x-card>

            {{-- What you play when it is late --}}
            <x-card class="p-6 md:p-8">
                <h2 class="{{ $h2 }}">Late at Night</h2>
                <p class="{{ $sub }}">{{ number_format($insights['late']['plays']) }} plays between {{ $insights['late']['hours']['from'] }}:00 and {{ sprintf('%02d', $insights['late']['hours']['until'] - 1) }}:59.</p>
                @forelse(array_slice($insights['late']['artists'], 0, 5) as $a)
                    <div class="flex items-center justify-between py-1.5">
                        <a href="{{ route('artists.show', $a['id']) }}" class="text-sm text-gray-900 dark:text-gray-100 truncate hover:underline">{{ $a['name'] }}</a>
                        <span class="text-xs text-gray-400 dark:text-gray-600 ml-2 flex-shrink-0">{{ number_format($a['plays']) }}</span>
                    </div>
                @empty
                    <x-empty-state title="Nothing played late" />
                @endforelse
                @if($insights['late']['moods'])
                    <p class="text-xs text-gray-400 dark:text-gray-600 mt-3">Moods: {{ collect($insights['late']['moods'])->take(3)->pluck('name')->implode(', ') }}</p>
                @endif
            </x-card>
        @endif

    </div>
</x-app-layout>

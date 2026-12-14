@props(['href', 'src' => null, 'title', 'subtitle' => null, 'colors' => null, 'seed' => '', 'icon' => 'fa-solid fa-music', 'play' => null, 'playLabel' => 'Play', 'round' => false, 'note' => null, 'hide' => null, 'hideLabel' => 'Hide'])
{{-- A tile for anything that is not an album: a playlist, a radio station, a mixed "recently played" entry. Cover on top, a footer tinted by the
     cover's colours (App\Domain\Artwork\ArtworkTint), an optional quick-play and an optional third line `note` (a reason). `src` is already a processed proxy URL (or null for the placeholder). --}}
<x-card compact flush class="tint group w-36 shrink-0 snap-start sm:w-40 lg:w-44" style="{{ \App\Domain\Artwork\ArtworkTint::style($colors) }}">
    <div class="relative aspect-square">
        <a href="{{ $href }}" class="block h-full">
            <x-artwork-thumb :src="$src" :colors="$colors" :seed="$seed ?: $title" :icon="$icon" size="w-full h-full" :rounded="$round ? 'rounded-full' : 'rounded-none'" class="text-3xl" />
        </a>
        @if($hide)
            <button type="button" wire:click="{{ $hide }}" title="{{ $hideLabel }}" aria-label="{{ $hideLabel }}"
                    class="absolute left-2 top-2 flex h-8 w-8 items-center justify-center rounded-full bg-black/55 text-white opacity-0 transition hover:bg-black/75 focus-visible:opacity-100 group-hover:opacity-100 group-focus-within:opacity-100 [@media(hover:none)]:opacity-100"><i class="fa-solid fa-eye-slash text-xs"></i></button>
        @endif
        @if($play)
            <x-quick-play :action="$play" :label="$playLabel" />
        @endif
    </div>
    <div class="px-3 py-2.5">
        <a href="{{ $href }}" class="block truncate text-[13px] font-medium leading-tight hover:underline" title="{{ $title }}">{{ $title }}</a>
        @if($subtitle)
            <p class="tint-muted mt-0.5 truncate text-xs leading-tight" title="{{ $subtitle }}">{{ $subtitle }}</p>
        @endif
        @if($note)
            <p class="tint-muted mt-0.5 truncate text-[11px] leading-tight" title="{{ $note }}">{{ $note }}</p>
        @endif
    </div>
</x-card>

<x-card class="p-6 md:p-8 mb-6">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            <h2 class="text-sm font-medium uppercase tracking-wider text-gray-400 dark:text-gray-600 mb-1">In Words</h2>
            <p class="text-xs text-gray-400 dark:text-gray-600">
                Written by AI from the totals of the last {{ $days }} days{{ $ai['shares_names'] ? ', with your most played artists and tracks' : ', without artist or track names' }}. It can be wrong.
            </p>
        </div>
        <x-secondary-button size="sm" type="button" wire:click="analyse({{ $analysis ? 'true' : 'false' }})" wire:loading.attr="disabled">
            <span wire:loading.remove wire:target="analyse">{{ $analysis ? 'Ask again' : 'Analyse my listening' }}</span>
            <span wire:loading wire:target="analyse"><i class="fa-solid fa-spinner fa-spin"></i> Thinking…</span>
        </x-secondary-button>
    </div>

    @if($error)
        <x-alert type="error" class="mt-4">{{ $error }}</x-alert>
    @endif

    @if($analysis)
        <p class="mt-5 text-sm text-gray-700 dark:text-gray-300">{{ $analysis['summary'] }}</p>

        <dl class="mt-5 grid gap-4 md:grid-cols-2">
            @foreach($analysis['observations'] as $item)
                <div>
                    <dt class="text-sm font-medium text-gray-900 dark:text-gray-100">{{ $item['title'] }}</dt>
                    <dd class="mt-0.5 text-sm text-gray-500 dark:text-gray-400">{{ $item['text'] }}</dd>
                </div>
            @endforeach
        </dl>

        @foreach($analysis['ideas'] as $i => $idea)
            <div wire:key="idea-{{ $i }}" class="mt-4 flex items-center justify-between gap-3 rounded-xl bg-gray-50 dark:bg-stone-800/60 px-4 py-3">
                <div class="min-w-0">
                    <p class="text-sm text-gray-900 dark:text-gray-100">{{ $idea['title'] }}</p>
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ $idea['prompt'] }}</p>
                </div>
                <x-secondary-button size="sm" type="button" wire:click="makeIdea({{ $i }})" wire:loading.attr="disabled">
                    <span wire:loading.remove wire:target="makeIdea({{ $i }})">Make playlist</span>
                    <span wire:loading wire:target="makeIdea({{ $i }})"><i class="fa-solid fa-spinner fa-spin"></i></span>
                </x-secondary-button>
            </div>
        @endforeach
    @endif
</x-card>

{{-- Beside Shuffle in the library hero: a pill of the same height that asks a question. Clicking into it shows ideas for the time of day; tapping one plays it. --}}
<div class="w-full sm:w-80"
     x-data="{
         open: false,
         ideas: [],
         {{-- The browser's clock: the server's timezone may differ. --}}
         show() {
             const hour = new Date().getHours();
             this.ideas = hour < 5 ? ['Something soft', 'Late-night jazz', 'Help me fall asleep']
                 : hour < 12 ? ['Easy wake-up music', 'Coffee and jazz', 'Get me going']
                 : hour < 18 ? ['Something upbeat', 'Music to focus', 'Background music']
                 : ['Something mellow', 'Dinner music', 'Friends are over'];
             this.open = true;
         },
         ask(idea = null) {
             if (idea) $wire.prompt = idea;
             if (!$wire.prompt.trim()) { this.show(); this.$refs.question.focus(); return; }
             this.open = false;
             $wire.play();
         },
     }"
     x-on:click.outside="open = false" x-on:keydown.escape="open = false">
    <form x-on:submit.prevent="ask()" class="flex items-center rounded-full bg-white/80 pl-5 pr-2 shadow-sm dark:bg-white/10"
          title="Chosen by AI from your library. Replaces the queue of your pinned player; no playlist is saved.">
        <input type="text" x-ref="question" wire:model="prompt" x-on:focus="show()" wire:loading.attr="disabled" wire:target="play"
               maxlength="{{ \App\Domain\Ai\PlaylistRequest::MAX_PROMPT }}" placeholder="What do you want to hear?" aria-label="What do you want to hear?"
               autocomplete="off" class="min-w-0 flex-1 border-0 bg-transparent px-0 py-3 text-base text-gray-900 focus:outline-none focus:ring-0 dark:text-gray-100">
        <button type="submit" wire:loading.attr="disabled" wire:target="play" aria-label="Play what you asked for"
                class="flex h-9 w-9 flex-none items-center justify-center rounded-full bg-gray-900 text-white transition hover:bg-gray-700 focus:outline-none focus:ring-2 focus:ring-gray-300 disabled:opacity-50 dark:bg-white dark:text-gray-900 dark:hover:bg-gray-200">
            <span wire:loading.remove wire:target="play"><i class="fa-solid fa-play text-xs"></i></span>
            <span wire:loading wire:target="play"><i class="fa-solid fa-spinner fa-spin text-xs"></i></span>
        </button>
    </form>

    <div x-show="open" x-transition x-cloak class="mt-3 flex flex-wrap gap-2" aria-label="Ideas">
        <template x-for="idea in ideas" :key="idea">
            <button type="button" x-text="idea" x-on:click="ask(idea)"
                    class="rounded-full bg-black/10 px-3 py-1.5 text-sm transition hover:bg-black/20 dark:hover:bg-white/20 focus:outline-none focus:ring-2 focus:ring-gray-300 dark:bg-white/10"></button>
        </template>
    </div>

    <p wire:loading wire:target="play" class="mt-3 text-sm opacity-70" role="status">Looking through your library…</p>
    <div wire:loading.remove wire:target="play">
        <x-input-error :messages="$errors->get('prompt')" class="mt-2" />
        @if($error)
            <x-alert type="error" class="mt-3">{{ $error }}</x-alert>
        @endif
        @if($playing)
            <x-alert type="success" class="mt-3">{{ $playing }}</x-alert>
        @endif
    </div>
</div>

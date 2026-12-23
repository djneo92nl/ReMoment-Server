@props(['count'])
{{-- A numbered track list in one card: one column, two from 2xl and three from 3xl, read top to bottom like a chart. `count` = the rows in the slot.
     Every row draws its line on top; the first of each column falls outside the card, which clips. --}}
<x-card flush>
    <div {{ $attributes->merge(['class' => '-mt-px grid grid-cols-1 [&>*]:border-t [&>*]:border-gray-100 dark:[&>*]:border-stone-800/70 2xl:grid-flow-col 2xl:grid-cols-2 2xl:gap-x-8 2xl:[grid-template-rows:repeat(var(--rows-2),auto)] 3xl:grid-cols-3 3xl:[grid-template-rows:repeat(var(--rows-3),auto)]']) }}
         style="--rows-2:{{ max(1, (int) ceil(min($count, 10) / 2)) }};--rows-3:{{ max(1, (int) ceil($count / 3)) }}">
        {{ $slot }}
    </div>
</x-card>

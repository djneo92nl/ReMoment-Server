<div class="space-y-4" data-test="device-matrix">
    <label class="flex items-center gap-2 text-sm text-gray-500"><input type="checkbox" wire:model.live="onlyDifferences" class="rounded border-gray-300 dark:border-stone-600"> Only where devices differ</label>

    @if($devices->isEmpty())
        <x-empty-state icon="tv" title="No devices yet" text="Add a device to compare capabilities." />
    @else
        <div class="overflow-x-auto rounded-2xl border border-gray-200/70 bg-white dark:border-stone-800 dark:bg-stone-900">
            <table class="min-w-full text-sm">
                <thead>
                    <tr class="border-b border-gray-200 dark:border-stone-800">
                        <th class="sticky left-0 bg-white px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-gray-400 dark:bg-stone-900 dark:text-gray-600">Device</th>
                        @foreach($columns as $c)
                            <th class="px-3 py-3 align-bottom"><span class="block text-xs font-medium text-gray-500 [writing-mode:vertical-rl] rotate-180">{{ str_replace('_', ' ', $c) }}</span></th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-stone-800">
                    @foreach($devices as $d)
                        <tr data-test="matrix-row">
                            <td class="sticky left-0 whitespace-nowrap bg-white px-4 py-2.5 dark:bg-stone-900"><a href="{{ route('devices.technical', $d) }}" class="font-medium text-gray-900 hover:underline dark:text-gray-100">{{ $d->device_name }}</a><p class="text-xs text-gray-500">{{ $d->device_product_type }}</p></td>
                            @foreach($columns as $c)
                                @php($has = in_array($c, $have[$d->id], true))
                                <td class="px-3 py-2.5 text-center" data-cap="{{ $c }}" data-has="{{ $has ? 1 : 0 }}"><i class="fa-solid {{ $has ? 'fa-circle-check text-emerald-500' : 'fa-minus text-gray-300 dark:text-stone-700' }}" aria-label="{{ $has ? 'yes' : 'no' }}"></i></td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="text-xs text-gray-500">Dynamic capabilities (source controls, move playback) show only while they apply. Verified on hardware: nothing here claims it.</p>
    @endif
</div>

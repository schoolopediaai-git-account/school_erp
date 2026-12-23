{{--
 | "Add a set" (Sale): one tap puts every line of the set on the sale. The
 | student's class's sets first, then those for every class. Sets of other
 | classes are not offered - their items can still be added one by one.
--}}
@php
    $kitRow = fn ($kit) => trans_choice('{1}:count item|[2,*]:count items', $kit->lines->count(), ['count' => $kit->lines->count()]);
@endphp

<x-fieldset :title="__('Add a set')" :columns="1" :note="__('A set puts all its items on the sale at once. Then choose the sizes.')">
    <div class="flex flex-col gap-4">
        @foreach ([[$classKits, __('For :class', ['class' => $card['class']])], [$generalKits, __('For every class')]] as [$group, $heading])
            @if ($group->isNotEmpty())
                <div class="flex flex-col gap-2">
                    <p class="t-overline text-ink-muted">{{ $heading }}</p>
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
                        @foreach ($group as $kit)
                            <button
                                type="button"
                                wire:key="sale-kit-{{ $kit->id }}"
                                wire:click="addKit({{ $kit->id }})"
                                wire:loading.attr="disabled"
                                wire:target="addKit({{ $kit->id }})"
                                class="flex items-center justify-between gap-3 border border-line px-4 py-3 text-left transition-colors hover:border-copper hover:bg-surface-tint focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-copper disabled:opacity-60"
                                dusk="sale-kit-{{ $kit->id }}"
                            >
                                <span class="min-w-0">
                                    <span class="block truncate font-medium text-ink">{{ $kit->name }}</span>
                                    <span class="t-num block text-sm text-ink-muted">{{ $kitRow($kit) }}</span>
                                </span>
                                <span class="t-label shrink-0 text-sm text-copper-text" aria-hidden="true">+ {{ __('Add') }}</span>
                            </button>
                        @endforeach
                    </div>
                </div>
            @endif
        @endforeach
    </div>
</x-fieldset>

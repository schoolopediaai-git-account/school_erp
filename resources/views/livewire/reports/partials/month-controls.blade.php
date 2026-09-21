{{--
    What the month report shows: which class and section (students only),
    which month - and how to look at it. On a phone each choice is a
    full-width row; wider, they sit on one line.

    Needs $isStaff; $targets for students.
--}}
<section class="u-hover-shadow flex flex-col gap-4 border border-line border-t-[3px] border-t-copper bg-surface-raised p-3 sm:p-5" aria-label="{{ __('What to show') }}">
    <div class="flex flex-col gap-4 lg:flex-row lg:items-end lg:gap-6">
        @unless ($isStaff)
            <div class="w-full lg:w-[26rem]" wire:key="for-{{ $for }}">
                <x-form.class-section property="for" :options="$targets" :value="$for" />
            </div>
        @endunless

        {{-- The month, stepped. --}}
        <div @class(['flex items-center justify-between gap-2', 'lg:ml-auto' => ! $isStaff])>
            <x-button variant="ghost" size="sm" class="px-3" wire:click="shiftMonth(-1)" aria-label="{{ __('Previous month') }}">‹</x-button>
            <p class="t-label min-w-40 text-center text-ink">{{ $monthLabel }}</p>
            <x-button variant="ghost" size="sm" class="px-3" wire:click="shiftMonth(1)" :disabled="$isCurrentMonth" aria-label="{{ __('Next month') }}">›</x-button>
        </div>

        {{-- How to look at it. The sheet is a wide-screen view. --}}
        <div @class(['grid grid-cols-2 border border-line-strong sm:flex sm:w-fit', 'lg:ml-auto' => $isStaff]) role="group" aria-label="{{ __('View') }}">
            @foreach (['people' => __('People'), 'calendar' => __('Calendar'), 'sheet' => __('Sheet')] as $key => $viewLabel)
                <button
                    type="button"
                    wire:click="setView('{{ $key }}')"
                    aria-pressed="{{ $view === $key ? 'true' : 'false' }}"
                    @class([
                        't-label h-10 px-4 transition-colors duration-200',
                        'hidden sm:block' => $key === 'sheet',
                        'bg-copper text-ink-invert' => $view === $key,
                        'text-ink-muted hover:bg-surface-tint hover:text-ink' => $view !== $key,
                    ])
                >{{ $viewLabel }}</button>
            @endforeach
        </div>
    </div>
</section>

{{--
 | Library → Reports (L-17). One report at a time, picked from the tabs; each
 | reads the library the switcher chose. Excel carries every row; Print
 | renders every row (to the print limit), then the browser prints the page
 | with the school's letterhead and none of the screen's controls.
--}}
<div class="flex flex-col gap-8" x-data x-on:afterprint.window="$wire.donePrinting()">
    <x-page-header
        :title="__('Library reports')"
        :subtitle="$library ? __(':library — pick a report below. You can open each one in Excel or print it.', ['library' => $library->name]) : __('Pick a report below. You can open each one in Excel or print it.')"
        data-print-hide
    >
        <x-slot:actions>
            <livewire:library.library-switcher />
            @if ($library && ($paged?->total() ?? 0) > 0)
                <x-button wire:click="export" variant="ghost" wire:loading.attr="disabled" wire:target="export" data-export>
                    <span wire:loading.remove wire:target="export">{{ __('Excel') }}</span>
                    <span wire:loading wire:target="export">{{ __('Preparing…') }}</span>
                </x-button>
                <x-button wire:click="preparePrint" variant="ghost" wire:loading.attr="disabled" wire:target="preparePrint" data-print>
                    <span wire:loading.remove wire:target="preparePrint">{{ __('Print') }}</span>
                    <span wire:loading wire:target="preparePrint">{{ __('Preparing…') }}</span>
                </x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    @if (! $library)
        <x-card :title="__('No library yet')" tone="raised" accent="stone" :lift="false">
            <p class="text-body leading-6 text-ink-soft">{{ __('There is no library for you yet. The admin can add a library and its librarian on the Library setup page.') }}</p>
        </x-card>
    @else
        {{-- The seven reports; Fines and Stock check came with wave 3 (L-21, L-22). --}}
        <div class="-mt-2 flex flex-wrap gap-x-6 gap-y-2 border-b border-line" role="tablist" data-print-hide>
            @foreach ($reportTabs as $key => $label)
                <button type="button" role="tab" aria-selected="{{ $report === $key ? 'true' : 'false' }}" wire:click="showReport('{{ $key }}')" data-tab="{{ $key }}" @class([
                    't-label -mb-px shrink-0 border-b-2 pb-2 text-sm whitespace-nowrap transition-colors',
                    'border-copper text-copper-text' => $report === $key,
                    'border-transparent text-ink-muted hover:text-ink' => $report !== $key,
                ])>{{ $label }}</button>
            @endforeach
        </div>

        <div wire:loading.delay wire:target="showReport" class="t-overline text-ink-muted" data-print-hide>{{ __('Loading…') }}</div>

        <div wire:loading.remove wire:target="showReport" class="flex flex-col gap-8">
            @include('livewire.library.reports.'.$report)
        </div>
    @endif
</div>

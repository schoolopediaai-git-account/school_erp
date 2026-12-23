<div class="flex flex-col gap-5 sm:gap-8">
    @if ($layout)
        {{-- ============================================ one layout, open --}}
        <x-page-header :title="$layout->name">
            <x-slot:actions>
                {{-- The designer decides whether leaving loses anything. --}}
                <x-button variant="ghost" x-on:click="$dispatch('designer-leave')">‹ {{ __('All layouts') }}</x-button>
                <x-button variant="ghost" wire:click="editDetails({{ $layout->id }})" data-details>{{ __('Details and classes') }}</x-button>
                {{-- A made-up student on the layout as saved (owner, 2026-09-30). --}}
                <x-button variant="ghost" :href="route('exams.report.layouts.preview', $layout->id)" target="_blank"
                    title="{{ __('Filled with a made-up student, as last saved — save first to see your changes') }}" data-preview>{{ __('Preview') }}</x-button>
                <x-button variant="ghost" href="#test-print">{{ __('Test print') }}</x-button>
            </x-slot:actions>
        </x-page-header>

        <div class="flex flex-wrap items-center gap-x-6 gap-y-2 border-t border-line pt-4 text-sm text-ink-soft">
            <span class="t-num">{{ $layout->paper }} · {{ $orientations[$layout->orientation] ?? $layout->orientation }}</span>
            <span>{{ $layout->print_background ? __('Prints the picture under the values — for plain paper') : __('Prints the values only — for the school’s printed stationery') }}</span>
            @php $range = $rangeLabel($layout->classes); @endphp
            <span class="flex flex-wrap items-center gap-1.5">
                @if ($range && $layout->classes->count() > 1)
                    <span class="border border-line bg-surface-sunk px-2 py-0.5 text-sm text-ink">{{ $range }}</span>
                @else
                @forelse ($layout->classes as $c)
                    <span class="border border-line bg-surface-sunk px-2 py-0.5 text-sm text-ink-soft" wire:key="head-class-{{ $c->id }}">{{ $c->name }}</span>
                @empty
                    <span class="border-l-[3px] border-l-warning bg-warning-fill px-3 py-1 text-ink">{{ __('No class yet — no card prints from it.') }}</span>
                @endforelse
                @endif
            </span>
        </div>

        @error('pageUploads')
            <p class="border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-body text-ink" role="alert">{{ $message }}</p>
        @enderror

        {{-- Placing boxes to the millimetre needs a pointer and room. --}}
        <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-4 py-3 text-body text-ink-soft lg:hidden">
            {{ __('Layouts are designed on a larger screen — a laptop or desktop. Here you can change the details and classes, and test print.') }}
        </p>

        @include('livewire.exams.report-layouts.designer')

        @include('livewire.exams.report-layouts.test-print')
    @else
        {{-- ================================================== the list --}}
        <x-page-header :title="__('Report layouts')"
            :subtitle="__('Your school’s report card as it is printed: upload it as a picture or a PDF, then drag each value — the name, the marks table, the rank — to its place. Each layout prints the report cards of the classes you give it.')">
            <x-slot:actions>
                <x-button wire:click="newLayout" data-new-layout>{{ __('New layout') }}</x-button>
            </x-slot:actions>
        </x-page-header>

        @include('livewire.exams.report-layouts.list')
    @endif

    @if ($formOpen)
        @include('livewire.exams.report-layouts.details')
    @endif

    @if ($confirmingDelete)
        @php
            $doomed = $layouts->firstWhere('id', $confirmingDelete);
            $doomedClasses = $doomed?->classes->pluck('name')->join(', ');
        @endphp
        <x-confirm
            :title="__('Remove “:name”?', ['name' => $doomed?->name])"
            :body="$doomedClasses
                ? __('Its pages and every value placed on them are removed. :classes will have no report card to print until another layout is given them.', ['classes' => $doomedClasses])
                : __('Its pages and every value placed on them are removed. No class uses it.')"
            :confirm="__('Remove layout')"
            action="delete"
            cancel="$set('confirmingDelete', null)"
        />
    @endif
</div>

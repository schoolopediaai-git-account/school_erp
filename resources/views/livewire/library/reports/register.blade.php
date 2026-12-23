{{-- Issue / return register: every book lent or taken back between two dates. --}}
@php
    $fromLabel = \Illuminate\Support\Carbon::parse($range['from'])->format('d/m/Y');
    $toLabel = \Illuminate\Support\Carbon::parse($range['to'])->format('d/m/Y');
@endphp

<x-card :lift="false" tone="raised" accent="copper" data-print-hide>
    <div class="flex flex-wrap items-start gap-4">
        <div class="w-full sm:w-44">
            <x-form.date name="from" :label="__('From')" :value="$from" range="any" required wire:model.live="from" />
        </div>
        <div class="w-full sm:w-44">
            <x-form.date name="to" :label="__('To')" :value="$to" range="any" required wire:model.live="to" />
        </div>
        <div class="w-full sm:w-44">
            <x-form.select name="class" :label="__('Class')" wire:model.live="class" :options="$classes" :placeholder="__('All classes')" />
        </div>
        {{-- A section belongs to a class, so it waits for one. --}}
        <div class="w-full sm:w-44">
            <x-form.select name="section" :label="__('Section')" wire:model.live="section" :options="$sections"
                :placeholder="$class ? __('All sections') : __('Pick a class first')" :disabled="! $class" />
        </div>
        <div class="w-full sm:w-64">
            <x-form.field name="borrower" :label="__('Student or staff')" wire:model.live.debounce.400ms="borrower" :helper="__('Name, admission no or employee code')" />
        </div>
    </div>
    <div class="mt-5 flex justify-end border-t border-line-soft pt-4">
        <x-button wire:click="clearFilters" variant="ghost" size="sm">{{ __('Clear filters') }}</x-button>
    </div>
</x-card>

{{-- A tile narrows the list below to what it counts (owner, 2026-12-13); a second click shows all again. --}}
<div class="grid grid-cols-2 gap-4 lg:grid-cols-4" data-print-hide>
    <x-stat :label="__('Books given')" :value="number_format($summary['issued'])" :meta="__('in these dates')"
        :note="__('Books lent out between the dates above.')"
        :click="'pickCard(\'issued\')'" :picked="$card === 'issued'" accent="copper" :index="0" data-card="issued" />
    <x-stat :label="__('Books returned')" :value="number_format($summary['returned'])" :meta="__('in these dates')"
        :note="__('Books brought back between the dates above.')"
        :click="'pickCard(\'returned\')'" :picked="$card === 'returned'" accent="amber" :index="1" data-card="returned" />
    <x-stat :label="__('Not back yet')" :value="number_format($summary['out'])"
        :note="__('Books from this list that are still with the reader.')"
        :click="'pickCard(\'out\')'" :picked="$card === 'out'" accent="stone" :index="2" data-card="out" />
    <x-stat :label="__('Late now')" :value="number_format($summary['late'])" :meta="$summary['late'] > 0 ? __('Past the return date') : null" :status="$summary['late'] > 0 ? 'danger' : null"
        :note="__('Books still out after their return date.')"
        :click="'pickCard(\'late\')'" :picked="$card === 'late'" accent="ink" :index="3" data-card="late" />
</div>

<x-card id="card-list" :lift="false" tone="raised" accent="copper" class="min-w-0 scroll-mt-20">
    <x-card-filter-chip :label="$this->cardLabel()" class="mb-4" data-print-hide />
    <x-print-header :title="__('Who took which book — :library', ['library' => $library->name])" />
    <p data-print-only class="mb-3 text-sm text-ink-soft">
        {{ $fromLabel }} – {{ $toLabel }}
        @if ($class) · {{ $classes[$class] ?? '' }}@if ($section && isset($sections[$section])) / {{ $sections[$section] }}@endif @endif
        @if (filled($borrower)) · {{ $borrower }} @endif
        @if ($this->cardLabel()) · {{ __('Showing: :card', ['card' => $this->cardLabel()]) }} @endif
        · {{ __('Given :issued, returned :returned, not back yet :out', ['issued' => $summary['issued'], 'returned' => $summary['returned'], 'out' => $summary['out']]) }}
    </p>

    <div class="mb-5 flex flex-wrap items-baseline justify-between gap-3 border-b border-line-soft pb-4" data-print-hide>
        <p class="text-lead text-ink">{{ __('Books given') }} <span class="t-num ml-2 text-ink-muted">{{ $fromLabel }} – {{ $toLabel }}</span></p>
        <p class="text-sm text-ink-muted">{{ __('A book given and returned in these dates shows on one line.') }}</p>
    </div>

    @if ($paged->isEmpty())
        <div class="px-2 py-12 text-center">
            @if ($this->cardLabel())
                <p class="text-lead text-ink">{{ __('Nothing under :card for these filters.', ['card' => $this->cardLabel()]) }}</p>
                <p class="mt-1 text-body text-ink-muted">{{ __('Pick another tile, or press Show all.') }}</p>
            @else
                <p class="text-lead text-ink">{{ __('No book was given or returned in these dates') }}</p>
                <p class="mt-1 text-body text-ink-muted">{{ __('Try picking more dates, or clear the filters.') }}</p>
            @endif
        </div>
    @else
        @include('livewire.library.reports._issues')
    @endif
</x-card>

@props([
    // Names the chart in the chart-click event and the PNG's file name.
    'key',
    'title',
    // How to draw it: bars (vertical), hbars (horizontal), lines, daily, donut.
    'kind' => 'bars',
    // The spec from the service: categories, ids, series, unit, horizontal,
    // palette - the format is documented at the top of resources/js/charts/index.js.
    'spec' => [],
    // One sentence under the title - what question the chart answers.
    'caption' => null,
    // Canvas height in px; the width is always the card's.
    'height' => 300,
    // Text shown in place of the chart when there is nothing to draw.
    'empty' => null,
])

@php
    // All zeros is nothing to draw: an axis of ₹0 reads as a broken chart.
    $hasData = ! empty($spec['series']) && ! empty($spec['categories'])
        && collect($spec['series'])->contains(fn ($s) => collect($s['data'] ?? [])->contains(fn ($v) => $v !== null && (float) $v != 0.0));
    // A new spec means a new chart: the key changes, Livewire swaps the
    // element, and Alpine draws it afresh (the canvas itself is wire:ignore).
    $hash = substr(md5(json_encode($spec) ?: ''), 0, 12);
@endphp

{{-- One chart card (M10-50). The figures come from the service; the colours
     from the design tokens, read in resources/js/charts at draw time. --}}
<x-card :lift="false" tone="raised" {{ $attributes->merge(['class' => 'min-w-0']) }}>
    <div class="flex flex-col gap-4"
        wire:key="chart-{{ $key }}-{{ $hash }}"
        x-data="chart({ key: @js($key), kind: @js($kind), spec: @js($hasData ? $spec : null), title: @js($title) })">
        <header class="flex items-start justify-between gap-3">
            <div class="min-w-0">
                <h3 class="t-title text-lg">{{ $title }}</h3>
                @if ($caption)
                    <p class="mt-1 text-sm text-ink-muted">{{ $caption }}</p>
                @endif
            </div>
            @if ($hasData)
                <x-button size="sm" variant="ghost" x-on:click="exportPng()" :aria-label="__('Download :t as an image', ['t' => $title])">{{ __('PNG') }}</x-button>
            @endif
        </header>

        @if ($hasData)
            <div wire:ignore class="w-full min-w-0" role="img" aria-label="{{ $title }}">
                <div x-ref="canvas" class="w-full" style="height: {{ (int) $height }}px"></div>
            </div>
        @else
            <div class="flex min-h-32 items-center border border-dashed border-line px-5 py-6">
                <p class="text-sm text-ink-muted">{{ $empty ?? __('Nothing posted in these months yet.') }}</p>
            </div>
        @endif

        {{ $slot }}
    </div>
</x-card>

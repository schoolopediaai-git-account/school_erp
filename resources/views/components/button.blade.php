@props([
    'variant' => 'primary',
    'type' => 'button',
    'href' => null,
    'size' => 'md',
    'block' => false,
])

@php
    // Reference .btn: mono uppercase 14px / 0.04em, 48px tall (36 small),
    // copper fill with a 1px copper border, sharp corners, no shadow.
    $base = 't-label inline-flex items-center justify-center gap-5 border px-3 transition-colors '
        . 'disabled:opacity-50 disabled:cursor-not-allowed';

    $sizes = [
        'sm' => 'h-9 gap-4',
        'md' => 'h-12',
    ];

    $variants = [
        // One primary per page.
        'primary' => 'bg-copper text-ink-invert border-copper hover:bg-copper-deep hover:border-copper-deep',
        'ghost' => 'bg-transparent text-ink border-line-strong hover:bg-surface-sunk hover:border-ink',
        'invert' => 'bg-surface text-ink border-surface hover:bg-surface-sunk hover:border-surface-sunk',
        'danger' => 'bg-error text-ink-invert border-error hover:opacity-90',
    ];

    $classes = trim(implode(' ', [
        $base,
        $sizes[$size] ?? $sizes['md'],
        $variants[$variant] ?? $variants['primary'],
        $block ? 'w-full' : '',
    ]));
@endphp

@if ($href)
    <a href="{{ $href }}" {{ $attributes->merge(['class' => $classes]) }}>{{ $slot }}</a>
@else
    <button type="{{ $type }}" {{ $attributes->merge(['class' => $classes]) }}>{{ $slot }}</button>
@endif

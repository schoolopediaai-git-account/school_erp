@props([
    'label',
    'value',
    'meta' => null,
    'status' => null,
    'accent' => 'copper',
])

@php
    // Status colour never travels alone - it always ships with a text label,
    // because red and green are the same colour under deuteranopia.
    $statusClasses = [
        'ok' => 'bg-success-fill text-success',
        'warn' => 'bg-warning-fill text-warning',
        'danger' => 'bg-error-fill text-error',
    ];

    $accents = [
        'amber' => 'border-t-amber',
        'copper' => 'border-t-copper',
        'stone' => 'border-t-stone',
        'ink' => 'border-t-ink',
    ];
@endphp

<div {{ $attributes->merge([
    'class' => 'flex flex-col gap-5 bg-surface-sunk border-t-[3px] px-6 py-8 '.($accents[$accent] ?? $accents['copper']),
]) }}>
    <p class="t-overline text-ink-muted">{{ $label }}</p>

    <p class="t-num text-4xl leading-none font-medium text-ink">{{ $value }}</p>

    @if ($meta)
        @if ($status)
            <span class="t-overline inline-flex w-fit items-center px-2 py-1 {{ $statusClasses[$status] ?? '' }}">
                {{ $meta }}
            </span>
        @else
            <p class="text-sm text-ink-muted">{{ $meta }}</p>
        @endif
    @endif
</div>

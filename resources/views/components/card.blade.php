@props([
    'title' => null,
    'action' => null,
    'accent' => 'copper',
])

@php
    // Reference .card: sand fill, a 3px brand-colour top border, and no other
    // border. Depth is a tone step, never a shadow.
    $accents = [
        'amber' => 'border-t-amber',
        'copper' => 'border-t-copper',
        'stone' => 'border-t-stone',
        'ink' => 'border-t-ink',
    ];
@endphp

<section {{ $attributes->merge([
    'class' => 'bg-surface-sunk border-t-[3px] '.($accents[$accent] ?? $accents['copper']),
]) }}>
    @if ($title)
        <header class="flex items-center justify-between gap-3 px-6 pt-6 pb-4">
            <h2 class="t-title text-xl">{{ $title }}</h2>
            @if ($action)
                <div class="shrink-0">{{ $action }}</div>
            @endif
        </header>
    @endif

    <div @class(['px-6 pb-6', 'pt-6' => ! $title])>
        {{ $slot }}
    </div>
</section>

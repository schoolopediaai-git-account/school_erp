@props([
    'title' => null,
    'action' => null,
    'accent' => 'copper',
    // sunk: the reference's sand card. raised: white with a hairline, for a
    // page that already carries tinted tiles and needs its panels to recede.
    'tone' => 'sunk',
    // Rises with the dashboard's hover shadow (u-lift) - every card, on every
    // page (owner, 2026-09-14). A card people type or tick into passes
    // :lift="false" and keeps the shadow without the rise (u-hover-shadow):
    // a form that moves under the pointer feels loose.
    'lift' => true,
])

@php
    // Reference .card: sand fill, a 3px brand-colour top border, and no other
    // border. At rest it has no shadow; add u-lift for one on hover.
    $accents = [
        'amber' => 'border-t-amber',
        'copper' => 'border-t-copper',
        'stone' => 'border-t-stone',
        'ink' => 'border-t-ink',
    ];

    $tones = [
        'sunk' => 'bg-surface-sunk',
        'raised' => 'bg-surface-raised border border-line-soft',
    ];
@endphp

<section {{ $attributes->merge([
    'class' => ($tones[$tone] ?? $tones['sunk']).' border-t-[3px] '.($accents[$accent] ?? $accents['copper']).($lift ? ' u-lift' : ' u-hover-shadow'),
]) }}>
    @if ($title)
        <header class="flex items-center justify-between gap-3 px-6 pt-6 pb-4">
            <h2 class="t-title text-xl capitalize">{{ $title }}</h2>
            @if ($action)
                <div class="shrink-0">{{ $action }}</div>
            @endif
        </header>
    @endif

    <div @class(['px-6 pb-6', 'pt-6' => ! $title])>
        {{ $slot }}
    </div>
</section>

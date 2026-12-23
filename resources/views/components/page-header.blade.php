@props(['title', 'subtitle' => null, 'actions' => null, 'eyebrow' => null])

{{--
    Reference .section-header: heading left, standfirst right behind a vertical
    hairline, both bottom-aligned. Below 900px it becomes one column and the
    hairline turns horizontal.

    On mobile a single action sits beside the heading; two or more get their own
    edge-to-edge row so nothing is crushed at 360px (ADR-018).
--}}
<header {{ $attributes->merge(['class' => 'flex flex-col gap-6']) }}>
    <div class="flex flex-col gap-5 sm:flex-row sm:items-end sm:justify-between">
        <div class="min-w-0">
            @if ($eyebrow)
                {{-- A short line over the title: what the page is for (a fee chart's name). --}}
                <div class="pb-2">{{ $eyebrow }}</div>
            @endif
            <h1 class="t-display capitalize">{{ $title }}</h1>
        </div>

        @if ($actions)
            <div class="flex flex-wrap items-center gap-3 sm:shrink-0">
                {{ $actions }}
            </div>
        @endif
    </div>

    @if ($subtitle)
        <p class="border-t border-line pt-5 text-lead leading-7 text-ink-soft">{{ $subtitle }}</p>
    @endif
</header>

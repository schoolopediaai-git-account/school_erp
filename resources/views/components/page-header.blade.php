@props(['title', 'subtitle' => null, 'actions' => null])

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
            <h1 class="t-display">{{ $title }}</h1>
        </div>

        @if ($actions)
            <div class="flex flex-wrap items-center gap-3 sm:shrink-0">
                {{ $actions }}
            </div>
        @endif
    </div>

    @if ($subtitle)
        <p class="border-t border-line pt-5 text-[17px] leading-7 text-ink-soft lg:max-w-2xl">{{ $subtitle }}</p>
    @endif
</header>

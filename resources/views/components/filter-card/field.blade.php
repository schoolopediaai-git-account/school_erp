@props([
    // A date box: a little wider at its smallest, so dd/mm/yyyy and the
    // calendar button always fit.
    'date' => false,
    // The search box: wider than the rest.
    'wide' => false,
])

{{--
 | One field of <x-filter-card>. Phone: the whole width. From 640 px a fixed
 | width (11rem, search 16rem) and the row wraps. From 1280 px (a laptop with
 | the sidebar) the fields may shrink a little, down to the smallest width
 | that still reads, so a report's filters fit on one line; they never grow
 | past their usual width.
--}}
<div {{ $attributes->class([
    'w-full min-w-0 xl:w-auto',
    'sm:w-64 xl:flex-[2_1_8rem] xl:max-w-64' => $wide,
    'sm:w-44 xl:flex-[1_1_8.5rem] xl:max-w-44' => $date && ! $wide,
    'sm:w-44 xl:flex-[1_1_7.5rem] xl:max-w-44' => ! $date && ! $wide,
]) }}>
    {{ $slot }}
</div>

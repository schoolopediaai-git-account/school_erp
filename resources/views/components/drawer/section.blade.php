@props([
    'title',
    // 2: label/value pairs side by side from sm up. 1: full-width blocks,
    // for lists of people or files.
    'cols' => 2,
])

{{-- One block of a record in a drawer: an overline, then its contents. --}}
<section class="flex flex-col gap-4">
    <h3 class="t-overline border-b border-line-soft pb-2 text-copper-text">{{ $title }}</h3>
    @if ((int) $cols === 1)
        <div class="flex flex-col gap-3">{{ $slot }}</div>
    @else
        <dl class="grid grid-cols-1 gap-x-6 gap-y-4 sm:grid-cols-2">{{ $slot }}</dl>
    @endif
</section>

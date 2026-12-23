@props(['title', 'note' => null, 'columns' => 2])

@php
    $grid = [
        1 => 'sm:grid-cols-1',
        2 => 'sm:grid-cols-2',
        3 => 'sm:grid-cols-2 xl:grid-cols-3',
    ][$columns] ?? 'sm:grid-cols-2';
@endphp

{{-- Section rhythm from the reference: heading, thin rule, content. --}}
<section {{ $attributes->merge(['class' => 'flex flex-col gap-6']) }}>
    <div class="flex flex-col gap-2 border-b border-line pb-4">
        <h3 class="t-title text-xl capitalize">{{ $title }}</h3>
        @if ($note)
            <p class="text-sm leading-6 text-ink-muted">{{ $note }}</p>
        @endif
    </div>

    <div class="grid grid-cols-1 gap-x-8 gap-y-7 {{ $grid }}">
        {{ $slot }}
    </div>
</section>

@props([
    // How many rows were left out - said on the button.
    'count' => 0,
    'size' => 'md',
    // A link to the file instead of a wire:click (Students, Staff: a signed route).
    'href' => null,
])

{{-- The "rows not imported" workbook of a sheet import (NotImported, owner
     2026-11-13): the same button, in the same words, on every import page.
     The file has the sheet's own columns and a "Why not imported" column, to
     fix and upload again. Pass wire:click / wire:target, or href. --}}
<x-button variant="copper" :size="$size" :href="$href" data-not-imported {{ $attributes->merge($href === null ? ['wire:loading.attr' => 'disabled'] : []) }}>
    {{ trans_choice('{1}Download 1 row not imported (Excel)|[2,*]Download :count rows not imported (Excel)', (int) $count, ['count' => number_format((int) $count)]) }}
</x-button>

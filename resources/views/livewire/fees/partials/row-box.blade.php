{{--
    One of a fee line's own boxes on Collect fees - Concession, Fine or Pay
    now - worked like marks entry (owner, 2026-11-17): ↓ and ↑ go to the
    same box on the next or the line before, Tab across.
    Concession and Pay now (on a ticked line): leaving Pay now with something
    in it, or Enter in either, opens the confirm box for this line.
    Fine (any line with a late fee owed): holds the late fee; lowering it and
    leaving, or Enter, asks to waive the difference. Nothing is saved before
    the yes.

    $box   rowConcessions | rowFines | rowAmounts
    $id    the bill line
    $label what the box is, beside it
    $aria  the box's name for a screen reader
    $dusk  hook for browser tests
--}}
<label class="mt-2 flex items-center justify-end gap-2">
    <span class="text-sm text-ink-soft">{{ $label }}</span>
    <input
        type="text"
        inputmode="decimal"
        autocomplete="off"
        wire:model="{{ $box }}.{{ $id }}"
        @if ($box === 'rowAmounts')
            wire:change="askRowCollect({{ $id }})"
        @elseif ($box === 'rowFines')
            wire:change="askFineEdit({{ $id }})"
        @endif
        data-row-box="{{ $box }}"
        x-on:keydown.enter.prevent="{{ $box === 'rowFines' ? '$wire.askFineEdit('.$id.')' : '$wire.askRowCollect('.$id.')' }}"
        x-on:keydown.arrow-down.prevent="const b = [...document.querySelectorAll('[data-row-box={{ $box }}]')]; b[b.indexOf($el) + 1]?.focus()"
        x-on:keydown.arrow-up.prevent="const b = [...document.querySelectorAll('[data-row-box={{ $box }}]')]; b[b.indexOf($el) - 1]?.focus()"
        x-on:focus="$el.select()"
        @class([
            't-num w-28 border bg-surface px-2 py-1 text-right text-body text-ink focus:border-copper focus:outline-none',
            'border-error' => $errors->has($box.'.'.$id),
            'border-line-strong' => ! $errors->has($box.'.'.$id),
        ])
        aria-label="{{ $aria }}"
        dusk="{{ $dusk }}"
    />
</label>
@error($box.'.'.$id)
    <span class="mt-1 block text-sm text-error" role="alert" dusk="{{ $dusk }}-error">{{ $message }}</span>
@enderror

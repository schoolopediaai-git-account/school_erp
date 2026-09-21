@props([
    'label',
    'value' => null,
    // Spans both columns - addresses, notes, anything that wraps.
    'wide' => false,
    // Figures and codes line up in mono.
    'mono' => false,
])

{{-- A missing value says so with a dash rather than leaving a gap that reads
     like a rendering fault. A slot wins over value, for links and chips. --}}
@php $hasSlot = $slot->hasActualContent(); @endphp
<div @class(['flex min-w-0 flex-col gap-1', 'sm:col-span-2' => $wide])>
    <dt class="t-overline text-ink-muted">{{ $label }}</dt>
    <dd @class(['text-body leading-6 break-words', 't-num text-sm' => $mono, 'text-ink' => $hasSlot || filled($value), 'text-line-strong' => ! $hasSlot && blank($value)])>
        @if ($hasSlot)
            {{ $slot }}
        @else
            {{ filled($value) ? $value : '—' }}
        @endif
    </dd>
</div>

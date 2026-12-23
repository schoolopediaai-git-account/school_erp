@props([
    'subject' => null,
    // Takes the colour around it: on a filled chip.
    'plain' => false,
])

{{-- The subject's short code and what it is examined as, on its own line right under its
     name wherever a subject shows (owner, 2026-12-03): "ENG · Theory". --}}
@if ($subject)
    <span data-subject-tag {{ $attributes->merge(['class' => 'block font-mono text-sm font-normal tracking-[0.06em] normal-case '.($plain ? '' : 'text-ink-muted')]) }}>{{ $subject->tag() }}</span>
@endif

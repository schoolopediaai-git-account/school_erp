@props([
    // Whether the student left without a TC (students.status or this
    // session's enrollment status is LWTC). Lists pass a plain flag.
    'lwtc' => false,
])

{{--
    The LWTC mark beside a student's name, next to x-rte-badge - the same
    colours as the LWTC status on Students (owner, 2026-11-13). The word is
    always there; the colour only backs it up.
--}}
@if ($lwtc)
    <span data-lwtc {{ $attributes->merge(['class' => 't-overline inline-block bg-error-fill px-2 py-0.5 align-middle text-error']) }} title="{{ __('Left without a TC') }}">{{ __('LWTC') }}</span>
@endif

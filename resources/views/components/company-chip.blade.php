@props([
    // The accounts company's short name (FeeCompanyService::chipFor). Null
    // while the school has a single company: nothing is shown.
    'name' => null,
])

{{--
    Which school (accounts company) a student's fees go to - beside the
    student on Collect fees and LWTC (multi-company plan §4.3). Never the
    board: the company's own short name.
--}}
@if (filled($name))
    <span data-company-chip {{ $attributes->merge(['class' => 't-overline inline-block border border-line-strong bg-surface-sunk px-2 py-0.5 align-middle text-ink-soft']) }} title="{{ __('Fees go to the books of :name', ['name' => $name]) }}">{{ $name }}</span>
@endif

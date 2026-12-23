@props(['label'])

{{-- Delete as a square red button with a bin - the same on every fee list.
     The words are for a screen reader and the hover hint. --}}
<button type="button" title="{{ __('Delete') }}" aria-label="{{ $label }}"
    {{ $attributes->merge(['class' => 'u-btn u-btn-light inline-grid h-9 w-9 shrink-0 cursor-pointer place-items-center border border-error bg-transparent align-middle text-error hover:bg-error-fill']) }}>
    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.4" class="h-4 w-4" aria-hidden="true"><path d="M2.5 4.5h11M6 4.5V2.5h4v2M4 4.5l.6 9h6.8l.6-9M6.7 7v4M9.3 7v4" /></svg>
</button>

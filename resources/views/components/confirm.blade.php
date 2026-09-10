@props([
    'title',
    'body',
    'confirm',
    'action',
    'cancel',
    'variant' => 'danger',
])

{{-- A confirmation names the consequence. "Are you sure?" is not a question. --}}
<div class="fixed inset-0 z-50 flex items-end justify-center p-4 sm:items-center" style="background-color: var(--overlay-scrim);">
    <div class="w-full max-w-md border border-line-strong bg-surface-raised p-6" role="alertdialog" aria-modal="true">
        <h2 class="t-title text-xl">{{ $title }}</h2>

        <p class="mt-4 text-[15px] leading-6 text-ink-soft">{{ $body }}</p>

        {{ $slot }}

        <div class="mt-6 flex flex-col gap-3 sm:flex-row sm:justify-end">
            <x-button variant="ghost" wire:click="{{ $cancel }}">{{ __('Cancel') }}</x-button>
            <x-button :variant="$variant" wire:click="{{ $action }}" wire:loading.attr="disabled">{{ $confirm }}</x-button>
        </div>
    </div>
</div>

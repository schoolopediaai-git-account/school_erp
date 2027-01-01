@props([
    'title',
    'body',
    'confirm' => null,
    'action' => null,
    'cancel',
    'variant' => 'danger',
    // In the middle of the window on every screen, not at the foot on a phone.
    'center' => false,
    // An Alpine expression: the confirm button stays off until it is true,
    // e.g. until a required reason is typed.
    'ready' => null,
    // Wider, for a box that also asks for a few fields.
    'wide' => false,
    // A wizard's previous step: the action that goes back to it ("Back").
    'back' => null,
])

{{-- A confirmation names the consequence. "Are you sure?" is not a question.
     With no action it is an alert: it says what is wrong, and Cancel closes it.
     A box taller than the window scrolls (the auto margins keep its top in reach). --}}
<div class="fixed inset-0 z-50 flex justify-center overflow-y-auto p-4" style="background-color: var(--overlay-scrim);">
    <div @class(['w-full border border-line-strong bg-surface-raised p-6', 'max-w-2xl' => $wide, 'max-w-md' => ! $wide, 'my-auto' => $center, 'mt-auto sm:my-auto' => ! $center]) role="alertdialog" aria-modal="true" {{ $attributes->only('dusk') }}>
        <h2 class="t-title text-xl">{{ $title }}</h2>

        <p class="mt-4 text-body leading-6 text-ink-soft">{{ $body }}</p>

        {{ $slot }}

        <div class="mt-6 flex flex-col gap-3 sm:flex-row sm:justify-end">
            <x-button variant="ghost" wire:click="{{ $cancel }}">{{ __('Cancel') }}</x-button>
            @if ($back)
                <x-button variant="secondary" wire:click="{{ $back }}" dusk="confirm-back">{{ __('Back') }}</x-button>
            @endif
            @if ($action)
                @if ($ready)
                    <x-button :variant="$variant" wire:click="{{ $action }}" wire:loading.attr="disabled" x-bind:disabled="!({{ $ready }})" dusk="confirm-yes">{{ $confirm }}</x-button>
                @else
                    <x-button :variant="$variant" wire:click="{{ $action }}" wire:loading.attr="disabled">{{ $confirm }}</x-button>
                @endif
            @endif
        </div>
    </div>
</div>

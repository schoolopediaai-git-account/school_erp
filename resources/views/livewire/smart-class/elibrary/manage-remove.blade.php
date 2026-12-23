{{--
 | The Remove part of an Edit drawer's footer on Manage E-library: a red
 | button of its own (a soft delete, asked in the app's own box), or - while
 | something is still under the row - a line saying what to remove first.
 | Nothing while adding.
 |
 | $method    Livewire method that removes (id)
 | $question  what the confirm box asks
--}}
@if ($editingId)
    @if ($removeNote)
        <p class="t-num w-full text-sm text-ink-muted sm:ml-auto sm:w-auto sm:max-w-md sm:self-center" dusk="remove-note">{{ $removeNote }}</p>
    @else
        <x-button variant="ghost-danger" class="sm:ml-auto" wire:click="{{ $method }}({{ $editingId }})"
            wire:confirm="{{ $question }}" data-confirm-danger data-confirm-label="{{ __('Remove') }}"
            dusk="remove-row">{{ __('Remove') }}</x-button>
    @endif
@endif

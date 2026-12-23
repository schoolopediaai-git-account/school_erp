{{--
 | "Remove" on a line of previous year fees - red and on its own, only while
 | nothing is paid on it, and only for fees.previous_dues. It asks first, with
 | a reason (previous-dues.blade.php). Needs $line and $previous.
--}}
@php $prev = $previous['lines'][(int) $line['demand']->id] ?? null; @endphp
@if ($prev !== null && $previous['can'] && $line['paid'] <= 0.004 && bccomp((string) $prev['paid'], '0', 2) <= 0)
    <span class="mt-2 block">
        <x-button size="sm" variant="ghost-danger" wire:click="askRemovePreviousDues({{ (int) $line['demand']->id }})" wire:loading.attr="disabled" wire:target="askRemovePreviousDues({{ (int) $line['demand']->id }})" dusk="remove-previous-dues-{{ $line['demand']->id }}">{{ __('Remove') }}</x-button>
    </span>
@endif

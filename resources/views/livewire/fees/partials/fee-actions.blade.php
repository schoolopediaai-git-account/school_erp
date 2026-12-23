{{--
 | The student's extra fee actions on the Collect fees side panel, in one row
 | (owner 2026-11-16): Pay monthly, Previous year fees and Transport fees.
 | Above the buttons, one line for each thing already done - months paid
 | monthly, previous year lines, transport fees - with its own undo.
 |
 | Needs $split (SplitsInstalments), $previous (AddsPreviousYearDues),
 | $transport (AssignsTransportFees) and $student.
--}}
@php
    use App\Support\Fees\Money;

    $canSplit = $split['can'] && $split['options'] !== [];
    $canPrev = $previous['can'];
    // One transport line a year: the button goes once it is added.
    $canTransport = $transport['can'] && $transport['lines'] === [];
    $hasNotes = $split['active'] !== [] || $previous['lines'] !== [] || $transport['lines'] !== [];
@endphp

@if ($canSplit || $canPrev || $canTransport || $hasNotes)
    <div class="flex flex-col gap-3 border-l-[3px] border-l-copper bg-surface-alt px-5 py-3" dusk="fee-actions">
        @if ($hasNotes)
            <div class="flex flex-col gap-2" dusk="fee-actions-notes">
                @foreach ($split['active'] as $row)
                    <div class="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between" wire:key="split-{{ $row['split']->id }}" dusk="split-card">
                        <p class="text-body text-ink">{{ __('Paid monthly from instalment :n · :count monthly bills · :amount', ['n' => $row['split']->from_seq, 'count' => count($row['months']), 'amount' => Money::rupees($row['total'])]) }}</p>
                        @if ($row['undoable'])
                            <button type="button" wire:click="askUndoSplit({{ $row['split']->id }})" class="t-label self-start text-sm text-copper-text underline decoration-1 underline-offset-4 hover:text-copper-deep" dusk="undo-split-{{ $row['split']->id }}">{{ __('Undo monthly') }}</button>
                        @endif
                    </div>
                @endforeach

                @foreach ($transport['lines'] as $row)
                    <div class="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between" wire:key="transport-{{ $row['id'] }}" dusk="transport-row-{{ $row['id'] }}">
                        <p class="text-body text-ink">
                            {{ __('Transport fees · :amount', ['amount' => Money::rupees($row['amount'])]) }}
                            <span class="text-sm text-ink-soft">
                                @if ($row['detail'] !== '') · {{ $row['detail'] }} @endif
                                @if ($row['paid'] > 0.004) · {{ __(':amount paid', ['amount' => Money::rupees($row['paid'])]) }} @endif
                            </span>
                        </p>
                        @if ($transport['canRemove'] && $row['paid'] <= 0.004)
                            <button type="button" wire:click="askRemoveTransport({{ $row['id'] }})" class="t-label self-start text-sm text-error underline decoration-1 underline-offset-4" dusk="remove-transport-{{ $row['id'] }}">{{ __('Remove') }}</button>
                        @endif
                    </div>
                @endforeach

                @if ($previous['lines'] !== [])
                    <p class="text-sm text-ink-soft" dusk="previous-dues-strip">
                        {{ trans_choice('{1}1 previous year line is in the fees below.|[2,*]:count previous year lines are in the fees below.', count($previous['lines']), ['count' => count($previous['lines'])]) }}
                    </p>
                @endif
            </div>
        @endif

        @if ($canSplit || $canPrev || $canTransport)
            <div class="flex flex-wrap items-center gap-3" dusk="fee-actions-buttons">
                @if ($canSplit)
                    <x-button size="sm" variant="copper" wire:click="openSplit" wire:loading.attr="disabled" wire:target="openSplit" dusk="open-split" data-guide="pay-monthly"
                        :title="__('A parent who cannot pay a quarter at once can pay it month by month.')">
                        {{ __('Pay monthly') }}
                    </x-button>
                @endif
                @if ($canPrev)
                    <x-button size="sm" variant="copper" wire:click="openPreviousDues" wire:loading.attr="disabled" wire:target="openPreviousDues" dusk="open-previous-dues" data-guide="previous-dues"
                        :title="__('Fees left unpaid from an earlier year can be added here and paid now, or later.')">
                        {{ __('Previous year fees') }}
                    </x-button>
                @endif
                @if ($canTransport)
                    <x-button size="sm" variant="copper" wire:click="openTransport" wire:loading.attr="disabled" wire:target="openTransport" dusk="open-transport" data-guide="transport-fees"
                        :title="__('Give this student a transport fee at their own amount.')">
                        {{ __('Transport fees') }}
                    </x-button>
                @endif
            </div>
        @endif
    </div>
@endif

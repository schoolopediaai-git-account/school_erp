{{--
 | "Previous year fees" on the Collect fees side panel (owner 2026-10-24),
 | through the AddsPreviousYearDues trait. Its button sits with the other
 | student actions in partials/fee-actions; $part 'drawer' is the drawer
 | that adds the line, and the confirm that removes it.
 |
 | The line itself shows in the fee tables as "Previous year pending fees
 | (2025-26)" and is paid through the normal Collect. Needs $previous
 | (AddsPreviousYearDues::previousDuesView) and $student.
--}}
@php use App\Support\Fees\Money; @endphp

@if (($part ?? '') === 'drawer' && isset($previous) && $previous['can'])
    @if ($prevOpen)
        @php
            $hint = $prevSuggestion;
            $owedThere = $hint !== null && bccomp($hint['amount'], '0', 2) > 0;
        @endphp
        <x-drawer wire:key="previous-dues-drawer" close="closePreviousDues" :label="__('Previous year pending fees')">
            <x-slot:header>
                <div>
                    <p class="t-overline text-ink-muted">{{ $student->fullName() }}</p>
                    <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Previous year pending fees') }}</h2>
                    <p class="pt-2 text-sm text-ink-soft">{{ __('Fees this student did not pay in an earlier year. They are added to this year\'s fees as one line, and can be paid now or later.') }}</p>
                </div>
            </x-slot:header>

            <div class="flex flex-col gap-6">
                @if ($owedThere)
                    <div class="flex flex-col gap-3 border-l-[3px] border-l-copper bg-surface-tint px-5 py-4" dusk="previous-dues-suggestion">
                        <p class="text-lead text-ink">
                            {{ __(':year: :amount still owed', ['year' => $hint['session_name'], 'amount' => Money::rupees((float) $hint['amount'])]) }}
                        </p>
                        <x-form.checkbox
                            name="prevCarry"
                            wire:model.live="prevCarry"
                            :label="__('Bring this forward')"
                            :helper="__('The :year fees are marked as brought forward, so they are not counted twice.', ['year' => $hint['session_name']])"
                            dusk="previous-dues-carry"
                        />
                        @unless ($prevCarry)
                            <p class="text-sm text-warning" dusk="previous-dues-twice">
                                {{ __('Not ticked: the :year fees stay owed in :year too. Untick only if this amount is for something else.', ['year' => $hint['session_name']]) }}
                            </p>
                        @endunless
                    </div>
                @elseif ($hint !== null && $hint['session_name'] !== null)
                    <p class="border-l-[3px] border-l-line-strong bg-surface-alt px-5 py-3 text-sm text-ink-soft" dusk="previous-dues-none-owed">
                        {{ __('Nothing is owed in :year in this ERP. If fees were owed from before, type the amount and the year.', ['year' => $hint['session_name']]) }}
                    </p>
                @else
                    <p class="border-l-[3px] border-l-line-strong bg-surface-alt px-5 py-3 text-sm text-ink-soft" dusk="previous-dues-no-session">
                        {{ __('There is no earlier year in this ERP. Type the amount still owed and the year it is for.') }}
                    </p>
                @endif

                <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                    <x-form.field
                        name="prevAmount"
                        type="number"
                        step="0.01"
                        min="0"
                        :label="__('Amount (₹)')"
                        :helper="$owedThere && $prevCarry ? __('Filled in from :year. You can change it.', ['year' => $hint['session_name']]) : __('How much is still owed from that year.')"
                        wire:model="prevAmount"
                        required
                        dusk="previous-dues-amount"
                    />
                    <x-form.field
                        name="prevYear"
                        :label="__('Year it is for')"
                        :helper="__('Like 2025-26. It shows on the fee line and the receipt.')"
                        wire:model="prevYear"
                        required
                        dusk="previous-dues-year"
                    />
                    <div class="md:col-span-2">
                        <x-form.field
                            name="prevNote"
                            :label="__('Note')"
                            :helper="__('Optional. Anything to remember about it.')"
                            wire:model="prevNote"
                            dusk="previous-dues-note"
                        />
                    </div>
                </div>
            </div>

            <x-slot:footer>
                <x-button wire:click="savePreviousDues" wire:loading.attr="disabled" wire:target="savePreviousDues" dusk="save-previous-dues">
                    <span wire:loading.remove wire:target="savePreviousDues">{{ __('Add to fees') }}</span>
                    <span wire:loading wire:target="savePreviousDues">{{ __('Adding…') }}</span>
                </x-button>
                <x-button variant="ghost" wire:click="closePreviousDues">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif

    @if ($previous['removing'])
        @php
            $gone = $previous['removing'];
            $words = ['amount' => Money::rupees((float) $gone['amount']), 'year' => $gone['for_year'], 'carried' => Money::rupees((float) ($gone['carried'] ?? 0))];
            // Says the old year owes again only when something was brought from it.
            $goneBody = (float) ($gone['carried'] ?? 0) > 0.004
                ? __(':amount for :year comes off this student\'s fees. The :carried brought forward from :year is owed there again.', $words)
                : __(':amount for :year comes off this student\'s fees.', $words);
        @endphp
        <x-confirm
            :title="__('Remove previous year pending fees?')"
            :body="$goneBody"
            :confirm="__('Remove')"
            action="confirmRemovePreviousDues"
            cancel="cancelRemovePreviousDues"
        >
            <div class="mt-4">
                <x-form.field name="prevRemoveReason" :label="__('Reason')" wire:model="prevRemoveReason" required dusk="previous-dues-remove-reason" />
            </div>
        </x-confirm>
    @endif
@endif

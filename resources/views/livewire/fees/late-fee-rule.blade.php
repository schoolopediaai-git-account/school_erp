{{--
 | Fee setup → Settings → Late fee. The school's one late fee rule, then
 | every due date of the session with the day its late fee would start - read only, following the days typed above before they are
 | saved, so the clerk sees what a change means.
--}}
@php
    use App\Support\Fees\FeeRules;
    use App\Support\Fees\Money;

    $fineMode = $fine['mode'];
    $charges = $fineMode !== FeeRules::FINE_NONE && $fineMode !== '';
    $exampleFee = 6000.0;
    $exampleDays = 20;
@endphp
<div class="flex flex-col gap-10" dusk="late-fee-tab">
    {{-- Both buttons go through every student, so the page is covered while
         they run: what is happening, and how many students are done. --}}
    <x-busy-overlay
        :targets="[
            'applyFines' => __('Working out late fees…'),
            'removeFines' => __('Removing unpaid late fees…'),
        ]"
    />
    <p class="text-body leading-7 text-ink-soft" data-guide="late-intro" dusk="fine-intro">
        {{ __('A late fee is added when an instalment is not paid by its due date plus the days set here. It is worked out on the unpaid fee only, with one rule for every class. Collect fees uses a change at once; press Work out late fees now to update the other pages. Late fees already on receipts do not change.') }}
    </p>

    <x-fieldset
        :title="__('How much is the late fee?')"
        :note="__('Pick how it is worked out, when it starts and how much it is, then press Save late fee.')"
        :columns="1"
    >
        <fieldset @disabled(! $canEdit) class="contents">
            <div class="grid grid-cols-1 gap-x-8 gap-y-7 sm:grid-cols-2 lg:grid-cols-4 lg:items-start">
                <div data-guide="late-how">
                    <x-form.select name="fine.mode" :label="__('Late fee')" :options="\App\Livewire\Fees\LateFeeRule::fineModes()" wire:model.live="fine.mode" dusk="fine-mode" required />
                </div>
                @if ($charges)
                    <x-form.field
                        name="fine.grace_days" type="number" min="0" max="180"
                        :label="__('Starts after (days)')"
                        :helper="__('Days past the due date. 0 - from the next day.')"
                        wire:model.live.debounce.400ms="fine.grace_days"
                        dusk="fine-grace"
                        required
                    />
                    {{-- Only instalments due on or after it take a late fee (owner, 2026-11-25). --}}
                    <x-form.date
                        name="fine.applies_from"
                        :value="$fine['applies_from']"
                        :label="__('From date')"
                        :helper="__('Only instalments due on or after this date get a late fee. Blank - every instalment.')"
                        wire:model="fine.applies_from"
                        dusk="fine-applies-from"
                    />
                @endif
                @if (in_array($fineMode, [FeeRules::FINE_FLAT, FeeRules::FINE_PER_DAY], true))
                    <x-form.money
                        name="fine.amount"
                        :label="$fineMode === FeeRules::FINE_FLAT ? __('Amount') : __('For each day late')"
                        :suffix="$fineMode === FeeRules::FINE_FLAT ? __('once') : __('/ day')"
                        wire:model.live.debounce.400ms="fine.amount"
                        dusk="fine-amount"
                    />
                @elseif ($fineMode === FeeRules::FINE_PER_MONTH_STEP)
                    <x-form.money
                        name="fine.amount"
                        :label="__('Added each month')"
                        :suffix="__('/ month')"
                        :helper="__('1st month this much, 2nd month twice, 3rd month three times.')"
                        wire:model.live.debounce.400ms="fine.amount"
                        dusk="fine-amount"
                    />
                    <x-form.field
                        name="fine.max_months" type="number" min="1" max="24"
                        :label="__('Grows for (months)')"
                        :helper="__('After this many months the late fee stops growing. Blank - no limit.')"
                        wire:model.live.debounce.400ms="fine.max_months"
                        dusk="fine-max-months"
                    />
                @elseif ($fineMode === FeeRules::FINE_PERCENT_PER_MONTH)
                    <x-form.field
                        name="fine.percent" type="number" step="0.01" min="0" max="100"
                        :label="__('% of unpaid fee, each month')"
                        wire:model.live.debounce.400ms="fine.percent"
                        dusk="fine-percent"
                    />
                @endif
                @if ($charges)
                    <x-form.field
                        name="fine.cap_percent" type="number" step="0.01" min="0" max="100"
                        :label="__('Cap (% of instalment)')"
                        :helper="__('Blank - no cap.')"
                        wire:model.live.debounce.400ms="fine.cap_percent"
                        dusk="fine-cap"
                    />
                @endif
            </div>
            @if ($charges)
                {{-- One-time fees (registration, admission) are never late unless ticked. --}}
                <x-form.checkbox
                    name="fine.one_time"
                    :label="__('Add the late fee to one-time fees too (registration, admission)')"
                    :helper="__('Not ticked - a fee charged once is never late and never takes a late fee.')"
                    wire:model.live="fine.one_time"
                    dusk="fine-one-time"
                />
            @endif
            @if ($fineMode === FeeRules::FINE_PER_MONTH_STEP)
                {{-- The late fee month by month, so the clerk sees where it stops. --}}
                <div class="flex flex-wrap gap-x-6 gap-y-1 text-sm text-ink-soft" dusk="fine-month-steps">
                    @foreach ($this->monthSteps() as $step)
                        <span class="t-num">{{ __('Month :n: :fine', ['n' => $step['month'], 'fine' => Money::rupees($step['fine'])]) }}</span>
                    @endforeach
                    @if ($this->maxMonthsShown() !== null)
                        <span class="text-ink-muted">{{ __('then it stays the same') }}</span>
                    @else
                        <span class="text-ink-muted">{{ __('and so on') }}</span>
                    @endif
                </div>
            @endif
            @if ($charges)
                <p class="t-num text-sm text-ink-muted" data-guide="late-example" dusk="fine-example">
                    {{ __('For example, an instalment of :fee paid :days days after its due date: :fine late fee.', [
                        'fee' => Money::rupees($exampleFee),
                        'days' => $exampleDays + (int) ($fine['grace_days'] ?: 0),
                        'fine' => Money::rupees($this->fineExample($exampleFee, $exampleDays)),
                    ]) }}
                </p>
            @endif
            @if ($canEdit)
                <div data-guide="late-save" class="w-fit">
                    <x-button wire:click="saveFineRule" wire:loading.attr="disabled" wire:target="saveFineRule" dusk="save-fine">
                        <span wire:loading.remove wire:target="saveFineRule">{{ __('Save late fee') }}</span>
                        <span wire:loading wire:target="saveFineRule">{{ __('Saving…') }}</span>
                    </x-button>
                </div>
            @else
                <p class="text-sm text-ink-muted" dusk="fine-read-only">{{ __('You can see the late fee; changing it needs the Edit permission on Fee setup.') }}</p>
            @endif
        </fieldset>
    </x-fieldset>

    {{-- Late fees already on the bills: take the unpaid ones off, or add them
         all by the rule at once (also for a school starting mid-session). --}}
    <x-fieldset
        :title="__('Late fees on the bills')"
        :note="__('Remove takes off all unpaid late fees and stops new ones. Work out adds late fees to every late student.')"
        :columns="1"
        data-guide="late-bills"
    >
        @if ($finesOn)
            <p class="text-body text-ink" dusk="fines-on">{{ __('Late fees are being added by the rule above.') }}</p>
        @else
            <div class="border-l-[3px] border-l-copper bg-surface-sunk px-5 py-4" dusk="fines-off">
                <p class="text-body text-ink">{{ __('Late fees are stopped.') }}</p>
                <p class="mt-1 text-sm text-ink-muted">{{ __('No late fee is added to any bill until you press Work out late fees now. A late fee already paid stays.') }}</p>
            </div>
        @endif
        @if ($canEdit)
            <div class="flex flex-col gap-3 sm:flex-row">
                <x-button variant="copper" wire:click="askApplyFines" :disabled="! $hasSession" dusk="apply-fines">{{ __('Work out late fees now') }}</x-button>
                <x-button variant="ghost-danger" wire:click="askRemoveFines" wire:loading.attr="disabled" wire:target="askRemoveFines" dusk="remove-fines">{{ __('Remove unpaid late fees') }}</x-button>
            </div>
        @endif
    </x-fieldset>

    @if ($removing !== null)
        <x-confirm
            center
            :title="__('Remove unpaid late fees?')"
            :body="$removing['lines'] === 0
                ? __('No bill has an unpaid late fee. The late fee will still be stopped until you press Work out late fees now.')
                : __(':amount of late fees comes off :students students (:lines fee lines). A late fee already paid stays on its receipt. After this no late fee is added until you press Work out late fees now.', [
                    'amount' => Money::rupees($removing['amount']),
                    'students' => number_format($removing['students']),
                    'lines' => number_format($removing['lines']),
                ])"
            :confirm="__('Remove late fees')"
            action="removeFines"
            cancel="cancelRemoveFines"
            dusk="confirm-remove-fines"
        />
    @endif

    @if ($applying)
        <x-confirm
            center
            variant="primary"
            :title="__('Work out late fees now?')"
            :body="__('Every student whose fee is late gets the late fee by the rule above - saved as it is now. It may take a minute. After this the late fee keeps being added by itself.')"
            :confirm="__('Work out late fees')"
            action="applyFines"
            cancel="cancelApplyFines"
            dusk="confirm-apply-fines"
        />
    @endif

    @if ($hasSession)
        <x-fieldset
            :title="__('When the late fee starts')"
            :note="__('Each due date, and the first day a late fee is added. Change due dates on the class fee chart.')"
            :columns="1"
            data-guide="late-dates"
        >
            @if ($calendar === [])
                <div class="border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-8" dusk="fine-calendar-empty">
                    <p class="text-body text-ink">{{ __('No due dates yet') }}</p>
                    <p class="mt-1 text-sm text-ink-muted">{{ __('Add a fee head with its instalments on the class fee chart, and its due dates show here.') }}</p>
                </div>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[36rem] border-collapse text-body" data-stack data-pin="1" dusk="fine-calendar">
                        <thead>
                            <tr class="border-b border-line bg-surface-sunk text-left">
                                <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Instalment') }}</th>
                                <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Plan') }}</th>
                                <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Due date') }}</th>
                                <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Late fee starts on') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($calendar as $i => $row)
                                <tr class="u-row border-b border-line-soft last:border-0" wire:key="fine-due-{{ $i }}">
                                    <td class="px-4 py-3 font-medium text-ink" data-cell="identity">{{ $row['name'] }}</td>
                                    <td class="px-2.5 py-3 text-ink-soft" data-label="{{ __('Plan') }}">{{ $row['plan'] }}</td>
                                    <td class="t-num px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Due date') }}">{{ $row['due_date']->format('d/m/Y') }}</td>
                                    <td class="t-num px-4 py-3 whitespace-nowrap" data-label="{{ __('Late fee starts on') }}">
                                        @if (! $charges || ($row['one_time'] && ! $fine['one_time']))
                                            {{-- A one-time fee is never late unless the tick above says so. --}}
                                            <span class="text-ink-muted" @if ($charges) dusk="fine-calendar-one-time-none" @endif>{{ __('No late fee') }}</span>
                                        @elseif ($graceShown === null)
                                            <span class="text-ink-muted">—</span>
                                        @else
                                            {{-- The first late day: the due date, the days of grace, then the next day. --}}
                                            {{ $row['due_date']->copy()->addDays($graceShown + 1)->format('d/m/Y') }}
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-fieldset>
    @endif
</div>

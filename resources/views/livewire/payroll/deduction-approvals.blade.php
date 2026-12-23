{{--
    Payroll -> Deduction approval (docs/design/payroll-module.md §5.4).

    The month's proposed cuts, one row a day, and the principal's decision on
    each. A table on a desk, a card a row on a phone (data-stack). Every
    status says itself in words as well as colour.
--}}
@php
    use App\Livewire\Payroll\DeductionApprovals;
    use App\Models\Payroll\PayrollDeduction;

    $statusLabels = DeductionApprovals::statusLabels();
    $days = fn ($d) => rtrim(rtrim(number_format((float) $d, 1), '0'), '.') ?: '0';
@endphp

<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header
        :title="__('Deduction approval')"
        :subtitle="__('Absent, half day and unpaid leave days for the month. Nothing is cut from a salary until it is approved here.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            <x-button variant="ghost" wire:click="refresh" wire:loading.attr="disabled" wire:target="refresh" :disabled="$locked" data-guide="deduction-refresh">
                <span wire:loading.remove wire:target="refresh">{{ __('Refresh proposals') }}</span>
                <span wire:loading wire:target="refresh">{{ __('Reading the register…') }}</span>
            </x-button>
            @if (! $locked && $summary[PayrollDeduction::STATUS_PENDING]['rows'] > 0)
                <x-button wire:click="$set('confirmingAll', true)" data-guide="deduction-all">{{ __('Approve all') }}</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    <x-guide id="payroll-deductions" :steps="$guide" />

    {{-- Which month, whose days, which decisions. --}}
    <section class="u-hover-shadow flex flex-col gap-4 border border-line border-t-[3px] border-t-copper bg-surface-raised p-3 sm:p-5" aria-label="{{ __('What to show') }}">
        <div class="flex flex-col gap-4 lg:flex-row lg:items-end lg:gap-6">
            <div class="flex items-center justify-between gap-2" data-guide="deduction-month">
                <x-button variant="ghost" size="sm" class="px-3" wire:click="shiftMonth(-1)" aria-label="{{ __('Previous month') }}">‹</x-button>
                <p class="t-label min-w-40 text-center text-ink">{{ $monthLabel }}</p>
                <x-button variant="ghost" size="sm" class="px-3" wire:click="shiftMonth(1)" :disabled="$isCurrentMonth" aria-label="{{ __('Next month') }}">›</x-button>
            </div>

            <div class="flex w-full flex-col gap-4 lg:flex-row lg:items-end lg:gap-6" data-guide="deduction-filters">
                <x-form.select
                    name="staffId"
                    wire:model.live="staffId"
                    :label="__('Person')"
                    :options="$people"
                    :placeholder="__('Everybody')"
                    keyed
                    class="lg:max-w-xs"
                />

                <x-form.select
                    name="status"
                    wire:model.live="status"
                    :label="__('Showing')"
                    :options="$statusOptions"
                    keyed
                    class="lg:max-w-xs"
                />
            </div>
        </div>

        {{-- The month at a glance: days by decision. --}}
        <dl class="grid grid-cols-2 gap-px border border-line-soft bg-line-soft sm:grid-cols-4" data-guide="deduction-summary">
            @foreach ($statusLabels as $code => $label)
                <div class="flex flex-col gap-1 bg-surface-raised px-4 py-3">
                    <dt class="t-overline text-ink-muted">{{ $label }}</dt>
                    <dd class="t-num text-lg text-ink">
                        {{ trans_choice('{0}0 days|{1}:days day|[2,*]:days days', (float) $summary[$code]['days'] > 1 ? 2 : ((float) $summary[$code]['days'] > 0 ? 1 : 0), ['days' => $days($summary[$code]['days'])]) }}
                    </dd>
                </div>
            @endforeach
        </dl>
    </section>

    @if ($locked)
        <div class="flex items-start gap-4 border-l-[3px] border-l-amber bg-amber-fill px-5 py-4" role="status" data-guide="deduction-locked">
            <p class="text-body leading-6 text-ink-soft">
                <span class="font-medium text-ink">{{ __('The salary for :month is approved.', ['month' => $monthLabel]) }}</span>
                {{ __('These decisions are what it was paid on, so they can no longer change.') }}
            </p>
        </div>
    @endif

    <section aria-label="{{ __('Days to decide') }}" wire:loading.class="opacity-60" wire:target="staffId,status,shiftMonth,refresh,gotoPage,nextPage,previousPage">
        @if ($rows->isEmpty())
            <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
                <p class="t-overline text-ink-muted">{{ __('Nothing here') }}</p>
                <p class="max-w-xl text-lead leading-7 text-ink-soft">
                    @if ($status === PayrollDeduction::STATUS_PENDING)
                        {{ __('No days are waiting on a decision for :month. If attendance or leave changed, refresh the proposals to read the register again.', ['month' => $monthLabel]) }}
                    @else
                        {{ __('No days match these filters for :month.', ['month' => $monthLabel]) }}
                    @endif
                </p>
                @unless ($locked)
                    <x-button size="sm" variant="ghost" wire:click="refresh" wire:loading.attr="disabled" wire:target="refresh">{{ __('Refresh proposals') }}</x-button>
                @endunless
            </div>
        @else
            <div class="overflow-x-auto border border-line bg-surface-raised">
                <table class="w-full min-w-208 border-collapse text-body" data-stack data-pin>
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Staff') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Day') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Why') }}</th>
                            <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Est. amount') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Decision') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr wire:key="deduction-{{ $row->id }}" class="u-row border-b border-line-soft align-top last:border-0">
                                <td class="px-4 py-4" data-cell="identity">
                                    <span class="block font-medium text-ink">{{ $row->staff?->fullName() }}</span>
                                    <span class="t-num block text-sm text-ink-muted">{{ $row->staff?->employee_code }}</span>
                                </td>
                                <td class="t-num px-4 py-4 whitespace-nowrap text-ink" data-label="{{ __('Day') }}">
                                    {{ $row->date->format('d/m/Y') }}
                                    <span class="block text-sm text-ink-muted">{{ $row->date->translatedFormat('l') }}</span>
                                </td>
                                <td class="px-4 py-4" data-label="{{ __('Why') }}">
                                    <span class="block text-ink">{{ $reasonLabels[$row->reason] ?? $row->reason }}</span>
                                    <span class="block text-sm text-ink-muted">
                                        {{ (float) $row->days < 1 ? __('Half a day') : __('One day') }}
                                    </span>
                                </td>
                                <td class="t-num px-4 py-4 text-right whitespace-nowrap text-ink" data-label="{{ __('Est. amount') }}">
                                    {{ DeductionApprovals::rupees($estimates[$row->id] ?? null) }}
                                    @if (($estimates[$row->id] ?? null) === null)
                                        <span class="block text-sm text-ink-muted">{{ __('No salary set') }}</span>
                                    @endif
                                </td>
                                <td class="px-4 py-4" data-cell="actions" data-label="{{ __('Decision') }}">
                                    <div class="flex flex-col gap-2">
                                        <span @class([
                                            't-label w-fit px-2 py-1',
                                            'bg-warning-fill text-warning' => $row->status === PayrollDeduction::STATUS_PENDING,
                                            'bg-error-fill text-error' => $row->status === PayrollDeduction::STATUS_DEDUCT,
                                            'bg-success-fill text-success' => $row->status === PayrollDeduction::STATUS_WAIVE,
                                            'bg-surface-sunk text-ink-soft' => $row->status === PayrollDeduction::STATUS_CONVERT,
                                        ])>
                                            {{ ($statusLabels[$row->status] ?? $row->status).($row->status === PayrollDeduction::STATUS_CONVERT && $row->leaveType ? ' · '.$row->leaveType->name : '') }}
                                        </span>

                                        @if (! $locked && $row->status !== PayrollDeduction::STATUS_CONVERT)
                                            <div class="flex flex-wrap gap-2" role="group" aria-label="{{ __('Decide :date', ['date' => $row->date->format('d/m/Y')]) }}" @if ($loop->first) data-guide="deduction-decide" @endif>
                                                <x-button size="sm" variant="ghost" :active="$row->status === PayrollDeduction::STATUS_DEDUCT" wire:click="cut({{ $row->id }})" wire:loading.attr="disabled" wire:target="cut({{ $row->id }})">✔ {{ __('Cut') }}</x-button>
                                                <x-button size="sm" variant="ghost" :active="$row->status === PayrollDeduction::STATUS_WAIVE" wire:click="startWaive({{ $row->id }})">✘ {{ __('Forgive') }}</x-button>
                                                @if (in_array($row->reason, \App\Services\Payroll\PayrollDeductionService::CONVERTIBLE, true))
                                                    <x-button size="sm" variant="ghost" wire:click="startConvert({{ $row->id }})">⇄ {{ __('Make it leave') }}</x-button>
                                                @endif
                                            </div>
                                        @endif

                                        @if ($row->decided_at)
                                            <p class="text-sm text-ink-muted">
                                                {{ __('By :who on :when', ['who' => $row->decider?->name ?? __('the office'), 'when' => $row->decided_at->format('d/m/Y')]) }}
                                                @if ($row->decision_note) — <span class="text-ink-soft">{{ $row->decision_note }}</span>@endif
                                            </p>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($rows->hasPages())
                <div class="mt-6 border-t border-line-soft pt-5">{{ $rows->links() }}</div>
            @endif
        @endif
    </section>

    {{-- Forgive: the reason is required and stays on the record. --}}
    @if ($waiving)
        <x-confirm
            :title="__('Forgive this day?')"
            :body="__(':name, :reason on :date — :amount will not be cut.', [
                'name' => $waiving->staff?->fullName(),
                'reason' => mb_strtolower($reasonLabels[$waiving->reason] ?? $waiving->reason),
                'date' => $waiving->date->format('d/m/Y'),
                'amount' => $waivingAmount !== null ? __('about :amount', ['amount' => DeductionApprovals::rupees($waivingAmount)]) : __('nothing'),
            ])"
            :confirm="__('Forgive')"
            action="waive"
            cancel="closeDialogs"
            variant="primary"
        >
            <div class="mt-5">
                <x-form.textarea name="waiveNote" wire:model="waiveNote" :label="__('Why')" rows="2" required :helper="__('For example: unwell, application given later.')" />
            </div>
        </x-confirm>
    @endif

    {{-- Make it leave: a paid kind with the balance to cover it. --}}
    @if ($converting)
        <x-confirm
            :title="__('Count this day as leave?')"
            :body="__('An approved leave is made for :name on :date, and their balance of that leave goes down. Nothing is cut.', [
                'name' => $converting->staff?->fullName(),
                'date' => $converting->date->format('d/m/Y').((float) $converting->days < 1 ? ' ('.__('half day').')' : ''),
            ])"
            :confirm="__('Make it leave')"
            action="convert"
            cancel="closeDialogs"
            variant="primary"
        >
            <div class="mt-5">
                @if ($leaveOptions === [])
                    <p class="text-body text-warning">{{ __('There is no paid kind of leave to count it as. Add one on the Leave screen.') }}</p>
                @else
                    <x-form.select name="convertTypeId" wire:model="convertTypeId" :label="__('Kind of leave')" :options="$leaveOptions" :placeholder="__('Choose')" keyed required />
                @endif
            </div>
        </x-confirm>
    @endif

    @if ($confirmingAll)
        <x-confirm
            :title="__('Cut every waiting day?')"
            :body="trans_choice('{0}Nothing is waiting.|{1}1 waiting day in :month will be cut from the salary:amount.|[2,*]:count waiting days in :month will be cut from salaries:amount.', $pending->count(), [
                'count' => $pending->count(),
                'month' => $monthLabel,
                'amount' => $pendingAmount !== null ? ' — '.__('about :amount', ['amount' => DeductionApprovals::rupees($pendingAmount)]) : '',
            ])"
            :confirm="__('Cut all')"
            action="approveAll"
            cancel="closeDialogs"
            variant="primary"
        />
    @endif
</div>

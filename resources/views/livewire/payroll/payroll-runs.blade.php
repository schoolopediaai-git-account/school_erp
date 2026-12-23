{{--
 | Payroll -> Salary sheets (M16-04, docs/design/payroll-module.md §3, §16.3).
 | The month to prepare (what stands in its way, and the button that builds
 | it) above every month's sheet, newest first.
--}}
@php
    use App\Models\Payroll\PayrollRun;
    use App\Support\Fees\Money;

    $rupees = fn ($v) => Money::rupees((float) $v);
    $days = fn ($v) => rtrim(rtrim(number_format((float) $v, 1, '.', ''), '0'), '.');

    // Status colour always travels with its word.
    $badge = [
        PayrollRun::STATUS_DRAFT => 'bg-warning-fill text-warning',
        PayrollRun::STATUS_APPROVED => 'bg-surface-tint text-copper-text',
        PayrollRun::STATUS_PAID => 'bg-success-fill text-success',
        PayrollRun::STATUS_REVERSED => 'bg-surface-sunk text-ink-muted',
    ];
    $statusLabel = [
        PayrollRun::STATUS_DRAFT => __('Draft'),
        PayrollRun::STATUS_APPROVED => __('Approved'),
        PayrollRun::STATUS_PAID => __('Paid'),
        PayrollRun::STATUS_REVERSED => __('Reversed'),
    ];

    $pendingDays = (float) $warnings['pending_days'];
    $without = $warnings['without_structure'];
@endphp

<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Salary sheets')"
        :subtitle="__('Each month’s salary sheet: build it, check it, have it approved, pay it. Payslips and the accounts entry follow from the sheet.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-guide id="payroll-sheets" :steps="$guide" />

    {{-- The month to prepare --}}
    <x-card :title="__('Prepare a month')" tone="raised" accent="copper" :lift="false" data-guide="prepare">
        <div class="flex flex-col gap-6">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-end">
                <div class="w-full sm:max-w-xs" data-guide="month">
                    <x-form.select name="month" :label="__('Month')" :options="$months" :keyed="true" wire:model.live="month" />
                </div>

                <div class="flex flex-wrap gap-3">
                    @if ($live !== null)
                        <x-button variant="ghost" :href="route('payroll.run', $live)" wire:navigate data-guide="open-sheet">{{ __('Open the :month sheet', ['month' => $monthLabel]) }}</x-button>
                    @endif

                    @if ($canPrepare && $live === null)
                        <x-button wire:click="generate" wire:loading.attr="disabled" wire:target="generate" data-guide="generate">
                            <span wire:loading.remove wire:target="generate">{{ __('Generate :month', ['month' => $monthLabel]) }}</span>
                            <span wire:loading wire:target="generate">{{ __('Working it out…') }}</span>
                        </x-button>
                    @elseif ($canPrepare && $live->isDraft())
                        <x-button
                            variant="copper"
                            data-guide="generate"
                            wire:click="generate"
                            wire:loading.attr="disabled"
                            wire:target="generate"
                            wire:confirm="{{ __('Build the :month sheet again? Every line is worked out afresh from today’s salary structures and deduction decisions. Amounts typed on it (TDS, bonus) are kept.', ['month' => $monthLabel]) }}"
                            data-confirm-label="{{ __('Build again') }}"
                        >
                            <span wire:loading.remove wire:target="generate">{{ __('Build :month again', ['month' => $monthLabel]) }}</span>
                            <span wire:loading wire:target="generate">{{ __('Working it out…') }}</span>
                        </x-button>
                    @endif
                </div>
            </div>

            @if ($live !== null && ! $live->isDraft())
                <p class="text-body text-ink-soft">{{ __('The :month sheet is :status. To change it, open it and reverse it; the month can then be built again.', ['month' => $monthLabel, 'status' => mb_strtolower($statusLabel[$live->status] ?? $live->status)]) }}</p>
            @endif

            {{-- What stands in the way. Each says what to do about it. --}}
            @if ($pendingDays > 0 || $without !== [])
                <ul class="flex flex-col gap-3" aria-label="{{ __('Before you build') }}" data-guide="before-build">
                    @if ($pendingDays > 0)
                        <li class="flex flex-col gap-2 border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
                            <p class="text-body text-ink">
                                <span class="t-overline mr-2 text-warning">{{ __('Awaiting approval') }}</span>
                                {{ trans_choice(':days day awaits the principal’s decision for :people staff member. It is not cut until decided.|:days days await the principal’s decision for :people staff member(s). They are not cut until decided.', $pendingDays > 1 ? 2 : 1, ['days' => $days($pendingDays), 'people' => $warnings['pending_staff']]) }}
                            </p>
                            @if ($canDecide)
                                <x-button size="sm" variant="ghost" class="shrink-0 whitespace-nowrap" :href="route('payroll.deductions')" wire:navigate>{{ __('Decide them') }}</x-button>
                            @endif
                        </li>
                    @endif

                    @if ($without !== [])
                        <li class="flex flex-col gap-1 border-l-[3px] border-l-line-strong bg-surface-alt px-4 py-3">
                            <p class="text-body text-ink">
                                <span class="t-overline mr-2 text-ink-muted">{{ __('No salary set') }}</span>
                                {{ trans_choice(':count staff member has no salary structure and is left off the sheet:|:count staff members have no salary structure and are left off the sheet:', count($without), ['count' => count($without)]) }}
                                {{ implode(', ', array_slice($without, 0, 6)) }}{{ count($without) > 6 ? ' '.__('and :n more', ['n' => count($without) - 6]) : '' }}.
                            </p>
                            @can('payroll.structure')
                                <a href="{{ route('payroll.setup') }}" wire:navigate class="t-label w-fit text-copper-text underline underline-offset-4">{{ __('Set their salary') }}</a>
                            @endcan
                        </li>
                    @endif
                </ul>
            @endif
        </div>
    </x-card>

    {{-- Every month --}}
    <x-card :title="__('All months')" tone="raised" accent="copper" :lift="false" data-guide="months">
        @if ($runs->isEmpty())
            <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
                <p class="t-overline text-ink-muted">{{ __('Nothing here yet') }}</p>
                <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('No salary sheet has been built. Choose a month above and generate it: everybody on the roll with a salary structure gets a line.') }}</p>
            </div>
        @else
            <div class="overflow-x-auto md:-mx-6">
                <table class="w-full min-w-[52rem] border-collapse text-body" data-stack data-pin>
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Month') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Status') }}</th>
                            <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Gross') }}</th>
                            <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Deductions') }}</th>
                            <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Net pay') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Paid') }}</th>
                            <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($runs as $run)
                            @php $gone = $run->status === PayrollRun::STATUS_REVERSED; @endphp
                            <tr wire:key="run-{{ $run->id }}" class="u-row border-b border-line-soft last:border-0">
                                <td class="px-6 py-4 align-top" data-cell="identity">
                                    <a href="{{ route('payroll.run', $run) }}" wire:navigate class="font-medium text-ink hover:text-copper-text">{{ $run->label() }}</a>
                                </td>
                                <td class="px-4 py-4 align-top" data-label="{{ __('Status') }}">
                                    <span class="t-overline w-fit px-2 py-1 {{ $badge[$run->status] ?? '' }}">{{ $statusLabel[$run->status] ?? $run->status }}</span>
                                </td>
                                <td class="t-num px-4 py-4 text-right align-top" data-label="{{ __('Gross') }}"><span @class(['text-ink' => ! $gone, 'text-ink-muted line-through' => $gone])>{{ $rupees($run->total_gross) }}</span></td>
                                <td class="t-num px-4 py-4 text-right align-top" data-label="{{ __('Deductions') }}"><span @class(['text-ink-soft' => ! $gone, 'text-ink-muted line-through' => $gone])>{{ $rupees($run->total_deductions) }}</span></td>
                                <td class="t-num px-4 py-4 text-right align-top font-medium" data-label="{{ __('Net pay') }}"><span @class(['text-ink' => ! $gone, 'text-ink-muted line-through' => $gone])>{{ $rupees($run->total_net) }}</span></td>
                                <td class="px-4 py-4 align-top text-ink-soft" data-label="{{ __('Paid') }}">
                                    @if ($run->paid_on)
                                        <span class="t-num">{{ $run->paid_on->format('d/m/Y') }}</span>
                                        @if ($run->voucher_id === null && $run->status === PayrollRun::STATUS_PAID)
                                            <span class="t-overline block text-error">{{ __('Not in accounts') }}</span>
                                        @endif
                                    @else
                                        —
                                    @endif
                                </td>
                                <td class="px-6 py-4 text-right align-top whitespace-nowrap" data-cell="actions">
                                    <x-button size="sm" variant="ghost" :href="route('payroll.run', $run)" wire:navigate>{{ __('Open') }}</x-button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($runs->hasPages())
                <div class="mt-6 border-t border-line-soft pt-5">{{ $runs->links() }}</div>
            @endif
        @endif
    </x-card>
</div>

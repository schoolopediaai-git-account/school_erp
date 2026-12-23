@php
    use App\Support\Fees\Money;
    use Illuminate\Support\Carbon;

    $closed = $year->status === 'closed';
    $surplus = $check['surplus'];
    $isSurplus = bccomp($surplus, '0', 2) >= 0;
    $pills = [
        'ok' => ['bg-success-fill text-success', __('Done')],
        'warning' => ['bg-warning-fill text-warning', __('Check')],
        'blocked' => ['bg-error-fill text-error', __('Blocks close')],
        'info' => ['bg-surface-sunk text-ink-soft', __('For information')],
    ];
    $endsOn = Carbon::parse($year->ends_on)->format('d/m/Y');
    // Figures as Tally writes them (M10-64); ₹ only inside a sentence.
    $amt = fn ($v) => \App\Services\Accounts\LedgerBalanceService::grouped((string) $v);
@endphp

<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Year-end')"
        :subtitle="__('Close an audited year: one closing Journal on 31 March transfers the Income & Expenditure result to Surplus; balance-sheet ledgers carry forward.')"
    >
        <x-slot:actions>
            @can('accounts.settings')
                <x-button variant="ghost" href="{{ route('accounts.settings') }}" wire:navigate>{{ __('Month locks') }}</x-button>
            @endcan
            @can('accounts.report.balance')
                <x-button variant="ghost" href="{{ route('accounts.reports', ['report' => 'balance', 'to' => Carbon::parse($year->ends_on)->toDateString()]) }}" wire:navigate>{{ __('Balance Sheet') }}</x-button>
            @endcan
        </x-slot:actions>
    </x-page-header>

    {{-- ------------------------------------------------------- the year --}}
    <div class="grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-3">
        <x-form.select
            name="yearId"
            :label="__('Financial year')"
            :options="$years->mapWithKeys(fn ($y) => [(string) $y->id => $y->name.' · '.($y->status === 'closed' ? __('Closed') : __('Open'))])->all()"
            keyed
            required
            wire:model.live="yearId"
        />
        <div class="flex items-end gap-3 lg:col-span-2">
            @if ($closed)
                <span class="t-overline bg-warning-fill px-2 py-1 whitespace-nowrap text-warning">{{ __('Closed') }}</span>
                <span class="text-sm leading-6 text-ink-soft">
                    {{ $closedBy
                        ? __('Closed by :who on :when.', ['who' => $closedBy, 'when' => Carbon::parse($year->closed_at)->timezone(config('app.display_timezone', 'Asia/Kolkata'))->format('d/m/Y H:i')])
                        : __('Closed.') }}
                    {{ __('Nothing can be entered in it until it is reopened.') }}
                </span>
            @else
                <span class="t-overline bg-success-fill px-2 py-1 whitespace-nowrap text-success">{{ __('Open') }}</span>
                <span class="text-sm leading-6 text-ink-soft">{{ __(':from to :to', ['from' => Carbon::parse($year->starts_on)->format('d/m/Y'), 'to' => $endsOn]) }}</span>
            @endif
        </div>
    </div>

    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <x-stat :label="__('Income :year', ['year' => $year->name])" :value="$amt($check['income'])" accent="copper" :index="0" :note="__('All income ledgers for this financial year.')" />
        <x-stat :label="__('Expenses :year', ['year' => $year->name])" :value="$amt($check['expense'])" accent="stone" :index="1" :note="__('All expense ledgers for this financial year.')" />
        <x-stat
            :label="$isSurplus ? __('Surplus') : __('Deficit')"
            :value="$amt(ltrim((string) $surplus, '-'))"
            :meta="$closed ? __('Moved into Surplus on :date', ['date' => $endsOn]) : __('Goes into Surplus on close')"
            :status="$isSurplus ? 'ok' : 'warn'"
            :note="__('Income less expenses; moves to the Surplus ledger on close.')"
            accent="amber" :index="2"
        />
    </div>

    {{-- ------------------------------------------------------ checklist --}}
    <x-card :title="__('Checklist · :year', ['year' => $year->name])" tone="raised" accent="copper" :lift="false">
        <ul class="-mx-6 -mb-6 flex flex-col">
            @foreach ($check['items'] as $item)
                <li wire:key="check-{{ $item['key'] }}" class="flex flex-col gap-2 border-b border-line-soft px-6 py-4 last:border-0 sm:flex-row sm:items-start sm:gap-6">
                    <span class="t-overline w-fit shrink-0 px-2 py-1 whitespace-nowrap {{ $pills[$item['status']][0] }} sm:w-36 sm:text-center">{{ $pills[$item['status']][1] }}</span>
                    <div class="min-w-0">
                        <p class="font-medium text-ink">{{ $item['label'] }}</p>
                        <p class="mt-1 text-sm leading-6 text-ink-soft">{{ $item['detail'] }}</p>
                        {{-- "Store count done" (M19-32) links to the page that fixes it, for whoever may open it. --}}
                        @if (isset($item['link'], $item['link_ability']) && $item['status'] !== 'ok')
                            @can($item['link_ability'])
                                <a href="{{ $item['link'] }}" wire:navigate class="t-label mt-2 inline-block text-sm text-copper-text underline-offset-4 hover:underline">{{ __('Open Stock count') }}</a>
                            @endcan
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
    </x-card>

    {{-- ------------------------------------------------ vendor open items --}}
    <x-card :title="__('Sundry Creditors — bills carried forward')" tone="raised" accent="amber" :lift="false">
        <p class="-mt-2 mb-6 text-sm leading-6 text-ink-muted">
            {{ __('Pending on :date. Each stays bill-wise in the next year with its own number and date; its Payment does not add to the new year’s expenses.', ['date' => $endsOn]) }}
        </p>

        @if ($check['open_items'] === [])
            <p class="text-body text-ink-soft">{{ __('No pending bill or advance at year end.') }}</p>
        @else
            <div class="-mx-6 -mb-6 overflow-x-auto">
                <table class="w-full min-w-[40rem] border-collapse text-body" data-stack>
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Vendor') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Bill No.') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Date') }}</th>
                            <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Amount') }}</th>
                            <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Pending') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($check['open_items'] as $row)
                            <tr wire:key="oi-{{ $loop->index }}" class="u-row border-b border-line-soft last:border-0">
                                <td class="px-6 py-3 align-top font-medium text-ink" data-cell="identity">{{ $row['vendor'] }}</td>
                                <td class="px-4 py-3 align-top" data-label="{{ __('Bill No.') }}">
                                    @if ($row['kind'] === 'advance')
                                        <span class="t-overline bg-surface-sunk px-2 py-1 text-ink-soft">{{ __('Advance') }}</span>
                                    @else
                                        {{ $row['reference'] }}
                                    @endif
                                </td>
                                <td class="t-num px-4 py-3 align-top whitespace-nowrap" data-label="{{ __('Date') }}">{{ Carbon::parse($row['date'])->format('d/m/Y') }}</td>
                                <td class="t-num px-4 py-3 text-right align-top whitespace-nowrap" data-label="{{ __('Amount') }}">{{ $amt($row['amount']) }}</td>
                                <td class="t-num px-6 py-3 text-right align-top font-medium whitespace-nowrap" data-label="{{ __('Pending') }}">{{ $amt($row['remaining']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-card>

    {{-- -------------------------------------------------------- actions --}}
    <x-card :title="$closed ? __('Reopen the year') : __('Close the year')" tone="raised" accent="ink" :lift="false">
        @if ($closed)
            <p class="-mt-2 text-sm leading-6 text-ink-soft">
                @if ($check['closing_voucher'])
                    {{ __('Closing Journal :number of :date transferred the result to Surplus.', ['number' => $check['closing_voucher']->number, 'date' => $endsOn]) }}
                @endif
                {{ __('Reopen only for an audit adjustment: the closing Journal is cancelled, the year takes vouchers again, and it must be closed again afterwards.') }}
            </p>
            @if ($canLock)
                <div class="mt-6 flex flex-wrap gap-3">
                    <x-button variant="ghost-danger" wire:click="confirmReopen" wire:loading.attr="disabled" wire:target="confirmReopen">{{ __('Reopen :year', ['year' => $year->name]) }}</x-button>
                </div>
            @else
                <p class="mt-4 text-sm leading-6 text-ink-muted">{{ __('Only the principal can reopen a year.') }}</p>
            @endif
        @else
            <p class="-mt-2 text-sm leading-6 text-ink-soft">
                {{ $check['can_close']
                    ? __('Nothing blocks the close. Closing posts one Journal dated :date and then refuses every voucher, approval and cancellation in :year.', ['date' => $endsOn, 'year' => $year->name])
                    : __('Clear every item marked “Blocks close” above first.') }}
            </p>
            @if ($canLock)
                <div class="mt-6 flex flex-wrap gap-3">
                    <x-button wire:click="confirmClose" :disabled="! $check['can_close']" wire:loading.attr="disabled" wire:target="confirmClose">{{ __('Close :year', ['year' => $year->name]) }}</x-button>
                </div>
            @else
                <p class="mt-4 text-sm leading-6 text-ink-muted">{{ __('Only the principal can close a year.') }}</p>
            @endif
        @endif
    </x-card>

    @if ($confirmingClose)
        <x-confirm
            :title="__('Close :year?', ['year' => $year->name])"
            :body="__('This posts a closing Journal dated :date transferring :amount (:kind) to Surplus, and closes :year: no voucher can be entered, approved or cancelled in it until the principal reopens it.', [
                'date' => $endsOn,
                'amount' => Money::rupees(abs((float) $surplus)),
                'kind' => $isSurplus ? __('surplus') : __('deficit'),
                'year' => $year->name,
            ])"
            :confirm="__('Close the year')"
            action="closeYear"
            cancel="$set('confirmingClose', false)"
            variant="primary"
        />
    @endif

    @if ($confirmingReopen)
        <x-confirm
            :title="__('Reopen :year?', ['year' => $year->name])"
            :body="__('This cancels the closing Journal, so :amount goes back from Surplus to the year’s income and expense ledgers, and :year takes vouchers again. The next year’s Opening Balances follow any change.', ['amount' => Money::rupees(abs((float) $surplus)), 'year' => $year->name])"
            :confirm="__('Reopen the year')"
            action="reopenYear"
            cancel="$set('confirmingReopen', false)"
        >
            <div class="mt-5">
                <x-form.field name="reopenReason" :label="__('Reason')" required :helper="__('Kept with the cancellation — e.g. Auditor’s adjustment for depreciation')" wire:model="reopenReason" />
            </div>
        </x-confirm>
    @endif
</div>

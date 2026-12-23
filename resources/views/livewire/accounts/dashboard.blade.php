{{--
 | Accounts front page (M10-35): Cash-in-Hand and Bank Accounts today, this
 | month's income against its expenses, vouchers pending approval, and the
 | last ten vouchers. The four buttons open Voucher entry on that type
 | (Tally words, M10-64).
--}}
@php
    use App\Models\Accounts\Voucher;
    use App\Services\Accounts\LedgerBalanceService;

    [$fyStart] = \App\Services\Accounts\FinancialYearService::bounds(now());
    $today = now()->toDateString();
@endphp

<div class="flex flex-col gap-8">
    <x-page-header :title="__('Accounts')" :subtitle="__('Cash and bank balances, this month’s income and expenses, vouchers pending approval.')">
        <x-slot:actions>
            @can('accounts.voucher.receipt:add')
                <x-button href="{{ route('accounts.voucher', ['type' => Voucher::RECEIPT]) }}" wire:navigate dusk="add-income">{{ Voucher::label(Voucher::RECEIPT) }}</x-button>
            @endcan
            @can('accounts.voucher.payment:add')
                <x-button href="{{ route('accounts.voucher', ['type' => Voucher::PAYMENT]) }}" wire:navigate variant="ghost" dusk="add-expense">{{ Voucher::label(Voucher::PAYMENT) }}</x-button>
            @endcan
            @can('accounts.voucher.contra:add')
                <x-button href="{{ route('accounts.voucher', ['type' => Voucher::CONTRA]) }}" wire:navigate variant="ghost">{{ Voucher::label(Voucher::CONTRA) }}</x-button>
            @endcan
            @can('accounts.voucher.journal:add')
                <x-button href="{{ route('accounts.voucher', ['type' => Voucher::JOURNAL]) }}" wire:navigate variant="ghost">{{ Voucher::label(Voucher::JOURNAL) }}</x-button>
            @endcan
        </x-slot:actions>
    </x-page-header>

    {{-- ------------------------------------------------- cash and bank --}}
    <section class="flex flex-col gap-4">
        <h2 class="t-overline text-ink-muted">{{ __('Closing Balance today') }}</h2>
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
            @forelse ($summary['money'] as $row)
                <x-stat
                    wire:key="money-{{ $row['ledger']->id }}"
                    :label="$row['ledger']->name"
                    :value="LedgerBalanceService::drCr((string) $row['balance'])"
                    :meta="$row['ledger']->kind === 'bank' ? __('Bank Accounts') : __('Cash-in-Hand')"
                    :accent="$row['ledger']->kind === 'bank' ? 'ink' : 'copper'"
                    :index="$loop->index"
                    :note="__('Closing balance of this ledger today.')"
                    :href="route('accounts.daybook', ['from' => $fyStart, 'to' => $today, 'ledger' => $row['ledger']->id])"
                />
            @empty
                <p class="text-body text-ink-muted">{{ __('No Cash-in-Hand or Bank Accounts ledger yet.') }}</p>
            @endforelse
        </div>
    </section>

    {{-- ------------------------------------------------------ the month --}}
    <section class="flex flex-col gap-4">
        <h2 class="t-overline text-ink-muted">{{ $summary['month'] }}</h2>
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <x-stat :label="__('Income this month')" :value="LedgerBalanceService::grouped((string) $summary['income'])" accent="copper" :index="0" :note="__('Income ledgers for this month so far.')" />
            <x-stat :label="__('Expenses this month')" :value="LedgerBalanceService::grouped((string) $summary['expense'])" accent="stone" :index="1" :note="__('Expense ledgers for this month so far.')" />
            <x-stat
                :label="__('Pending approval')"
                :value="$summary['pending']"
                :meta="$summary['pending'] > 0 ? __('Approve in the Day Book') : __('None pending')"
                :status="$summary['pending'] > 0 ? 'warn' : null"
                accent="amber" :index="2"
                :note="__('Vouchers saved but not yet approved, of any date.')"
                :href="route('accounts.daybook', ['from' => $fyStart, 'to' => $today, 'status' => 'pending'])"
            />
        </div>
    </section>

    {{-- ---------------------------------------------------- last vouchers --}}
    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
        <div class="mb-5 flex flex-wrap items-baseline justify-between gap-3 border-b border-line-soft pb-4">
            <p class="text-lead text-ink">{{ __('Latest vouchers') }}</p>
            @can('accounts.daybook')
                <x-button href="{{ route('accounts.daybook') }}" wire:navigate variant="ghost" size="sm">{{ __('Day Book') }}</x-button>
            @endcan
        </div>

        @if ($summary['recent']->isEmpty())
            <div class="px-2 py-12 text-center">
                <p class="text-lead text-ink">{{ __('No vouchers yet') }}</p>
                @can('accounts.entry')
                    <p class="mt-1 text-body text-ink-muted">{{ __('Enter the first voucher with Receipt or Payment above.') }}</p>
                @endcan
            </div>
        @else
            <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                <table class="w-full min-w-[46rem] border-collapse text-body" data-stack data-pin="1">
                    <thead>
                        <tr class="border-b border-line bg-surface-sunk text-left">
                            <th class="t-overline px-6 py-3 text-ink-muted">{{ __('Vch No.') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Date') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Vch Type') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Narration') }}</th>
                            <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Amount') }}</th>
                            <th class="t-overline px-6 py-3 text-ink-muted">{{ __('Status') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @php $feeStudents = app(\App\Services\Accounts\FeeReceiptStudents::class)->forVouchers(collect($summary['recent'])->pluck('id')); @endphp
                        @foreach ($summary['recent'] as $voucher)
                            <tr class="u-row border-b border-line-soft last:border-0" wire:key="recent-{{ $voucher->id }}">
                                <td class="t-num px-6 py-3 whitespace-nowrap" data-cell="identity">
                                    <a href="{{ route('accounts.daybook', ['from' => $voucher->voucher_date->toDateString(), 'to' => $voucher->voucher_date->toDateString(), 'open' => $voucher->id]) }}" wire:navigate
                                       class="font-medium text-ink underline-offset-4 hover:underline">{{ $voucher->number }}</a>
                                    <x-fee-student-badge :student="$feeStudents[$voucher->id] ?? null" />
                                </td>
                                <td class="t-num px-4 py-3 whitespace-nowrap text-ink-soft" data-label="{{ __('Date') }}">{{ $voucher->voucher_date->format('d/m/Y') }}</td>
                                <td class="px-4 py-3 text-ink-soft" data-label="{{ __('Vch Type') }}">@include('livewire.accounts.entry-type', ['type' => $voucher->type])</td>
                                <td class="px-4 py-3 text-ink-soft" data-label="{{ __('Narration') }}">{{ \Illuminate\Support\Str::limit($voucher->narration ?? '—', 70) }}</td>
                                <td class="t-num px-4 py-3 text-right font-medium text-ink" data-label="{{ __('Amount') }}">{{ LedgerBalanceService::grouped((string) $voucher->total_amount) }}</td>
                                <td class="px-6 py-3" data-label="{{ __('Status') }}">@include('livewire.accounts.entry-status', ['status' => $voucher->status])</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-card>
</div>

{{--
 | Day Book (M10-05). An explicit date range, filters, and every voucher in
 | it - cancelled ones stay, marked. A row opens the voucher in a drawer,
 | with its Dr / Cr lines (Tally words, M10-64).
--}}
@php
    use App\Models\Accounts\Voucher;
    use App\Services\Accounts\LedgerBalanceService;

    $feeStudents = app(\App\Services\Accounts\FeeReceiptStudents::class)->forVouchers($vouchers->pluck('id')->push($voucher?->id));
    $amt = fn ($a) => LedgerBalanceService::grouped((string) $a);
    // Every voucher type the books know (Voucher::TYPES) by Tally's name.
    $typeOptions = collect(Voucher::TYPES)
        ->mapWithKeys(fn (string $t) => [$t => $t.' — '.Voucher::label($t)])
        ->all();
    $statusOptions = [
        'posted' => __('Posted'), 'pending' => __('Waiting for approval'),
        'rejected' => __('Rejected'), 'cancelled' => __('Cancelled'),
    ];
@endphp

<div class="flex flex-col gap-8">
    <x-page-header :title="__('Day Book')" :subtitle="__('All vouchers for the period. A cancelled voucher stays, marked, with its reversal.')">
        <x-slot:actions>
            <x-button variant="ghost" :href="$excel" dusk="day-book-excel">{{ __('Excel') }}</x-button>
            <x-button variant="ghost" target="_blank" :href="$pdf" dusk="day-book-print">{{ __('Print') }}</x-button>
            @can('accounts.voucher.receipt:add')
                <x-button href="{{ route('accounts.voucher', ['type' => Voucher::RECEIPT]) }}" wire:navigate>{{ Voucher::label(Voucher::RECEIPT) }}</x-button>
            @endcan
            @can('accounts.voucher.payment:add')
                <x-button href="{{ route('accounts.voucher', ['type' => Voucher::PAYMENT]) }}" wire:navigate variant="ghost">{{ Voucher::label(Voucher::PAYMENT) }}</x-button>
            @endcan
        </x-slot:actions>
    </x-page-header>

    {{-- ----------------------------------------------------------- filters --}}
    <x-card :lift="false" tone="raised" accent="copper">
        <div class="flex flex-wrap items-end gap-4">
            <div class="w-full sm:w-44">
                <x-form.date name="from" :label="__('From')" :value="$from" range="any" required wire:model.live="from" />
            </div>
            <div class="w-full sm:w-44">
                <x-form.date name="to" :label="__('To')" :value="$to" range="any" required wire:model.live="to" />
            </div>
            <div class="w-full sm:w-44">
                <x-form.select name="type" :label="__('Vch Type')" wire:model.live="type" :options="$typeOptions" :keyed="true" :placeholder="__('All voucher types')" />
            </div>
            <div class="w-full sm:w-44">
                <x-form.select name="ledger" :label="__('Ledger')" wire:model.live="ledger" :options="$ledgers" :placeholder="__('All ledgers')" />
            </div>
            <div class="w-full sm:w-44">
                <x-form.select name="status" :label="__('Status')" wire:model.live="status" :options="$statusOptions" :keyed="true" :placeholder="__('Every status')" />
            </div>
            <div class="w-full sm:w-44">
                <x-form.select name="by" :label="__('Entered by')" wire:model.live="by" :options="$people" :placeholder="__('Anybody')" />
            </div>
            <div class="w-full sm:w-64">
                <x-form.field name="search" type="search" :label="__('Search')" wire:model.live.debounce.400ms="search"
                    placeholder="{{ __('Voucher no., name, narration or amount') }}" dusk="day-book-search" />
            </div>
        </div>

        @if ($type || $ledger || $status || $by || $search !== '')
            <div class="mt-5 flex flex-wrap items-center gap-3 border-t border-line-soft pt-4">
                <x-button wire:click="clearFilters" variant="ghost" size="sm">{{ __('Clear filters') }}</x-button>
            </div>
        @endif
    </x-card>

    {{-- -------------------------------------------------------------- list --}}
    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
        <div class="mb-5 flex flex-wrap items-baseline justify-between gap-3 border-b border-line-soft pb-4">
            <p class="text-lead text-ink">
                {{ \Carbon\Carbon::parse($from)->format('d/m/Y') }} – {{ \Carbon\Carbon::parse($to)->format('d/m/Y') }}
                <span class="t-num ml-2 text-ink-muted">{{ trans_choice('{0}no vouchers|{1}1 voucher|[2,*]:count vouchers', $vouchers->total(), ['count' => $vouchers->total()]) }}</span>
            </p>
            <p class="t-num text-sm text-ink-soft">{{ __('Posted') }} <span class="text-lead font-medium text-ink">{{ $total }}</span></p>
        </div>

        <div wire:loading.delay class="t-overline pb-3 text-ink-muted">{{ __('Loading…') }}</div>

        @if ($vouchers->isEmpty())
            <div class="px-2 py-12 text-center">
                <p class="text-lead text-ink">{{ $search !== '' ? __('No voucher matches “:term” in these dates', ['term' => $search]) : __('No vouchers in these dates') }}</p>
                <p class="mt-1 text-body text-ink-muted">{{ __('Widen the dates or clear the filters.') }}</p>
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
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Status') }}</th>
                            <th class="t-overline px-6 py-3 text-right text-ink-muted"><span class="sr-only">{{ __('Actions') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($vouchers as $row)
                            <tr @class(['u-row border-b border-line-soft last:border-0', 'text-ink-muted' => $row->status === 'cancelled']) wire:key="v-{{ $row->id }}">
                                <td class="t-num px-6 py-3 whitespace-nowrap" data-cell="identity">
                                    <button type="button" wire:click="show({{ $row->id }})" @class(['font-medium underline-offset-4 hover:underline', 'text-ink' => $row->status !== 'cancelled', 'line-through' => $row->status === 'cancelled'])>{{ $row->number }}</button>
                                    @if ($row->reversal_of_id)
                                        <span class="t-overline block text-ink-muted">{{ __('Reversal') }}</span>
                                    @endif
                                    <x-fee-student-badge :student="$feeStudents[$row->id] ?? null" />
                                </td>
                                <td class="t-num px-4 py-3 whitespace-nowrap text-ink-soft" data-label="{{ __('Date') }}">{{ $row->voucher_date->format('d/m/Y') }}</td>
                                <td class="px-4 py-3 text-ink-soft" data-label="{{ __('Vch Type') }}">@include('livewire.accounts.entry-type', ['type' => $row->type])</td>
                                <td class="px-4 py-3 text-ink-soft" data-label="{{ __('Narration') }}">{{ \Illuminate\Support\Str::limit($row->narration ?? '—', 80) }}</td>
                                <td class="t-num px-4 py-3 text-right font-medium text-ink" data-label="{{ __('Amount') }}">{{ $amt($row->total_amount) }}</td>
                                <td class="px-4 py-3" data-label="{{ __('Status') }}">@include('livewire.accounts.entry-status', ['status' => $row->status])</td>
                                <td class="px-6 py-3 text-right whitespace-nowrap" data-cell="actions">
                                    <x-button wire:click="show({{ $row->id }})" variant="ghost" size="sm" :active="$open === $row->id">{{ __('Open') }}</x-button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-card>

    @if ($vouchers->hasPages())
        <div>{{ $vouchers->links() }}</div>
    @endif

    {{-- ------------------------------------------------------- the voucher --}}
    @if ($voucher)
        <x-drawer wire:key="voucher-drawer" close="closeVoucher" :label="__('Voucher :number', ['number' => $voucher->number])">
            <x-slot:header>
                <p class="t-overline text-ink-muted">@include('livewire.accounts.entry-type', ['type' => $voucher->type]) · {{ $voucher->voucher_date->format('d/m/Y') }}</p>
                <h2 class="t-num pt-1 text-xl leading-7 font-medium text-ink">{{ $voucher->number }}</h2>
                <x-fee-student-badge :student="$feeStudents[$voucher->id] ?? null" />
                <div class="flex flex-wrap items-center gap-3 pt-2">
                    @include('livewire.accounts.entry-status', ['status' => $voucher->status])
                    <span class="t-num text-lead font-medium text-ink">{{ $amt($voucher->total_amount) }}</span>
                </div>
            </x-slot:header>

            {{-- Tally's voucher view: Particulars with Dr / Cr, then the narration. --}}
            <div class="overflow-x-auto">
                <table class="w-full border-collapse text-body">
                    <thead>
                        <tr class="border-b border-line bg-surface-sunk text-left">
                            <th class="t-overline px-3 py-3 text-ink-muted">{{ __('Particulars') }}</th>
                            <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Debit') }}</th>
                            <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Credit') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($voucher->lines as $line)
                            @php $isDr = (float) $line->debit_amount > 0; @endphp
                            <tr class="border-b border-line-soft" wire:key="line-{{ $line->id }}">
                                <td class="px-3 py-2 text-ink"><span class="t-num mr-2 text-ink-muted">{{ $isDr ? __('Dr') : __('Cr') }}</span>{{ $line->ledger?->name }}</td>
                                <td class="t-num px-3 py-2 text-right">{{ $isDr ? $amt($line->debit_amount) : '' }}</td>
                                <td class="t-num px-3 py-2 text-right">{{ (float) $line->credit_amount > 0 ? $amt($line->credit_amount) : '' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <dl>
                <dt class="t-overline text-ink-muted">{{ __('Narration') }}</dt>
                <dd class="pt-1 text-body text-ink">{{ $voucher->narration ?: '—' }}</dd>
            </dl>

            <dl class="grid grid-cols-1 gap-3 border-t border-line-soft pt-5 text-sm sm:grid-cols-2">
                <div><dt class="t-overline text-ink-muted">{{ __('Entered by') }}</dt><dd class="text-ink">{{ $voucher->creator?->name ?? '—' }}</dd></div>
                @if ($voucher->approved_by)
                    <div><dt class="t-overline text-ink-muted">{{ __('Approved by') }}</dt><dd class="text-ink">{{ $voucher->approver?->name }}</dd></div>
                @endif
                @if (in_array($voucher->status, ['cancelled', 'rejected'], true) && $voucher->cancelled_by)
                    <div><dt class="t-overline text-ink-muted">{{ $voucher->status === 'rejected' ? __('Rejected by') : __('Cancelled by') }}</dt><dd class="text-ink">{{ $voucher->canceller?->name }}</dd></div>
                @endif
                @if ($voucher->status === 'cancelled')
                    <div class="sm:col-span-2">
                        <dt class="t-overline text-error">{{ __('Cancelled') }}</dt>
                        <dd class="text-ink">
                            {{ $voucher->cancel_reason }}
                            @if ($voucher->reversal)
                                · <button type="button" wire:click="show({{ $voucher->reversal->id }})" class="t-num underline underline-offset-4">{{ $voucher->reversal->number }}</button>
                            @endif
                        </dd>
                    </div>
                @endif
                @if ($voucher->status === 'rejected' && $voucher->cancel_reason)
                    <div class="sm:col-span-2"><dt class="t-overline text-error">{{ __('Reason') }}</dt><dd class="text-ink">{{ $voucher->cancel_reason }}</dd></div>
                @endif
                @if ($voucher->reverses)
                    <div class="sm:col-span-2">
                        <dt class="t-overline text-ink-muted">{{ __('Reverses') }}</dt>
                        <dd><button type="button" wire:click="show({{ $voucher->reverses->id }})" class="t-num text-ink underline underline-offset-4">{{ $voucher->reverses->number }}</button></dd>
                    </div>
                @endif
            </dl>

            @if ($asking)
                <div class="flex flex-col gap-4 border-l-[3px] border-l-error bg-error-fill px-5 py-4">
                    <p class="text-body text-ink">
                        @if ($asking === 'cancel')
                            {{ __('This cancels :number for :amount. A reversal voucher is posted; the original stays in the Day Book, marked cancelled.', ['number' => $voucher->number, 'amount' => '₹'.$amt($voucher->total_amount)]) }}
                        @else
                            {{ __('This rejects :number for :amount. It will never count in the books.', ['number' => $voucher->number, 'amount' => '₹'.$amt($voucher->total_amount)]) }}
                        @endif
                    </p>
                    <x-form.textarea name="reason" :label="__('Reason')" rows="2" required wire:model="reason" />
                    <div class="flex flex-wrap gap-3">
                        <x-button wire:click="{{ $asking === 'cancel' ? 'cancelVoucher' : 'rejectVoucher' }}" variant="danger" wire:loading.attr="disabled" dusk="confirm-{{ $asking }}">
                            {{ $asking === 'cancel' ? __('Cancel voucher') : __('Reject voucher') }}
                        </x-button>
                        <x-button wire:click="ask('')" variant="ghost">{{ __('Cancel') }}</x-button>
                    </div>
                </div>
            @endif

            <x-slot:footer>
                <x-button href="{{ route('accounts.voucher.print', $voucher) }}" target="_blank" variant="ghost">{{ __('Print') }}</x-button>
                @if ($canApprove && $voucher->status === 'pending')
                    <x-button wire:click="approveVoucher" wire:loading.attr="disabled" wire:target="approveVoucher" dusk="approve">{{ __('Approve') }}</x-button>
                    <x-button wire:click="ask('reject')" variant="ghost-danger" class="ml-auto">{{ __('Reject') }}</x-button>
                @endif
                @if ($canApprove && $voucher->status === 'posted' && ! $voucher->reversal_of_id)
                    @if ($owner = \App\Livewire\Accounts\DayBook::ownedElsewhere($voucher))
                        <p class="ml-auto max-w-sm text-sm text-ink-muted" dusk="owned-elsewhere">
                            {{ $owner['message'] }}
                            @if ($owner['route'])
                                <a href="{{ $owner['route'] }}" class="font-medium text-ink underline underline-offset-4">{{ __('Open') }}</a>
                            @endif
                        </p>
                    @else
                        <x-button wire:click="ask('cancel')" variant="ghost-danger" class="ml-auto" dusk="cancel">{{ __('Cancel voucher') }}</x-button>
                    @endif
                @endif
            </x-slot:footer>
        </x-drawer>
    @endif
</div>

{{--
 | Bank and cash (M10-21, M10-22, M10-23).
 |
 | Four parts: the day's cash count, the petty cash float, the cheque register
 | and the bank reconciliation - each its own sidebar entry (owner, 2026-10-11),
 | no tabs here. Forms open in the side panel. Every figure is
 | from the services - nothing here is a balance somebody typed.
--}}
@php
    use App\Services\Accounts\LedgerBalanceService;
    use App\Support\Fees\Money;

    // Figures as Tally writes them (M10-64); ₹ only inside a sentence.
    $rupees = fn ($v) => Money::rupees((float) $v);
    $amt = fn ($v) => LedgerBalanceService::grouped((string) $v);
    $drcr = fn (string $b) => LedgerBalanceService::drCr($b);
    $date = fn ($d) => \Illuminate\Support\Carbon::parse($d)->format('d/m/Y');
    $tabs = ['closing' => __('Cash closing'), 'petty' => __('Petty cash'), 'cheques' => __('Cheque register'), 'reconcile' => __('Bank Reconciliation')];
    $statusLabels = [
        'in_hand' => __('In hand'), 'deposited' => __('Deposited'), 'cleared' => __('Cleared'),
        'bounced' => __('Bounced'), 'cancelled' => __('Cancelled'),
    ];
@endphp

<div class="flex flex-col gap-8">
    <x-busy-overlay
        :upload="__('Uploading and reading the file…')"
        :targets="[
            'importStatement' => __('Reading the statement and matching the lines…'),
            'downloadNotImported' => __('Making the file to download…'),
        ]"
    />
    <x-page-header :title="$tabs[$tab] ?? __('Bank and cash')" :subtitle="match ($tab) {
        'petty' => __('Petty cash on imprest — top it up to the fixed float.'),
        'cheques' => __('Cheques received and issued, tracked until cleared or bounced.'),
        'reconcile' => __('Match the bank statement with the Bank Accounts ledger.'),
        default => __('Day-end cash count against the Cash-in-Hand balance.'),
    }">
        <x-slot:actions>
            @if (! $canEdit)
            @elseif ($tab === 'closing')
                <x-button wire:click="startClosing" wire:loading.attr="disabled" wire:target="startClosing">{{ __('Close the day') }}</x-button>
            @elseif ($tab === 'cheques')
                <x-button wire:click="startCheque" wire:loading.attr="disabled" wire:target="startCheque">{{ __('Add cheque') }}</x-button>
            @elseif ($tab === 'reconcile')
                <x-button wire:click="startUpload" wire:loading.attr="disabled" wire:target="startUpload">{{ __('Upload statement') }}</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    <div wire:loading.delay wire:target="showTab" class="t-overline text-ink-muted">{{ __('Loading…') }}</div>

    {{-- ============================================================ closing --}}
    @if ($tab === 'closing')
        <x-card :lift="false" tone="raised" accent="copper">
            <div class="flex flex-wrap items-end gap-4">
                <div class="w-full sm:w-44">
                    <x-form.date name="from" :label="__('From')" :value="$from" range="any" required wire:model.live="from" />
                </div>
                <div class="w-full sm:w-44">
                    <x-form.date name="to" :label="__('To')" :value="$to" range="any" required wire:model.live="to" />
                </div>
                <div class="w-full sm:w-44">
                    <x-form.select name="cashLedgerId" :label="__('Account')" wire:model.live="cashLedgerId" :options="$cashLedgers" :placeholder="__('All cash ledgers')" />
                </div>
                <div class="w-full sm:w-64">
                    <x-form.field name="search" :label="__('Search')" :placeholder="__('Vch no., account, reason or amount')" wire:model.live.debounce.400ms="search" />
                </div>
            </div>
        </x-card>

        <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
            <div class="mb-5 flex flex-wrap items-baseline justify-between gap-3 border-b border-line-soft pb-4">
                <p class="text-lead text-ink">{{ __('Closings') }} <span class="t-num ml-2 text-ink-muted">{{ $date($from) }} – {{ $date($to) }}</span></p>
            </div>

            @if (($closings ?? collect())->isEmpty())
                <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
                    @if (trim($search) !== '')
                        <p class="t-overline text-ink-muted">{{ __('No match') }}</p>
                        <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('No cash closing in these dates matches “:q”.', ['q' => trim($search)]) }}</p>
                        <x-button size="sm" variant="ghost" wire:click="$set('search', '')">{{ __('Clear the search') }}</x-button>
                    @else
                        <p class="t-overline text-ink-muted">{{ __('Nothing here') }}</p>
                        <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('No cash closing in these dates. Count the cash and close the day; a shortage or excess is posted at once.') }}</p>
                        <x-button size="sm" wire:click="startClosing">{{ __('Close the day') }}</x-button>
                    @endif
                </div>
            @else
                <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                    <table class="w-full min-w-[46rem] border-collapse text-body" data-stack data-pin="1">
                        <thead>
                            <tr class="border-b border-line bg-surface-sunk text-left">
                                <th class="t-overline px-6 py-3 text-ink-muted">{{ __('Date') }}</th>
                                <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Account') }}</th>
                                <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('As per books') }}</th>
                                <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Counted') }}</th>
                                <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Difference') }}</th>
                                <th class="t-overline px-6 py-3 text-ink-muted">{{ __('Vch No.') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($closings as $row)
                                @php $diff = (float) $row->difference_amount; @endphp
                                <tr class="u-row border-b border-line-soft last:border-0" wire:key="closing-{{ $row->id }}">
                                    <td class="t-num px-6 py-3 whitespace-nowrap text-ink" data-cell="identity">{{ $row->closing_date->format('d/m/Y') }}</td>
                                    <td class="px-4 py-3 text-ink" data-label="{{ __('Account') }}">{{ $row->ledger?->name }}</td>
                                    <td class="t-num px-4 py-3 text-right text-ink-soft" data-label="{{ __('As per books') }}">{{ $amt($row->expected_amount) }}</td>
                                    <td class="t-num px-4 py-3 text-right text-ink" data-label="{{ __('Counted') }}">{{ $amt($row->counted_amount) }}</td>
                                    <td class="px-4 py-3 text-right" data-label="{{ __('Difference') }}">
                                        @if ($diff < 0)
                                            <span class="t-num text-error">{{ $amt(abs($diff)) }}</span> <span class="t-overline text-error">{{ __('Short') }}</span>
                                        @elseif ($diff > 0)
                                            <span class="t-num text-warning">{{ $amt($diff) }}</span> <span class="t-overline text-warning">{{ __('Over') }}</span>
                                        @else
                                            <span class="t-overline text-success">{{ __('Matches') }}</span>
                                        @endif
                                        @if ($row->reason)
                                            <span class="block text-sm text-ink-muted">{{ $row->reason }}</span>
                                        @endif
                                    </td>
                                    <td class="t-num px-6 py-3 text-sm text-ink-soft" data-label="{{ __('Vch No.') }}">
                                        {{ $row->voucher?->number ?? '—' }}
                                        <span class="block text-ink-muted">{{ $row->creator?->name }}</span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-card>
    @endif

    {{-- ============================================================ petty cash --}}
    @if ($tab === 'petty')
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <x-stat :label="__('Petty cash balance')" :value="$drcr((string) $petty['balance'])" :note="__('Petty cash ledger closing balance as on today.')" :index="0" />
            <x-stat :label="__('Float')" :value="$amt($petty['float'])" :meta="__('Set in Accounts settings')" :note="__('The fixed amount petty cash should hold.')" :index="1" />
            <x-stat :label="__('To top up')" :value="$amt($petty['top_up'])" :meta="(float) $petty['top_up'] > 0 ? __('Brings it back to the float') : __('Petty cash is at the float')" :note="__('Float less the balance today: the Contra that refills it.')" :index="2" />
        </div>

        <x-card :title="__('Top up to the float')" :lift="false" tone="raised" accent="copper">
            <form wire:submit="topUp" class="flex flex-col gap-5">
                <p class="text-body text-ink-soft">{{ __('Posts a Contra voucher for the shortfall from the chosen ledger. Petty expenses are Payment vouchers from Petty cash.') }}</p>
                <div class="grid grid-cols-1 gap-5 sm:grid-cols-2">
                    <x-form.select name="topUpForm.from_ledger_id" :label="__('From')" :options="$topUpFrom" :placeholder="__('Cash / Bank')" wire:model="topUpForm.from_ledger_id" required />
                    <x-form.date name="topUpForm.date" range="past" :value="$topUpForm['date'] ?? null" :label="__('Date')" wire:model="topUpForm.date" required />
                </div>
                <div class="flex flex-wrap gap-3">
                    <x-button type="submit" wire:loading.attr="disabled" wire:target="topUp" :disabled="(float) $petty['top_up'] <= 0">
                        <span wire:loading.remove wire:target="topUp">{{ (float) $petty['top_up'] > 0 ? __('Top up :amount', ['amount' => $rupees($petty['top_up'])]) : __('Nothing to top up') }}</span>
                        <span wire:loading wire:target="topUp">{{ __('Posting…') }}</span>
                    </x-button>
                    @can('accounts.daybook')
                        <x-button variant="ghost" :href="route('accounts.daybook')" wire:navigate>{{ __('Day Book') }}</x-button>
                    @endcan
                </div>
            </form>
        </x-card>

        <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
            <div class="mb-5 flex flex-wrap items-end gap-4 border-b border-line-soft pb-5">
                <div class="w-full sm:w-44">
                    <x-form.date name="from" :label="__('From')" :value="$from" range="any" required wire:model.live="from" />
                </div>
                <div class="w-full sm:w-44">
                    <x-form.date name="to" :label="__('To')" :value="$to" range="any" required wire:model.live="to" />
                </div>
                <div class="w-full sm:w-64">
                    <x-form.field name="search" :label="__('Search')" :placeholder="__('Vch no., narration, ledger or amount')" wire:model.live.debounce.400ms="search" />
                </div>
            </div>
            <div wire:loading.delay wire:target="from,to,search" class="t-overline pb-3 text-ink-muted">{{ __('Loading…') }}</div>
            @if ($pettyStatement && $pettyStatement['rows'] === [] && trim($search) !== '')
                <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
                    <p class="t-overline text-ink-muted">{{ __('No match') }}</p>
                    <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('No petty cash entry in these dates matches “:q”.', ['q' => trim($search)]) }}</p>
                    <x-button size="sm" variant="ghost" wire:click="$set('search', '')">{{ __('Clear the search') }}</x-button>
                </div>
            @elseif ($pettyStatement)
                <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                    <table class="w-full min-w-[40rem] border-collapse text-body" data-stack data-pin="1">
                        <thead>
                            <tr class="border-b border-line bg-surface-sunk text-left">
                                <th class="t-overline px-6 py-3 text-ink-muted">{{ __('Date') }}</th>
                                <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Particulars') }}</th>
                                <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Debit') }}</th>
                                <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Credit') }}</th>
                                <th class="t-overline px-6 py-3 text-right text-ink-muted">{{ __('Balance') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr class="border-b border-line-soft">
                                <td class="px-6 py-3 text-ink-soft" data-cell="identity" colspan="4">{{ __('Opening Balance') }}</td>
                                <td class="t-num px-6 py-3 text-right text-ink" data-label="{{ __('Balance') }}">{{ $drcr($pettyStatement['opening']) }}</td>
                            </tr>
                            @php $feeStudents = app(\App\Services\Accounts\FeeReceiptStudents::class)->forVouchers(array_column($pettyStatement['rows'], 'voucher_id')); @endphp
                            @foreach ($pettyStatement['rows'] as $i => $line)
                                <tr class="border-b border-line-soft" wire:key="petty-{{ $i }}">
                                    <td class="t-num px-6 py-3 whitespace-nowrap text-ink" data-cell="identity">{{ $date($line['date']) }}</td>
                                    <td class="px-4 py-3" data-label="{{ __('Particulars') }}">
                                        <span class="t-num block text-ink">{{ $line['number'] }}</span>
                                        <x-fee-student-badge :student="$feeStudents[$line['voucher_id']] ?? null" />
                                        <span class="block text-sm text-ink-muted">{{ $line['narration'] }}</span>
                                    </td>
                                    <td class="t-num px-4 py-3 text-right text-ink" data-label="{{ __('Debit') }}">{{ bccomp($line['debit'], '0', 2) > 0 ? $amt($line['debit']) : '—' }}</td>
                                    <td class="t-num px-4 py-3 text-right text-ink" data-label="{{ __('Credit') }}">{{ bccomp($line['credit'], '0', 2) > 0 ? $amt($line['credit']) : '—' }}</td>
                                    <td class="t-num px-6 py-3 text-right text-ink-soft" data-label="{{ __('Balance') }}">{{ $drcr($line['balance']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-card>
    @endif

    {{-- ============================================================ cheques --}}
    @if ($tab === 'cheques')
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <x-stat :label="__('Received, not yet cleared')" :value="$amt($openTotals['received'])" :meta="trans_choice('{0}no cheques|{1}1 cheque|[2,*]:count cheques', $openTotals['received_count'], ['count' => $openTotals['received_count']])"
                :note="__('Cheques taken in, any date, not yet cleared or bounced.')"
                :click="'pickCard(\'received\')'" :picked="$card === 'received'" :index="0" />
            <x-stat :label="__('Issued, not yet presented')" :value="$amt($openTotals['issued'])" :meta="trans_choice('{0}no cheques|{1}1 cheque|[2,*]:count cheques', $openTotals['issued_count'], ['count' => $openTotals['issued_count']])"
                :note="__('Cheques we gave out, any date, not yet passed by the bank.')"
                :click="'pickCard(\'issued\')'" :picked="$card === 'issued'" :index="1" />
        </div>

        <x-card :lift="false" tone="raised" accent="copper">
            <div class="flex flex-wrap items-end gap-4">
                <div class="w-full sm:w-44">
                    <x-form.date name="from" :label="__('Cheque date from')" :value="$from" range="any" required wire:model.live="from" />
                </div>
                <div class="w-full sm:w-44">
                    <x-form.date name="to" :label="__('To')" :value="$to" range="any" required wire:model.live="to" />
                </div>
                <div class="w-full sm:w-44">
                    <x-form.select name="direction" :label="__('Received or issued')" wire:model.live="direction" :options="['received' => __('Received'), 'issued' => __('Issued')]" :keyed="true" :placeholder="__('Both')" />
                </div>
                <div class="w-full sm:w-44">
                    <x-form.select name="chequeStatus" :label="__('Status')" wire:model.live="chequeStatus" :options="['open' => __('Not yet cleared')] + $statusLabels" :keyed="true" :placeholder="__('Every status')" />
                </div>
                <div class="w-full sm:w-64">
                    <x-form.field name="search" :label="__('Search')" :placeholder="__('Cheque or vch no., party, bank or amount')" wire:model.live.debounce.400ms="search" />
                </div>
            </div>
        </x-card>

        <x-card id="card-list" :lift="false" tone="raised" accent="copper" class="min-w-0 scroll-mt-20">
            <div wire:loading.delay wire:target="from,to,direction,chequeStatus,search,pickCard,clearCard" class="t-overline pb-3 text-ink-muted">{{ __('Loading…') }}</div>
            @if ($this->cardLabel())
                <div class="mb-4 flex flex-col gap-1">
                    <x-card-filter-chip :label="$this->cardLabel()" />
                    <p class="text-sm text-ink-muted">{{ __('Every date: the cheque dates above do not apply while a tile is picked.') }}</p>
                </div>
            @endif
            @if (! $cheques || $cheques->isEmpty())
                <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
                    @if ($this->cardLabel() && trim($search) === '')
                        <p class="t-overline text-ink-muted">{{ __('Nothing here') }}</p>
                        <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('Nothing under :card for these filters.', ['card' => $this->cardLabel()]) }}</p>
                        <x-button size="sm" variant="ghost" wire:click="clearCard">{{ __('Show all') }}</x-button>
                    @elseif (trim($search) !== '')
                        <p class="t-overline text-ink-muted">{{ __('No match') }}</p>
                        <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('No cheque in these dates matches “:q”.', ['q' => trim($search)]) }}</p>
                        <x-button size="sm" variant="ghost" wire:click="$set('search', '')">{{ __('Clear the search') }}</x-button>
                    @else
                        <p class="t-overline text-ink-muted">{{ __('Nothing here') }}</p>
                        <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('No cheque in these dates. Fee cheques come in from Fees by themselves; add any other cheque here.') }}</p>
                        <x-button size="sm" wire:click="startCheque">{{ __('Add cheque') }}</x-button>
                    @endif
                </div>
            @else
                <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                    <table class="w-full min-w-[52rem] border-collapse text-body" data-stack data-pin="1">
                        <thead>
                            <tr class="border-b border-line bg-surface-sunk text-left">
                                <th class="t-overline px-6 py-3 text-ink-muted">{{ __('Cheque') }}</th>
                                <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Date') }}</th>
                                <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Party') }}</th>
                                <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Amount') }}</th>
                                <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Status') }}</th>
                                <th class="t-overline px-6 py-3 text-right text-ink-muted"><span class="sr-only">{{ __('Actions') }}</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @php $feeStudents = app(\App\Services\Accounts\FeeReceiptStudents::class)->forVouchers(collect($cheques->items())->pluck('voucher_id')); @endphp
                            @foreach ($cheques as $row)
                                <tr @class(['u-row border-b border-line-soft last:border-0', 'text-ink-muted' => in_array($row->status, ['bounced', 'cancelled'], true)]) wire:key="cheque-{{ $row->id }}">
                                    <td class="px-6 py-3 align-top" data-cell="identity">
                                        <button type="button" wire:click="startCheque({{ $row->id }})" class="t-num text-left font-medium text-ink hover:text-copper-text">{{ $row->instrument_no ?? __('No number yet') }}</button>
                                        <span class="block text-sm text-ink-muted">{{ $row->bankName() }}</span>
                                    </td>
                                    <td class="t-num px-4 py-3 align-top whitespace-nowrap text-ink" data-label="{{ __('Date') }}">{{ $row->instrument_date->format('d/m/Y') }}</td>
                                    <td class="px-4 py-3 align-top" data-label="{{ __('Party') }}">
                                        <span class="block text-ink">{{ $row->party ?? '—' }}</span>
                                        <span class="t-overline text-ink-muted">{{ $row->direction === 'received' ? __('Received') : __('Issued') }}{{ $row->voucher ? ' · '.$row->voucher->number : '' }}</span>
                                        <x-fee-student-badge :student="$feeStudents[$row->voucher_id] ?? null" />
                                    </td>
                                    <td class="t-num px-4 py-3 text-right align-top text-ink" data-label="{{ __('Amount') }}">{{ $amt($row->amount) }}</td>
                                    <td class="px-4 py-3 align-top" data-label="{{ __('Status') }}">
                                        <span @class([
                                            't-overline px-2 py-0.5',
                                            'bg-success-fill text-success' => $row->status === 'cleared',
                                            'bg-error-fill text-error' => $row->status === 'bounced',
                                            'bg-warning-fill text-copper-text' => in_array($row->status, ['in_hand', 'deposited'], true),
                                            'bg-surface-sunk text-ink-muted' => $row->status === 'cancelled',
                                        ])>{{ $row->direction === 'issued' && $row->status === 'in_hand' ? __('Issued') : $statusLabels[$row->status] }}</span>
                                        @php $on = $row->bounced_on ?? $row->cleared_on ?? $row->deposited_on; @endphp
                                        @if ($on)
                                            <span class="t-num block pt-1 text-sm text-ink-muted">{{ $on->format('d/m/Y') }}</span>
                                        @endif
                                        @if ($row->bounce_reason)
                                            <span class="block text-sm text-ink-muted">{{ $row->bounce_reason }}</span>
                                        @endif
                                    </td>
                                    <td class="px-6 py-3 text-right align-top whitespace-nowrap" data-cell="actions">
                                        @if ($row->isOpen())
                                            <div class="flex flex-wrap justify-end gap-2">
                                                @if ($row->direction === 'received' && $row->status === 'in_hand')
                                                    <x-button size="sm" variant="ghost" wire:click="askCheque({{ $row->id }}, 'deposit')">{{ __('Deposit') }}</x-button>
                                                @endif
                                                <x-button size="sm" wire:click="askCheque({{ $row->id }}, 'clear')">{{ __('Cleared') }}</x-button>
                                                <x-button size="sm" variant="ghost-danger" wire:click="askCheque({{ $row->id }}, 'bounce')">{{ __('Bounced') }}</x-button>
                                            </div>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($cheques->hasPages())
                    <div class="mt-6 border-t border-line-soft pt-5">{{ $cheques->links() }}</div>
                @endif
            @endif
        </x-card>
    @endif

    {{-- ============================================================ reconciliation --}}
    @if ($tab === 'reconcile')
        <x-card :lift="false" tone="raised" accent="copper">
            @if ($bankLedgers === [])
                <p class="text-body text-ink-muted">{{ __('No ledger under Bank Accounts yet. Create one under Ledgers.') }}</p>
            @else
                <div class="flex flex-wrap items-end gap-4">
                    <div class="w-full sm:w-44">
                        <x-form.select name="bankLedgerId" :label="__('Bank ledger')" wire:model.live="bankLedgerId" :options="$bankLedgers" required />
                    </div>
                    <div class="w-full sm:w-44">
                        <x-form.date name="asOf" :label="__('Reconcile up to')" :value="$asOf" range="any" required wire:model.live="asOf" />
                    </div>
                    <div class="w-full sm:w-64">
                        <x-form.field name="search" :label="__('Search')" :placeholder="__('Vch or cheque no., party, narration or amount')" wire:model.live.debounce.400ms="search" />
                    </div>
                    <x-button variant="ghost" wire:click="autoMatch" wire:loading.attr="disabled" wire:target="autoMatch">
                        <span wire:loading.remove wire:target="autoMatch">{{ __('Auto-match') }}</span>
                        <span wire:loading wire:target="autoMatch">{{ __('Matching…') }}</span>
                    </x-button>
                </div>
                <div wire:loading.delay wire:target="bankLedgerId,asOf,search" class="t-overline pt-3 text-ink-muted">{{ __('Loading…') }}</div>
            @endif
        </x-card>

        @isset($brs)
            <div class="grid grid-cols-1 gap-8 xl:grid-cols-2">
                {{-- Statement lines not in the books --}}
                <x-card :title="__('On the statement, not matched')" :lift="false" tone="raised" accent="copper" class="min-w-0">
                    <p class="mb-4 text-sm text-ink-muted">{{ __('Pick a statement line, then Clear the matching book entry. Bank charges and interest not yet in the books are posted from here.') }}</p>
                    @forelse ($statementLines as $s)
                        @php $out = $s->isWithdrawal(); @endphp
                        <div wire:key="sl-{{ $s->id }}" @class(['flex flex-col gap-2 border-b border-line-soft py-3 last:border-0', 'bg-surface-tint -mx-3 px-3' => $pickedStatementLine === $s->id])>
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="t-num text-sm text-ink-muted">{{ $s->txn_date->format('d/m/Y') }}{{ $s->reference ? ' · '.$s->reference : '' }}</p>
                                    <p class="text-body break-words text-ink">{{ $s->description ?? '—' }}</p>
                                </div>
                                <div class="text-right">
                                    <p class="t-num text-body font-medium text-ink">{{ $amt($s->amount()) }}</p>
                                    <p class="t-overline {{ $out ? 'text-error' : 'text-success' }}">{{ $out ? __('Withdrawal') : __('Deposit') }}</p>
                                </div>
                            </div>
                            <div class="flex flex-wrap gap-x-5 gap-y-1">
                                <button type="button" wire:click="pickStatementLine({{ $s->id }})" class="t-label text-copper-text">{{ $pickedStatementLine === $s->id ? __('Picked — now clear a book entry') : __('Pick to match') }}</button>
                                <button type="button" wire:click="postStatementLine({{ $s->id }})" wire:loading.attr="disabled" wire:target="postStatementLine({{ $s->id }})" class="t-label text-ink-muted transition-colors hover:text-copper">
                                    {{ $out ? __('Post as bank charges') : __('Post as bank interest') }}
                                </button>
                            </div>
                        </div>
                    @empty
                        <p class="text-body text-ink-muted">{{ trim($search) !== '' ? __('No unmatched statement line matches “:q”.', ['q' => trim($search)]) : __('Every uploaded line up to this date is matched.') }}</p>
                    @endforelse
                </x-card>

                {{-- Book lines the bank has not passed --}}
                <x-card :title="__('In the books, not cleared')" :lift="false" tone="raised" accent="copper" class="min-w-0">
                    <div class="mb-4 w-full sm:max-w-xs">
                        <x-form.date name="clearOn" :label="__('Clear on')" :value="$clearOn" range="any" wire:model.live="clearOn" />
                    </div>
                    @php $feeStudents = app(\App\Services\Accounts\FeeReceiptStudents::class)->forVouchers(collect($unclearedLines)->pluck('voucher_id')->merge(collect($clearedLines)->pluck('voucher_id'))); @endphp
                    @forelse ($unclearedLines as $b)
                        @php $in = (float) $b->debit_amount > 0; @endphp
                        <div wire:key="bl-{{ $b->id }}" class="flex flex-wrap items-start justify-between gap-3 border-b border-line-soft py-3 last:border-0">
                            <div class="min-w-0">
                                <p class="t-num text-sm text-ink-muted">{{ $b->voucher_date->format('d/m/Y') }} · {{ $b->voucher?->number }}</p>
                                <x-fee-student-badge :student="$feeStudents[$b->voucher_id] ?? null" />
                                <p class="text-body break-words text-ink">{{ $b->narration ?? $b->voucher?->narration ?? '—' }}</p>
                            </div>
                            <div class="flex items-start gap-4">
                                <div class="text-right">
                                    <p class="t-num text-body font-medium text-ink">{{ $amt($in ? $b->debit_amount : $b->credit_amount) }}</p>
                                    <p class="t-overline {{ $in ? 'text-success' : 'text-error' }}">{{ $in ? __('Dr') : __('Cr') }}</p>
                                </div>
                                <x-button size="sm" wire:click="clearLine({{ $b->id }})" wire:loading.attr="disabled" wire:target="clearLine({{ $b->id }})">{{ __('Clear') }}</x-button>
                            </div>
                        </div>
                    @empty
                        <p class="text-body text-ink-muted">{{ trim($search) !== '' ? __('No uncleared book entry matches “:q”.', ['q' => trim($search)]) : __('Every book entry up to this date is cleared by the bank.') }}</p>
                    @endforelse

                    @if ($clearedLines->isNotEmpty())
                        <details class="mt-6 border-t border-line-soft pt-4">
                            <summary class="t-label cursor-pointer text-sm text-ink-muted">{{ __('Cleared in the last 45 days') }}</summary>
                            @foreach ($clearedLines as $c)
                                <div wire:key="cl-{{ $c->id }}" class="flex flex-wrap items-start justify-between gap-3 border-b border-line-soft py-3 last:border-0">
                                    <div class="min-w-0">
                                        <p class="t-num text-sm text-ink-muted">{{ $c->voucher_date->format('d/m/Y') }} · {{ $c->voucher?->number }} · {{ __('cleared :date', ['date' => $date($c->cleared_on)]) }}</p>
                                        <x-fee-student-badge :student="$feeStudents[$c->voucher_id] ?? null" />
                                        <p class="text-sm break-words text-ink">{{ $c->narration ?? $c->voucher?->narration }}</p>
                                    </div>
                                    <div class="flex items-center gap-4">
                                        <span class="t-num text-body text-ink">{{ $amt((float) $c->debit_amount > 0 ? $c->debit_amount : $c->credit_amount) }}</span>
                                        <button type="button" wire:click="unclearLine({{ $c->id }})" class="t-label text-error">{{ __('Unclear') }}</button>
                                    </div>
                                </div>
                            @endforeach
                        </details>
                    @endif
                </x-card>
            </div>

            {{-- Bank reconciliation statement --}}
            <x-card :title="__('Bank Reconciliation Statement')" :lift="false" tone="raised" accent="copper">
                <div class="flex flex-col gap-6">
                    <p class="text-body text-ink-soft">{{ __(':bank, as of :date.', ['bank' => $brs['ledger']->name, 'date' => $date($brs['as_of'])]) }}</p>
                    <dl class="flex flex-col">
                        @foreach ([
                            [__('Balance as per Company Books'), $drcr($brs['books']), false],
                            [__('Less: deposits not yet credited by the bank'), $amt($brs['deposits_total']), false],
                            [__('Add: payments not yet debited by the bank'), $amt($brs['payments_total']), false],
                            [__('Add: credits on the statement not in the books'), $amt($brs['bank_credits_total']), false],
                            [__('Less: debits on the statement not in the books'), $amt($brs['bank_debits_total']), false],
                            [__('Balance as per Bank'), $drcr($brs['per_bank']), true],
                        ] as [$label, $value, $total])
                            <div @class(['flex flex-wrap items-baseline justify-between gap-3 py-2', 'border-t-2 border-ink font-medium' => $total, 'border-b border-line-soft' => ! $total])>
                                <dt class="text-body text-ink">{{ $label }}</dt>
                                <dd class="t-num text-body text-ink">{{ $value }}</dd>
                            </div>
                        @endforeach
                    </dl>

                    <div class="grid grid-cols-1 gap-5 sm:grid-cols-2">
                        <x-form.money name="statementClosing" :label="__('Closing balance on the statement')" :helper="$brs['statement_source'] === 'statement' ? __('Read from the uploaded statement: :amount. Type to change.', ['amount' => $rupees($brs['statement_closing'])]) : __('Type it from the bank statement.')" wire:model.blur="statementClosing" />
                        <div class="flex items-end">
                            @if ($brs['agrees'] === true)
                                <p class="border-l-[3px] border-l-copper bg-success-fill px-4 py-3 text-body text-success">{{ __('Agrees with the statement.') }}</p>
                            @elseif ($brs['agrees'] === false)
                                <p class="border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-body text-error">{{ __('Differs from the statement by :amount. Match or post the lines left above.', ['amount' => $rupees(abs((float) $brs['difference']))]) }}</p>
                            @else
                                <p class="text-body text-ink-muted">{{ __('Enter the statement’s closing balance to check it.') }}</p>
                            @endif
                        </div>
                    </div>

                    <div>
                        <x-button variant="ghost" wire:click="downloadBrs" wire:loading.attr="disabled" wire:target="downloadBrs">
                            <span wire:loading.remove wire:target="downloadBrs">{{ __('Print') }}</span>
                            <span wire:loading wire:target="downloadBrs">{{ __('Preparing…') }}</span>
                        </x-button>
                    </div>
                </div>
            </x-card>
        @endisset
    @endif

    {{-- ============================================================ panels --}}
    @if ($drawer === 'close')
        <x-drawer wire:key="bank-drawer" close="closePanel" :label="__('Close the day')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Cash closing') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Count the cash') }}</h2>
            </x-slot:header>

            <form wire:submit="saveClosing" id="close-form" class="flex flex-col gap-8">
                <x-fieldset :title="__('Cash ledger')" :columns="1">
                    <x-form.select name="closeForm.ledger_id" :label="__('Account')" :options="$cashLedgers" :placeholder="__('Choose')" wire:model.live="closeForm.ledger_id" required />
                    <x-form.date name="closeForm.closing_date" range="past" :value="$closeForm['closing_date'] ?? null" :label="__('Day')" wire:model.live="closeForm.closing_date" required />
                </x-fieldset>

                <x-fieldset :title="__('Notes and coins')" :note="__('Count each note and coin, or type the total below instead.')" :columns="1">
                    <div class="grid grid-cols-2 gap-4 sm:grid-cols-3">
                        @foreach (\App\Services\Accounts\CashClosingService::DENOMINATIONS as $note)
                            <x-form.field name="closeForm.denominations.{{ $note }}" :label="'₹'.$note" inputmode="numeric" wire:model.live.debounce.400ms="closeForm.denominations.{{ $note }}" />
                        @endforeach
                    </div>
                    <x-form.money name="closeForm.counted_amount" :label="__('Or the total counted')" wire:model.live.debounce.400ms="closeForm.counted_amount" />
                </x-fieldset>

                @if ($closePreview)
                    @php $d = $closePreview['difference']; @endphp
                    <div class="flex flex-col gap-2 border-l-[3px] border-l-copper bg-surface-tint px-4 py-3">
                        <p class="flex justify-between gap-3 text-body text-ink"><span>{{ __('As per books') }}</span><span class="t-num">{{ $amt($closePreview['expected']) }}</span></p>
                        <p class="flex justify-between gap-3 text-body text-ink"><span>{{ __('Counted') }}</span><span class="t-num">{{ $closePreview['counted'] !== '' ? $amt($closePreview['counted']) : '—' }}</span></p>
                        @if ($d !== '')
                            <p @class(['flex justify-between gap-3 text-body font-medium', 'text-error' => (float) $d < 0, 'text-warning' => (float) $d > 0, 'text-success' => (float) $d == 0])>
                                <span>{{ (float) $d < 0 ? __('Short') : ((float) $d > 0 ? __('Over') : __('Matches')) }}</span>
                                <span class="t-num">{{ $amt(abs((float) $d)) }}</span>
                            </p>
                        @endif
                    </div>
                @endif

                <x-fieldset :title="__('Reason')" :note="__('Needed when the count is short or over. The difference is posted to Suspense A/c until cleared.')" :columns="1">
                    <x-form.textarea name="closeForm.reason" :label="__('Reason')" rows="2" wire:model="closeForm.reason" />
                </x-fieldset>
            </form>

            <x-slot:footer>
                <x-button type="submit" form="close-form" wire:loading.attr="disabled" wire:target="saveClosing">
                    <span wire:loading.remove wire:target="saveClosing">{{ __('Close the day') }}</span>
                    <span wire:loading wire:target="saveClosing">{{ __('Saving…') }}</span>
                </x-button>
                <x-button variant="ghost" wire:click="closePanel">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @elseif ($drawer === 'cheque')
        <x-drawer wire:key="bank-drawer" close="closePanel" :label="$chequeId ? __('Cheque details') : __('Add cheque')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Cheque register') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $chequeId ? __('Cheque details') : __('Add cheque') }}</h2>
            </x-slot:header>

            <form wire:submit="saveCheque" id="cheque-form" class="flex flex-col gap-8">
                <x-fieldset :title="__('The cheque')" :columns="1">
                    @if (! $chequeId)
                        <x-form.radio-group name="chequeForm.direction" :label="__('Received or issued')" :options="['received' => __('Received'), 'issued' => __('Issued')]" wire:model="chequeForm.direction" />
                    @endif
                    <x-form.field name="chequeForm.instrument_no" :label="__('Cheque number')" wire:model="chequeForm.instrument_no" :required="! $chequeId" autofocus />
                    <x-form.select lookup="bank" name="chequeForm.bank_code" :label="__('Bank')" :options="$banks ?? []" :placeholder="__('Select bank')" wire:model="chequeForm.bank_code" />
                    <x-form.date name="chequeForm.instrument_date" range="any" :value="$chequeForm['instrument_date'] ?? null" :label="__('Cheque date')" wire:model="chequeForm.instrument_date" required />
                    @if (! $chequeId)
                        <x-form.money name="chequeForm.amount" :label="__('Amount')" wire:model="chequeForm.amount" required />
                    @endif
                    <x-form.field name="chequeForm.party" :label="__('From or to')" wire:model="chequeForm.party" />
                    @if (! $chequeId)
                        <x-form.field name="chequeForm.voucher_number" :label="__('Vch No.')" :helper="__('The Receipt or Payment voucher this cheque settles, e.g. RV/2026-27/0012. A bounce reverses it.')" wire:model="chequeForm.voucher_number" />
                    @endif
                </x-fieldset>
            </form>

            <x-slot:footer>
                <x-button type="submit" form="cheque-form" wire:loading.attr="disabled" wire:target="saveCheque">
                    <span wire:loading.remove wire:target="saveCheque">{{ __('Save cheque') }}</span>
                    <span wire:loading wire:target="saveCheque">{{ __('Saving…') }}</span>
                </x-button>
                <x-button variant="ghost" wire:click="closePanel">{{ __('Cancel') }}</x-button>
                @if ($chequeId)
                    <x-button variant="ghost-danger" class="ml-auto" wire:click="askCheque({{ $chequeId }}, 'cancel')">{{ __('Cancel cheque') }}</x-button>
                @endif
            </x-slot:footer>
        </x-drawer>
    @elseif ($drawer === 'cheque-action' && ($actionCheque ?? null))
        @php
            $c = $actionCheque;
            $danger = in_array($chequeAction, ['bounce', 'cancel'], true);
            $titles = ['deposit' => __('Deposit the cheque'), 'clear' => __('The bank cleared it'), 'bounce' => __('The cheque bounced'), 'cancel' => __('Cancel the cheque')];
        @endphp
        <x-drawer wire:key="bank-drawer" close="closePanel" :label="$titles[$chequeAction] ?? ''">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Cheque :no', ['no' => $c->instrument_no ?? '—']) }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $titles[$chequeAction] ?? '' }}</h2>
            </x-slot:header>

            <form wire:submit="applyCheque" id="cheque-action-form" class="flex flex-col gap-6">
                <p class="t-num text-body text-ink">{{ $rupees($c->amount) }} · {{ $c->party ?? '—' }} · {{ $c->instrument_date->format('d/m/Y') }}</p>
                @if ($danger)
                    <p class="border-l-[3px] border-l-error bg-surface-alt px-4 py-3 text-body text-ink">
                        @if ($c->fee_receipt_id)
                            {{ __('This will cancel the fee receipt of :amount: the fee is due from the parent again, and its accounts entry is reversed.', ['amount' => $rupees($c->amount)]) }}
                        @elseif ($c->voucher_id)
                            {{ __('This will reverse the :amount voucher this cheque settled.', ['amount' => $rupees($c->amount)]) }}
                        @else
                            {{ __('This cheque has no entry in the books; only the register changes.') }}
                        @endif
                    </p>
                @endif
                @if ($chequeAction !== 'cancel')
                    <x-form.date name="actionDate" range="past" :value="$actionDate" :label="__('Date')" wire:model="actionDate" required />
                @endif
                @if ($danger)
                    <x-form.field name="actionReason" :label="__('Reason')" wire:model="actionReason" required />
                @endif
            </form>

            <x-slot:footer>
                <x-button type="submit" form="cheque-action-form" :variant="$danger ? 'danger' : 'primary'" wire:loading.attr="disabled" wire:target="applyCheque">
                    <span wire:loading.remove wire:target="applyCheque">{{ ['deposit' => __('Mark deposited'), 'clear' => __('Mark cleared'), 'bounce' => __('Mark bounced'), 'cancel' => __('Cancel the cheque')][$chequeAction] ?? __('Save') }}</span>
                    <span wire:loading wire:target="applyCheque">{{ __('Saving…') }}</span>
                </x-button>
                <x-button variant="ghost" wire:click="closePanel">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @elseif ($drawer === 'upload')
        <x-drawer wire:key="bank-drawer" close="closePanel" :label="__('Upload statement')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Bank Reconciliation') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Upload a bank statement') }}</h2>
            </x-slot:header>

            <div class="flex flex-col gap-8">
                @if ($uploaded)
                    <section class="flex flex-col gap-3 border-l-[3px] border-l-copper pl-4" data-statement-result>
                        <h3 class="t-title text-lg">{{ __('Statement uploaded') }}</h3>
                        <p class="text-body text-ink-soft">
                            {{ __(':n lines read, :m matched to the books.', ['n' => $uploaded['imported'], 'm' => $uploaded['matched']]) }}
                            <span class="text-error">{{ trans_choice('{1}1 line was not imported.|[2,*]:count lines were not imported.', $uploaded['left_out'], ['count' => $uploaded['left_out']]) }}</span>
                        </p>
                        <p class="text-sm text-ink-muted">{{ __('Download them to see why. A line already uploaded is left out on purpose. Fix the others in that file and upload it here again.') }}</p>
                        @if ($uploaded['file'])
                            <div><x-not-imported-button :count="$uploaded['left_out']" wire:click="downloadNotImported" wire:target="downloadNotImported" dusk="statement-not-imported" /></div>
                        @endif
                    </section>
                @endif

                <x-fieldset :title="__('The statement')" :note="__('Download it from the bank as CSV or Excel. Lines already uploaded are skipped, so overlapping statements are fine.')" :columns="1">
                    <x-form.select name="bankLedgerId" :label="__('Bank ledger')" wire:model.live="bankLedgerId" :options="$bankLedgers" required />
                    <div class="flex flex-col gap-2">
                        <label for="statementFile" class="t-label text-sm text-ink-soft">{{ __('File (CSV or .xlsx)') }}</label>
                        <input id="statementFile" type="file" accept=".csv,.xlsx" wire:model="statementFile" class="text-body text-ink" />
                        <p wire:loading wire:target="statementFile" class="t-overline text-ink-muted">{{ __('Reading…') }}</p>
                        @error('statementFile')
                            <p class="font-mono text-sm tracking-[0.06em] text-error">{{ $message }}</p>
                        @enderror
                    </div>
                </x-fieldset>

                @if ($statementPath)
                    @php
                        $columnOptions = collect($headings)->mapWithKeys(fn ($h, $i) => [(string) $i => $h !== '' ? $h : __('Column :n', ['n' => $i + 1])])->all();
                        $columnLabels = ['date' => __('Date'), 'description' => __('Description'), 'reference' => __('Reference / cheque no.'), 'withdrawal' => __('Withdrawal'), 'deposit' => __('Deposit'), 'balance' => __('Balance')];
                    @endphp
                    <x-fieldset :title="__('Columns')" :note="__('Which column of the file is which. A file with one amount column (minus for withdrawals) takes the same column for both.')" :columns="1">
                        @foreach ($columnLabels as $key => $label)
                            <x-form.select name="mapping.{{ $key }}" :label="$label" :options="$columnOptions" :keyed="true" :placeholder="__('Not in this file')" wire:model="mapping.{{ $key }}" :required="$key === 'date'" />
                        @endforeach
                        @error('mapping.date') <p class="font-mono text-sm tracking-[0.06em] text-error">{{ $message }}</p> @enderror
                        @error('mapping.withdrawal') <p class="font-mono text-sm tracking-[0.06em] text-error">{{ $message }}</p> @enderror
                    </x-fieldset>

                    @if ($preview !== [])
                        <x-fieldset :title="__('First lines')" :columns="1">
                            <div class="overflow-x-auto">
                                <table class="w-full min-w-[36rem] border-collapse text-sm">
                                    <thead>
                                        <tr class="bg-surface-sunk text-left">
                                            @foreach ($headings as $h)
                                                <th class="t-overline px-3 py-2 text-ink-muted">{{ $h }}</th>
                                            @endforeach
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($preview as $i => $cells)
                                            <tr class="border-b border-line-soft" wire:key="pv-{{ $i }}">
                                                @foreach ($cells as $cell)
                                                    <td class="px-3 py-2 text-ink">{{ $cell }}</td>
                                                @endforeach
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </x-fieldset>
                    @endif
                @endif
            </div>

            <x-slot:footer>
                <x-button wire:click="importStatement" wire:loading.attr="disabled" wire:target="importStatement,statementFile" :disabled="! $statementPath">
                    <span wire:loading.remove wire:target="importStatement">{{ __('Read and match') }}</span>
                    <span wire:loading wire:target="importStatement">{{ __('Reading…') }}</span>
                </x-button>
                <x-button variant="ghost" wire:click="closePanel">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif
</div>

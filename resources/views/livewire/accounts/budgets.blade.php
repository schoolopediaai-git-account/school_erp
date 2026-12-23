{{--
 | Budget and budget vs actual (M10-32).
 |
 | "Against actual" reads the year's vouchers against the budget, ledger by
 | ledger and group by group; "Set budget" is one amount box per income and
 | expense ledger. Every figure is BudgetService's.
--}}
@php
    use App\Support\Fees\Money;

    $rupees = fn ($v) => Money::rupees((float) $v);
    // Figures in a column as Tally writes them (M10-64); ₹ only inside a sentence.
    $amt = fn ($v) => \App\Services\Accounts\LedgerBalanceService::grouped((string) $v);
    $natureLabel = ['income' => __('Income'), 'expense' => __('Expenses')];
@endphp

<div class="flex flex-col gap-10">
    <x-page-header
        :title="$tab === 'set' ? __('Set budget') : __('Budget vs actual')"
        :subtitle="__('Budget against actual, ledger-wise, for the financial year.')"
    />

    <x-card :title="__('Financial year :name', ['name' => $year->name])" tone="raised" accent="copper" :lift="false">
        {{-- Find a ledger: rows are hidden in the browser, so a budget typed in
             a hidden box is kept and still saved. --}}
        <div x-data="{ q: '', has(s) { const t = this.q.trim().toLowerCase(); return t === '' || s.includes(t) } }">
        <div class="mb-6 flex flex-col gap-5 border-b border-line-soft pb-5 md:flex-row md:items-end">
            <div class="w-full md:max-w-xs">
                <x-form.select name="yearId" :label="__('Financial year')" :options="$years" :keyed="true" wire:model.live="yearId" />
            </div>
            @if ($tab === 'actual')
                <div class="w-full md:max-w-xs">
                    <x-form.date name="upTo" :value="$upTo ?: null" :label="__('Actuals up to')" :helper="__('Blank: the whole year.')" wire:model.live="upTo" />
                </div>
            @endif
            <div class="w-full md:w-64">
                <label for="budget-find" class="t-overline text-ink-muted">{{ __('Find a ledger') }}</label>
                <input id="budget-find" type="search" x-model="q" class="u-input mt-2" placeholder="{{ __('Ledger or group name') }}" autocomplete="off" dusk="budget-find" />
            </div>
        </div>

        {{-- Against actual and Set budget are two sidebar entries now
             (owner, 2026-10-11), not tabs here. --}}

        <div wire:loading.class="opacity-60" wire:target="yearId,upTo,showTab">
            @if ($tab === 'actual' && $report)
                @if ($report['rows'] === [])
                    <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
                        <p class="t-overline text-ink-muted">{{ __('Nothing here') }}</p>
                        <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('No budget is set for :name and nothing has been received or spent yet.', ['name' => $year->name]) }}</p>
                        @if ($canEdit)
                            <x-button size="sm" wire:click="showTab('set')">{{ __('Set the budget') }}</x-button>
                        @endif
                    </div>
                @else
                    <p class="t-overline mb-4 text-ink-muted">{{ __(':from to :to', ['from' => \Illuminate\Support\Carbon::parse($report['from'])->format('d/m/Y'), 'to' => \Illuminate\Support\Carbon::parse($report['to'])->format('d/m/Y')]) }}</p>

                    {{-- Totals first: the two numbers a principal asks for. --}}
                    <div class="mb-8 grid grid-cols-1 gap-4 md:grid-cols-2">
                        @foreach ($report['totals'] as $nature => $t)
                            <x-stat
                                :label="$natureLabel[$nature] ?? $nature"
                                :value="$amt($t['actual'])"
                                :meta="__('of :budget budgeted', ['budget' => $rupees($t['budget'])]).($t['percent'] !== null ? ' · '.__(':pct% used', ['pct' => $t['percent']]) : '')"
                                :note="$nature === 'income' ? __('All income ledgers: actual so far against the yearly budget.') : __('All expense ledgers: actual so far against the yearly budget.')"
                                :click="isset($natureLabel[$nature]) ? 'pickCard(\''.$nature.'\')' : null"
                                :picked="$card === $nature"
                            />
                        @endforeach
                    </div>

                    {{-- A picked tile shows only its own table: each tile is
                         the sum of exactly the ledgers of that nature. --}}
                    <div id="card-list" class="scroll-mt-20">
                    <x-card-filter-chip :label="$this->cardLabel()" class="mb-4" />
                    @if ($card !== '' && array_filter($report['rows'], fn ($r) => $r['nature'] === $card) === [])
                        <p class="mb-8 text-body text-ink-muted">{{ __('Nothing under :card for these filters.', ['card' => $this->cardLabel()]) }}</p>
                    @endif
                    @foreach ($card !== '' ? [$card] : ['income', 'expense'] as $nature)
                        @php $rows = array_values(array_filter($report['rows'], fn ($r) => $r['nature'] === $nature)); @endphp
                        @continue($rows === [])
                        <h3 class="t-title mb-3 text-xl">{{ $natureLabel[$nature] }}</h3>
                        <div class="mb-10 overflow-x-auto md:-mx-6">
                            <table class="w-full min-w-[46rem] border-collapse text-body" data-stack data-pin>
                                <thead>
                                    <tr class="bg-surface-sunk text-left">
                                        <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Ledger') }}</th>
                                        <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Budget') }}</th>
                                        <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Actual') }}</th>
                                        <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Variance') }}</th>
                                        <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Used') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @php $group = null; $n = 0; @endphp
                                    @foreach ($rows as $row)
                                        @if ($row['group'] !== $group)
                                            @php
                                                $group = $row['group'];
                                                $g = collect($report['groups'])->first(fn ($x) => $x['nature'] === $nature && $x['name'] === $group);
                                                $groupFind = mb_strtolower($group.'|'.collect($rows)->where('group', $group)->pluck('name')->implode('|'));
                                            @endphp
                                            <tr wire:key="bg-{{ $nature }}-{{ $loop->index }}" class="border-b border-line bg-surface-alt" data-find="{{ $groupFind }}" x-show="has($el.dataset.find)">
                                                <th scope="rowgroup" class="px-6 py-3 text-left font-medium text-ink" data-cell="identity">{{ $group }}</th>
                                                <td class="t-num px-4 py-3 text-right font-medium text-ink" data-label="{{ __('Budget') }}">{{ $amt($g['budget']) }}</td>
                                                <td class="t-num px-4 py-3 text-right font-medium text-ink" data-label="{{ __('Actual') }}">{{ $amt($g['actual']) }}</td>
                                                <td class="t-num px-4 py-3 text-right font-medium text-ink" data-label="{{ __('Variance') }}">{{ $amt($g['variance']) }}</td>
                                                <td class="px-6 py-3 text-ink-soft" data-label="{{ __('Used') }}">{{ $g['percent'] !== null ? $g['percent'].'%' : '—' }}</td>
                                            </tr>
                                        @endif
                                        <tr wire:key="br-{{ $row['ledger_id'] }}" @class(['u-row border-b border-line-soft', 'bg-error-fill' => $row['flag'] === 'over'])
                                            data-find="{{ mb_strtolower($row['group'].'|'.$row['name']) }}" x-show="has($el.dataset.find)">
                                            <td class="px-6 py-3 pl-10 text-ink" data-cell="identity">{{ $row['name'] }}</td>
                                            <td class="t-num px-4 py-3 text-right text-ink-soft" data-label="{{ __('Budget') }}">{{ bccomp($row['budget'], '0', 2) > 0 ? $amt($row['budget']) : '—' }}</td>
                                            <td class="t-num px-4 py-3 text-right text-ink" data-label="{{ __('Actual') }}">{{ $amt($row['actual']) }}</td>
                                            <td @class(['t-num px-4 py-3 text-right', 'text-error' => $row['flag'] !== null, 'text-ink-soft' => $row['flag'] === null]) data-label="{{ __('Variance') }}">{{ $amt($row['variance']) }}</td>
                                            <td class="px-6 py-3" data-label="{{ __('Used') }}">
                                                @if ($row['percent'] !== null)
                                                    <div class="flex items-center gap-3">
                                                        <div class="h-2 w-24 shrink-0 bg-surface-sunk" aria-hidden="true">
                                                            <div class="u-grow-x h-2 {{ $row['flag'] === 'over' ? 'bg-error' : 'bg-copper' }}" style="width: {{ min(100, $row['percent']) }}%; --i: {{ $n++ }};"></div>
                                                        </div>
                                                        <span class="t-num text-sm text-ink">{{ $row['percent'] }}%</span>
                                                    </div>
                                                    @if ($row['flag'] === 'over')
                                                        <span class="t-overline text-error">{{ __('Over budget') }}</span>
                                                    @elseif ($row['flag'] === 'short')
                                                        <span class="t-overline text-warning">{{ __('Short of budget') }}</span>
                                                    @endif
                                                @else
                                                    <span class="t-overline text-ink-muted">{{ __('No budget') }}</span>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endforeach
                    </div>
                    <p class="text-sm text-ink-muted">{{ __('Variance is actual minus budget. An expense above its budget is marked “Over budget”; income below its budget, “Short of budget”.') }}</p>
                @endif
            @elseif ($tab === 'set')
                <form wire:submit="save" class="flex flex-col gap-6">
                    <div class="flex flex-wrap gap-3">
                        <x-button size="sm" variant="ghost" wire:click="copyLastYearActuals" wire:loading.attr="disabled" wire:target="copyLastYearActuals">{{ __('Copy last year’s actuals') }}</x-button>
                        <x-button size="sm" variant="ghost" wire:click="copyLastYearBudget" wire:loading.attr="disabled" wire:target="copyLastYearBudget">{{ __('Copy last year’s budget') }}</x-button>
                    </div>
                    <p class="text-sm text-ink-muted">{{ __('One yearly amount per ledger. Leave a box blank for no budget. Copying only fills the boxes — nothing is saved until you press Save.') }}</p>

                    @foreach (['income', 'expense'] as $nature)
                        @php $rows = $ledgers->filter(fn ($l) => $l->group?->nature === $nature); @endphp
                        @continue($rows->isEmpty())
                        <x-fieldset :title="$natureLabel[$nature]" :columns="2">
                            @foreach ($rows as $ledger)
                                <div wire:key="bud-{{ $ledger->id }}" data-find="{{ mb_strtolower(($ledger->group?->name ?? '').'|'.$ledger->name) }}" x-show="has($el.dataset.find)">
                                    <x-form.money name="amounts.{{ $ledger->id }}" :label="$ledger->name" :helper="$ledger->group?->name" placeholder="—" wire:model.blur="amounts.{{ $ledger->id }}" />
                                </div>
                            @endforeach
                        </x-fieldset>
                    @endforeach

                    <div class="sticky bottom-0 flex flex-wrap items-center gap-4 border-t border-line bg-surface-raised py-4">
                        <x-button type="submit" wire:loading.attr="disabled" wire:target="save">
                            <span wire:loading.remove wire:target="save">{{ __('Save budget') }}</span>
                            <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                        </x-button>
                        @if ($dirty)
                            <span class="t-overline text-warning">{{ __('Unsaved changes') }}</span>
                        @endif
                    </div>
                </form>
            @endif
        </div>
        </div>
    </x-card>
</div>

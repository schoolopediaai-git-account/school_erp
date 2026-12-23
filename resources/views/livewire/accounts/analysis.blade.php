@php
    use App\Support\Fees\Money;

    $rupees = fn (?string $v) => $v === null ? '—' : Money::rupees((float) $v);
    $range = \Carbon\CarbonImmutable::parse($rangeFrom)->format('d/m/Y').' – '.\Carbon\CarbonImmutable::parse($rangeTo)->format('d/m/Y');

    // "vs last year": the change in words and figures, never colour alone.
    $versus = function (?string $now, ?string $before, bool $percentPoints = false) {
        if ($now === null || $before === null) {
            return __('No figure for last year');
        }
        if ($percentPoints) {
            $diff = round((float) $now - (float) $before, 1);

            return __('Last year :b% · :d pts', ['b' => $before, 'd' => ($diff >= 0 ? '+' : '').$diff]);
        }
        if (bccomp($before, '0', 2) === 0) {
            return __('Last year ₹0');
        }
        $pct = round(((float) $now - (float) $before) / abs((float) $before) * 100, 1);

        return __('Last year :b · :p%', ['b' => \App\Support\Fees\Money::rupees((float) $before), 'p' => ($pct >= 0 ? '+' : '').$pct]);
    };

    $monthOptions = collect($months)->mapWithKeys(fn ($m) => [$m => \Carbon\CarbonImmutable::parse($m.'-01')->format('M Y')])->all();
    $activeCount = count($chips) + ($f['compare'] ? 1 : 0);
@endphp

<div class="flex flex-col gap-8" x-on:chart-click="$wire.crossFilter($event.detail.chart, $event.detail.id)">
    <x-page-header
        :title="__('Accounts analysis')"
        :subtitle="__('Where the money came from, where it went, and what needs a look - for :r. Click a bar to narrow every chart to it.', ['r' => $range])"
    >
        @if ($entriesUrl)
            <x-slot:actions>
                <x-button variant="ghost" :href="$entriesUrl" wire:navigate>{{ __('Day Book') }}</x-button>
            </x-slot:actions>
        @endif
    </x-page-header>

    {{-- Filters. Collapsed on a phone with a count; open from 768 up. --}}
    <x-card :lift="false" tone="raised" accent="copper">
        <div x-data="{ open: window.matchMedia('(min-width: 768px)').matches }" class="flex flex-col gap-5">
            <button type="button" class="t-label flex items-center justify-between text-ink md:hidden" x-on:click="open = !open" :aria-expanded="open">
                <span>{{ __('Filters') }}@if ($activeCount > 0) ({{ $activeCount }})@endif</span>
                <span x-text="open ? '−' : '+'" aria-hidden="true"></span>
            </button>

            <div x-show="open" x-cloak class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <x-form.select name="fy" :label="__('Financial year')" :options="$options['years']" keyed wire:model.live="fy" />
                <x-form.select name="from" :label="__('From month')" :options="$monthOptions" keyed wire:model.live="from" />
                <x-form.select name="to" :label="__('To month')" :options="$monthOptions" keyed wire:model.live="to" />
                <x-form.select name="money" :label="__('Cash / bank')" :options="$options['money']" keyed :placeholder="__('All cash and bank')" wire:model.live="money" />
                <x-form.select name="group" :label="__('Group')" :options="$options['groups']" keyed :placeholder="__('All groups')" wire:model.live="group" />
                <x-form.select name="ledger" :label="__('Ledger')" :options="$options['ledgers']" keyed :placeholder="__('All ledgers')" wire:model.live="ledger" />
                <x-form.select name="class" :label="__('Class')" :options="$options['classes']" keyed :placeholder="__('All classes')" wire:model.live="class" />
                <div wire:key="section-{{ $f['class'] ?? 'none' }}">
                    <x-form.select name="section" :label="__('Section')" :options="$sections" keyed :placeholder="$f['class'] ? __('All sections') : __('Pick a class first')" :disabled="! $f['class']" wire:model.live="section" />
                </div>
                <div class="sm:col-span-2 lg:col-span-4">
                    <x-form.checkbox name="compare" :label="__('Compare with last year')" wire:model.live="compare" />
                </div>
            </div>

            @if ($chips !== [])
                <div class="flex flex-wrap items-center gap-2" aria-label="{{ __('Filters in use') }}">
                    @foreach ($chips as $chip)
                        <span class="t-label inline-flex items-center gap-2 rounded-full border border-copper bg-surface-tint py-1 pr-1 pl-3 text-copper-text" wire:key="chip-{{ $chip['key'] }}">
                            {{ $chip['label'] }}
                            <button type="button" class="flex h-6 w-6 items-center justify-center rounded-full hover:bg-copper hover:text-ink-invert" wire:click="clear('{{ $chip['key'] }}')" aria-label="{{ __('Remove :f', ['f' => $chip['label']]) }}">×</button>
                        </span>
                    @endforeach
                    <x-button size="sm" variant="ghost" wire:click="clearAll">{{ __('Clear all') }}</x-button>
                </div>
            @endif
        </div>
    </x-card>

    {{-- Saved views: the person's own, opened in one click. --}}
    <x-card :lift="false" tone="raised" accent="stone">
        <div class="flex flex-col gap-4">
            <h2 class="t-overline text-ink-muted">{{ __('Saved views') }}</h2>
            @if ($views->isEmpty())
                <p class="text-sm text-ink-muted">{{ __('No saved views yet. Set the filters, give them a name and save - "Monthly review", "Transport".') }}</p>
            @else
                <ul class="flex flex-wrap gap-2">
                    @foreach ($views as $view)
                        <li class="inline-flex items-center border border-line" wire:key="view-{{ $view->id }}">
                            <button type="button" class="t-label px-3 py-2 text-ink hover:bg-surface-tint" wire:click="openView({{ $view->id }})">{{ $view->name }}</button>
                            <button type="button" class="border-l border-line px-2 py-2 text-error hover:bg-error-fill"
                                wire:click="deleteView({{ $view->id }})"
                                wire:confirm="{{ __('Delete the saved view ":n"? The figures are not touched.', ['n' => $view->name]) }}"
                                aria-label="{{ __('Delete :n', ['n' => $view->name]) }}">×</button>
                        </li>
                    @endforeach
                </ul>
            @endif
            <form wire:submit="saveView" class="flex flex-col gap-3 sm:flex-row sm:items-end">
                <div class="w-full sm:w-72">
                    <x-form.field name="viewName" :label="__('Save these filters as')" wire:model="viewName" maxlength="60" />
                </div>
                <x-button type="submit" variant="ghost" wire:loading.attr="disabled" wire:target="saveView">
                    <span wire:loading.remove wire:target="saveView">{{ __('Save view') }}</span>
                    <span wire:loading wire:target="saveView">{{ __('Saving…') }}</span>
                </x-button>
            </form>
        </div>
    </x-card>

    <div class="flex flex-col gap-8" wire:loading.class="opacity-60" wire:target="fy,from,to,money,group,ledger,class,section,compare,crossFilter,clear,clearAll,openView">
        <p class="t-label text-ink-muted" wire:loading wire:target="fy,from,to,money,group,ledger,class,section,compare,crossFilter,clear,clearAll,openView">{{ __('Updating the charts…') }}</p>

        {{-- KPI tiles, each against the same months last year. --}}
        <section class="grid grid-cols-1 gap-3 sm:grid-cols-2 sm:gap-6 xl:grid-cols-3" aria-label="{{ __('In figures') }}">
            <x-stat accent="copper" :index="0" :label="__('Income')" :value="$rupees($kpis['income']['now'])" :meta="$versus($kpis['income']['now'], $kpis['income']['before'])" :note="__('Income ledgers in the dates above, against the same months last year.')" />
            <x-stat accent="amber" :index="1" :label="__('Expense')" :value="$rupees($kpis['expense']['now'])" :meta="$versus($kpis['expense']['now'], $kpis['expense']['before'])" :note="__('Expense ledgers in the dates above, against the same months last year.')" />
            <x-stat accent="stone" :index="2" :label="bccomp($kpis['surplus']['now'], '0', 2) < 0 ? __('Deficit') : __('Surplus')" :value="$rupees($kpis['surplus']['now'])" :meta="$versus($kpis['surplus']['now'], $kpis['surplus']['before'])" :note="__('Income less expenses for the dates above.')" />
            <x-stat accent="ink" :index="3" :label="__('Cash + bank at :d', ['d' => \Carbon\CarbonImmutable::parse(min($rangeTo, now()->toDateString()))->format('d/m/Y')])" :value="$rupees($kpis['cash']['now'])" :meta="$versus($kpis['cash']['now'], $kpis['cash']['before'])" :note="__('Closing balance of every Cash-in-Hand and Bank ledger on this date.')" />
            <x-stat accent="copper" :index="4" :label="__('Fee collected (of billed)')" :value="$kpis['fees']['now'] === null ? '—' : $kpis['fees']['now'].'%'"
                :progress="$kpis['fees']['now'] === null ? null : (float) $kpis['fees']['now']"
                :note="__('Fee received as a share of fee billed this session.')"
                :meta="$kpis['fees']['now'] === null ? __('No fee billed this session') : $versus($kpis['fees']['now'], $kpis['fees']['before'], true)" />
            <x-stat accent="amber" :index="5" :label="__('Sundry Creditors (pending bills)')" :value="$rupees($kpis['vendors']['now'])" :meta="$versus($kpis['vendors']['now'], $kpis['vendors']['before'])" :note="__('Vendor bills still unpaid on the last date above.')" />
        </section>

        {{-- The charts: one column on a phone, two from 1024 up; the wide
             ones span both. Every figure is the report's own. --}}
        <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
            <x-chart class="lg:col-span-2" key="income" kind="lines" :spec="$flows['lines']" :height="320"
                :title="__('Income and expense, month by month')"
                :caption="$f['compare'] ? __('Dotted: the same months last year. Click a month to narrow the page to it.') : __('Click a month to narrow the page to it. Tick Compare to see last year.')" />

            <x-chart key="surplus" kind="bars" :spec="$flows['surplus']"
                :title="__('Surplus or deficit each month')"
                :caption="__('Above the line: the month earned more than it spent. Total :t.', ['t' => $rupees($flows['surplus_total'])])" />

            <x-chart key="expense" kind="hbars" :spec="$expense" :height="max(260, 34 * count($expense['categories'] ?? []) + 60)"
                :title="$expense['level'] === 'group' ? __('Where the money went') : __('Where the money went - by ledger')"
                :caption="$expense['level'] === 'group' ? __('Expense groups, largest first. Click one to see its ledgers.') : __('Ledgers in the group picked, largest first.')" />

            <x-chart key="fee-class" kind="bars" :spec="$feeClass"
                :title="__('Fee billed and collected, class by class')"
                :caption="__('Session :s. The line is the share collected (right axis). Click a class to pick it.', ['s' => $feeClass['session'] ?? '—'])"
                :empty="__('No fee billed for this session yet.')" />

            <x-chart key="mode" kind="bars" :spec="$feeMode"
                :title="__('Fee received, by payment mode')"
                :caption="__('Fee receipts posted to the books, month by month. Total :t.', ['t' => $rupees($feeMode['total'])])"
                :empty="__('No fee receipts posted in these months.')" />

            <x-chart key="fee-ageing" kind="bars" :spec="$feeAgeing"
                :title="__('Fee still owed - how old')"
                :caption="__('Days past the due date, as of :d. Total :t. Click a bar to open the dues list.', ['d' => \Carbon\CarbonImmutable::parse($feeAgeing['on'])->format('d/m/Y'), 't' => $rupees($feeAgeing['total'])])" />

            <x-chart key="salary" kind="bars" :spec="$salary"
                :title="__('Salary against fee income')"
                :caption="$salary['ratio'] === null ? __('No fee income in these months yet.') : __('Salary took :r% of fee income in these months (line, right axis).', ['r' => $salary['ratio']])" />

            <x-chart class="lg:col-span-2" key="money" kind="daily" :spec="$moneyDaily" :height="300"
                :title="__('Cash and bank, day by day')"
                :caption="$moneyDaily['lowest'] ? __('Lowest: :a on :d. Click a day to open its Day Book.', ['a' => $rupees($moneyDaily['lowest']['amount']), 'd' => \Carbon\CarbonImmutable::parse($moneyDaily['lowest']['date'])->format('d/m/Y')]) : null"
                :empty="__('No days to show in these months yet.')" />

            <x-chart key="yardstick" kind="hbars" :spec="$yardstick" :height="max(260, 34 * count($yardstick['categories'] ?? []) + 60)"
                :title="__('Spend by head against last year')"
                :caption="__('No budgets are set up yet, so the mark is last year\'s spend on the same head for the same months. Click a head to pick it.')" />

            <x-chart key="vendors" kind="hbars" :spec="$vendors['top']" :height="max(260, 40 * count($vendors['top']['categories'] ?? []) + 60)"
                :title="__('Top 10 vendors')"
                :caption="__('Billed and paid in these months, and the pending balance. Click a vendor for its Ledger Vouchers.')"
                :empty="__('No vendor bills or payments in these months.')" />

            <x-chart key="vendor-ageing" kind="bars" :spec="$vendors['ageing']"
                :title="__('Sundry Creditors — bill ageing')"
                :caption="__('Counted from each bill\'s own date. Total :t.', ['t' => $rupees($vendors['ageing']['total'])])"
                :empty="__('No pending vendor bills.')" />

            <x-chart key="forecast" kind="bars" :spec="$forecast"
                :title="__('The next three months, estimated')"
                :caption="__('Each month at the average of :a – :b, starting from today\'s cash and bank of :c. An estimate, not a promise.', ['a' => \Carbon\CarbonImmutable::parse($forecast['basis'][0])->format('d/m/Y'), 'b' => \Carbon\CarbonImmutable::parse($forecast['basis'][1])->format('d/m/Y'), 'c' => $rupees($forecast['cash_now'])])">
                @if ($forecast['short'])
                    <p class="t-overline w-fit bg-error-fill px-2 py-1 text-error">{{ __('Warning: cash and bank may run short') }}</p>
                @endif
            </x-chart>
        </div>
    </div>
</div>

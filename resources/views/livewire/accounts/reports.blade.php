{{-- Tally's keys (M10-73): Enter opens the focused name (a real button), the
     arrow keys walk between names, Esc climbs back up the drill, F2 jumps to
     the period, Alt+F1 opens every group. Folding is Alpine only. --}}
<div class="flex flex-col gap-8"
    x-data="{
        detailed: false,
        open: {},
        shown(parents) { return this.detailed || parents.every(p => this.open[p]); },
        toggle(node) { this.open[node] = ! this.open[node]; },
        drills() { return [...this.$root.querySelectorAll('[data-drill]')].filter(el => el.offsetParent !== null); },
        first() { const d = this.drills(); if (d.length) { d[0].focus({ preventScroll: true }); } },
        move(step) {
            const d = this.drills();
            if (! d.length) { return; }
            const i = d.indexOf(document.activeElement);
            (i < 0 ? d[0] : d[Math.min(d.length - 1, Math.max(0, i + step))]).focus();
        },
        jump(id) {
            const row = document.getElementById(id);
            if (! row) { return; }
            // Clear of the sticky top bar.
            const bar = document.querySelector('header.sticky')?.offsetHeight ?? 0;
            const calm = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            window.scrollTo({ top: row.getBoundingClientRect().top + window.scrollY - bar - 12, behavior: calm ? 'auto' : 'smooth' });
            // The arrow keys carry on from the first name under the heading.
            for (let r = row; r; r = r.nextElementSibling) {
                const d = r.querySelector('[data-drill]');
                if (d) { d.focus({ preventScroll: true }); break; }
            }
        },
        key(e) {
            if (e.altKey && e.key === 'F1') { e.preventDefault(); this.detailed = ! this.detailed; return; }
            if (e.key === 'F2') { e.preventDefault(); this.$refs.period?.querySelector('input:not([type=hidden])')?.focus(); return; }
            const t = e.target;
            if (e.defaultPrevented || ['INPUT', 'SELECT', 'TEXTAREA'].includes(t.tagName) || t.isContentEditable) { return; }
            if (document.querySelector('[role=dialog][aria-modal=true]')) { return; }
            if (e.key === 'Escape' && this.$wire.trail.length) { e.preventDefault(); this.$wire.back(); return; }
            const walking = t === document.body || t.hasAttribute('data-drill');
            if (walking && e.key === 'ArrowDown') { e.preventDefault(); this.move(1); }
            if (walking && e.key === 'ArrowUp') { e.preventDefault(); this.move(-1); }
        },
    }"
    x-on:keydown.window="key($event)"
    x-on:report-drilled.window="$nextTick(() => first())"
>
    {{-- Which report is picked from the sidebar (Accounts reports), not from
         tabs here (owner, 2026-10-11): the page is named after it. --}}
    <x-page-header
        :title="$reportTabs[$report] ?? __('Account reports')"
        :subtitle="__('Read from posted vouchers. Enter on a ledger opens its Ledger Vouchers for the same period.')"
    >
        <x-slot:actions>
            @if ($trail !== [])
                <x-button variant="ghost" wire:click="back" aria-keyshortcuts="Escape">← {{ __('Back') }} <span class="text-ink-muted">Esc</span></x-button>
            @endif
            @if ($table !== null)
                {{-- The files follow the Alt+F1 view: folded, or every group open. --}}
                <x-button variant="ghost" :href="$excel" x-bind:href="detailed ? {{ \Illuminate\Support\Js::from($excel.'&detailed=1') }} : {{ \Illuminate\Support\Js::from($excel) }}">{{ __('Excel') }}</x-button>
                <x-button variant="ghost" target="_blank" :href="$pdf" x-bind:href="detailed ? {{ \Illuminate\Support\Js::from($pdf.'&detailed=1') }} : {{ \Illuminate\Support\Js::from($pdf) }}">{{ __('Print') }}</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    {{-- The window. Every report says its dates out loud (standing rule 4). --}}
    <x-card :lift="false" tone="raised" accent="copper">
        <div class="flex flex-col gap-5">
            <div class="flex flex-wrap items-end gap-4" x-ref="period">
                <div class="w-full sm:w-44" wire:key="from-{{ $from }}">
                    <x-form.date name="from" :label="__('From')" :value="$from" wire:model.live="from" />
                </div>
                <div class="w-full sm:w-44" wire:key="to-{{ $to }}">
                    <x-form.date name="to" :label="$asOf ? __('As of') : __('To')" :value="$to" wire:model.live="to" />
                </div>
                @if ($groupOptions !== null)
                    <div class="w-full sm:w-80" wire:key="group-pick-{{ $report }}">
                        <x-form.select name="group" :label="__('Group')" :options="$groupOptions" keyed
                            :placeholder="__('Pick a group')" wire:model.live="group" />
                    </div>
                @endif
                @if ($ledgerOptions !== null)
                    <div class="w-full sm:w-72" wire:key="ledger-pick-{{ $report }}">
                        <x-form.select name="ledger" :label="match ($report) { 'cash' => __('Cash ledger'), 'bank' => __('Bank ledger'), default => __('Ledger') }"
                            :options="$ledgerOptions" keyed
                            :placeholder="match ($report) { 'cash' => __('All cash ledgers'), 'bank' => __('First bank ledger'), default => __('Pick a ledger') }"
                            wire:model.live="ledger" />
                    </div>
                @endif
                @if ($lineReport || $report === 'receipts')
                    <div class="w-full sm:w-64">
                        <x-form.field name="search" type="search" :label="__('Search')" autocomplete="off"
                            :placeholder="$report === 'receipts' ? __('Receipt no., voucher no. or name') : __('Voucher no., name, narration or amount')"
                            wire:model.live.debounce.400ms="search" />
                    </div>
                @endif
            </div>
            <div class="flex flex-wrap items-center gap-2" role="group" aria-label="{{ __('Quick dates') }}">
                @foreach (['today' => __('Today'), 'month' => __('This month'), 'last-month' => __('Last month'), 'session' => __('This session'), 'previous-session' => __('Previous session')] as $pick => $label)
                    <x-button size="sm" variant="ghost" wire:click="quick('{{ $pick }}')">{{ $label }}</x-button>
                @endforeach
            </div>
            @if ($asOf)
                <p class="text-sm text-ink-muted">{{ __('Balances as at the end of the As of date. With no year-end close yet, income and expense to date show as one "Surplus / deficit to date".') }}</p>
            @elseif ($report === 'monthly')
                <p class="text-sm text-ink-muted">{{ __('Shows April to March of the financial year that holds the From date.') }}</p>
            @elseif (in_array($report, ['columnar', 'cashflow'], true))
                <p class="text-sm text-ink-muted">{{ __('One column for each month the dates cover, twelve at most.') }}</p>
            @endif
            <p class="hidden text-sm text-ink-muted lg:block">{{ __('Keys: Enter opens a name · ↑ ↓ move · Esc goes back · F2 period · Alt+F1 every group open.') }}</p>
        </div>
    </x-card>

    @if ($problem !== null)
        <div class="flex flex-col items-start gap-2 border-l-[3px] border-l-warning bg-warning-fill px-6 py-6" role="status">
            <p class="t-overline text-warning">{{ __('Nothing to show yet') }}</p>
            <p class="text-body text-ink">{{ $problem }}</p>
        </div>
    @else
        <div class="flex flex-col gap-8" wire:loading.class="opacity-60" wire:target="show,quick,drill,drillGroup,groupVouchers,back,from,to,ledger,group,search,gotoPage,nextPage,previousPage">
            @if ($found !== null)
                @php $feeStudents = app(\App\Services\Accounts\FeeReceiptStudents::class)->forVouchers($found['vouchers']->pluck('id')); @endphp
                <x-card :title="__('Search result')" :lift="false" tone="raised" accent="copper" class="min-w-0" dusk="receipt-search">
                    @if ($found['total'] === 0)
                        <p class="text-body text-ink-muted" role="status">{{ __('No entries match ":term" in these dates.', ['term' => trim($search)]) }}</p>
                    @else
                        <p class="pb-4 text-sm text-ink-muted" role="status">
                            {{ trans_choice('{1}1 entry found.|[2,*]:count entries found.', $found['total'], ['count' => $found['total']]) }}
                            @if ($found['total'] > $found['vouchers']->count())
                                {{ __('The newest :count are shown.', ['count' => $found['vouchers']->count()]) }}
                            @endif
                            {{ __('The report below is for all entries in these dates.') }}
                        </p>
                        <div class="overflow-x-auto">
                            <table class="w-full min-w-[46rem] border-collapse text-body">
                                <thead>
                                    <tr class="bg-surface-sunk text-left">
                                        @foreach ([__('Vch No.'), __('Date'), __('Vch Type'), __('Narration')] as $head)
                                            <th scope="col" class="t-overline px-3 py-3 font-medium text-ink-muted">{{ $head }}</th>
                                        @endforeach
                                        <th scope="col" class="t-overline px-3 py-3 text-right font-medium text-ink-muted">{{ __('Amount') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($found['vouchers'] as $v)
                                        <tr wire:key="found-{{ $v->id }}" @class(['u-row border-b border-line-soft', 'text-ink-muted' => $v->status === 'cancelled'])>
                                            <td class="t-num px-3 py-2.5 align-top whitespace-nowrap">
                                                @if ($canOpenVoucher)
                                                    <a href="{{ route('accounts.daybook', ['from' => $v->voucher_date->toDateString(), 'to' => $v->voucher_date->toDateString(), 'open' => $v->id]) }}" wire:navigate
                                                        class="text-ink underline decoration-line underline-offset-4 hover:text-copper-text">{{ $v->number }}</a>
                                                @else
                                                    {{ $v->number }}
                                                @endif
                                                @if ($v->status === 'cancelled')
                                                    ({{ __('cancelled') }})
                                                @endif
                                                <x-fee-student-badge :student="$feeStudents[$v->id] ?? null" />
                                            </td>
                                            <td class="t-num px-3 py-2.5 align-top whitespace-nowrap">{{ $v->voucher_date->format('d/m/Y') }}</td>
                                            <td class="px-3 py-2.5 align-top">@include('livewire.accounts.entry-type', ['type' => $v->type])</td>
                                            <td class="px-3 py-2.5 align-top">{{ $v->narration ?? '—' }}</td>
                                            <td class="t-num px-3 py-2.5 text-right align-top whitespace-nowrap">{{ \App\Support\Fees\Money::rupees((float) $v->total_amount) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </x-card>
            @endif

            <div>
                <h2 class="t-title text-xl">{{ $table['title'] }}</h2>
                <p class="t-label mt-1 text-ink-muted">{{ $table['period'] }}</p>
            </div>

            <section class="grid grid-cols-1 gap-3 sm:grid-cols-2 sm:gap-6 xl:grid-cols-4" aria-label="{{ __('In figures') }}">
                @foreach ($table['summary'] as $tile)
                    @php
                        $value = $tile['amount'] !== null
                            ? \App\Support\Fees\Money::rupees((float) $tile['amount']).($tile['side'] ? ' '.$tile['text'] : '')
                            : $tile['text'];
                        // Only a check carries a status: a deficit is a figure, not a fault.
                        $status = $tile['amount'] === null ? match ($tile['tone']) { 'success' => 'ok', 'error' => 'danger', default => null } : null;
                    @endphp
                    <x-stat :accent="['copper', 'amber', 'stone', 'ink', 'copper'][$loop->index] ?? 'copper'" :label="$tile['label']" :value="$value" :index="$loop->index"
                        :status="$status" :meta="$status === 'ok' ? __('In order') : ($status === 'danger' ? __('Needs a look') : null)"
                        :note="$this->tileNote($tile['label'])" />
                @endforeach
            </section>

            @if ($tree || $report === 'group')
                <div class="flex flex-wrap items-center gap-3">
                    @if ($tree)
                        <x-button size="sm" variant="ghost" x-on:click="detailed = ! detailed" x-bind:aria-pressed="detailed ? 'true' : 'false'" aria-keyshortcuts="Alt+F1">
                            <span x-text="detailed ? @js(__('Fold the groups')) : @js(__('Open every group'))">{{ __('Open every group') }}</span>
                            <span class="text-ink-muted">Alt+F1</span>
                        </x-button>
                    @endif
                    @if ($report === 'group')
                        <x-button size="sm" variant="ghost" wire:click="groupVouchers">{{ __('Group vouchers') }}</x-button>
                    @endif
                </div>
            @endif

            {{-- Shortcuts: one press scrolls to a main heading in the table. --}}
            @if ($jumps !== [])
                <nav class="flex flex-col gap-2" aria-label="{{ __('Go to a heading') }}" dusk="report-jumps">
                    <p class="t-overline text-ink-muted">{{ __('Go to') }}</p>
                    <div class="grid grid-cols-12 gap-3">
                        @foreach ($jumps as $jump)
                            <button type="button" wire:key="jump-{{ $jump['row'] }}" x-on:click="jump('row-t-{{ $jump['row'] }}')"
                                class="t-label col-span-6 border border-copper px-3 py-2.5 text-center text-sm text-copper-text transition-colors hover:bg-copper hover:text-ink-invert lg:col-span-3">{{ $jump['label'] }}</button>
                        @endforeach
                    </div>
                </nav>
            @endif

            @if (! empty($table['tform']))
                {{-- Tally's two sides: left and right from 1024 up, one under
                     the other below it. Each side folds on its own. --}}
                @foreach ($table['tform'] as $p => $part)
                    <div class="grid grid-cols-1 gap-6 lg:grid-cols-2" wire:key="part-{{ $report }}-{{ $p }}">
                        @foreach (['left', 'right'] as $sideKey)
                            @php $side = $part[$sideKey]; @endphp
                            <x-card tone="raised" accent="amber" :lift="false" class="flex min-w-0 flex-col [&>div]:flex [&>div]:flex-1 [&>div]:flex-col">
                                <div class="-m-6 flex flex-1 flex-col">
                                    <div class="overflow-x-auto">
                                        <table class="w-full min-w-[20rem] border-collapse text-body">
                                            <thead>
                                                <tr class="bg-surface-sunk text-left">
                                                    <th scope="col" class="t-overline sticky left-0 z-10 bg-surface-sunk px-3 py-3 pl-6 font-medium text-ink-muted">{{ $side['label'] }}</th>
                                                    <th scope="col" class="t-overline px-3 py-3 text-right font-medium whitespace-nowrap text-ink-muted">{{ __('Amount') }}</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @include('livewire.accounts.report-rows', ['rows' => $side['rows'], 'columns' => $table['columns'], 'prefix' => $p.$sideKey])
                                            </tbody>
                                        </table>
                                        @if ($side['rows'] === [])
                                            <p class="px-6 py-4 text-sm text-ink-muted">{{ __('Nothing on this side in these dates.') }}</p>
                                        @endif
                                    </div>
                                    <div class="mt-auto flex items-baseline justify-between gap-4 border-t border-t-line bg-surface-sunk px-6 py-3 font-semibold text-ink">
                                        <span>{{ __('Total') }}</span>
                                        <span class="t-num whitespace-nowrap">{{ \App\Support\Fees\Money::rupees((float) $side['total']) }}</span>
                                    </div>
                                </div>
                            </x-card>
                        @endforeach
                    </div>
                @endforeach
            @else
            {{-- One table for every other report. Financial statements do not
                 stack into cards: below 768 the table scrolls inside its own
                 box with the first column pinned, and the page itself never
                 scrolls sideways (ADR-018). --}}
            <x-card tone="raised" accent="amber" :lift="false">
                <div class="-m-6">
                <div class="overflow-x-auto">
                    <table @class([
                        'w-full border-collapse text-body',
                        'min-w-[72rem]' => in_array($report, ['monthly', 'columnar', 'cashflow', 'payables', 'receivables'], true),
                        'min-w-[52rem]' => in_array($report, ['cash', 'bank', 'ledger', 'group-vouchers', 'group'], true),
                        'min-w-[30rem]' => ! in_array($report, ['monthly', 'columnar', 'cashflow', 'payables', 'receivables', 'cash', 'bank', 'ledger', 'group-vouchers', 'group'], true),
                    ])>
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                @foreach ($table['columns'] as $col)
                                    <th scope="col" @class([
                                        't-overline px-3 py-3 font-medium whitespace-nowrap text-ink-muted',
                                        'sticky left-0 z-10 bg-surface-sunk pl-6' => $loop->first,
                                        'text-right' => $col['align'] === 'right',
                                    ])>{{ $col['label'] }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @include('livewire.accounts.report-rows', ['rows' => $table['rows'], 'columns' => $table['columns'], 'prefix' => 't'])
                        </tbody>
                    </table>
                </div>
                @if ($lines !== null && $lines->total() === 0)
                    <p class="px-6 py-6 text-sm text-ink-muted">{{ $searching ? __('No entries match ":term" in these dates.', ['term' => trim($search)]) : __('No vouchers in these dates.') }}</p>
                @endif
                @if ($searching)
                    {{-- The opening, totals and closing lines are the books' own
                         figures; only the lines between them are narrowed. --}}
                    <p class="t-label border-t border-line-soft px-6 py-4 text-ink-muted" role="status">
                        {{ __('Filtered: :count entries match ":term". Opening, totals and closing are for all entries in these dates.', ['count' => $lines?->total() ?? 0, 'term' => trim($search)]) }}
                    </p>
                @endif
                @if ($lines !== null && $lines->hasPages())
                    <div class="border-t border-line-soft px-6 py-5">{{ $lines->links() }}</div>
                @endif
                </div>
            </x-card>
            @endif
        </div>
    @endif
</div>

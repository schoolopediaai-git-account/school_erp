{{--
 | Fee collection summary: one row per student for a session. Each one-time
 | head (from Fee setup, never fixed here) shows paid and balance; each
 | instalment shows paid, balance, concession, waive off and late fee; then
 | payable, concession, waive off, adjusted on TC, RTE claim, paid and balance
 | - every figure FeeStandingFigures', the same as Fee collection head-wise.
 |
 | A wide table by nature, so it scrolls sideways with the student pinned on
 | the left at every width - stacking forty columns into a card would be
 | unreadable. The total row is the whole list, not the page on screen.
 | A zero reads "–" so the money stands out.
--}}
@php
    use App\Services\FeeStandingFigures;
    use App\Support\Fees\Money;

    $cell = fn (float $v) => $v > 0.004 ? Money::group($v) : '–';
    // A balance below zero (more came in than was payable) keeps its minus.
    $signed = fn (float $v) => abs($v) > 0.004 ? ($v < 0 ? '−' : '').Money::group(abs($v)) : '–';
@endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Fee collection summary')"
        :subtitle="__('Each student’s fees for the session: one-time fees, every instalment paid, balance, concession, waive off and late fee, and what is left to pay.')"
    >
        <x-slot:actions>
            {{-- Straight to the TC fee adjustments report (owner, 2026-11-19). --}}
            <x-button href="{{ route('reports.fees.tc-adjustments') }}" wire:navigate variant="secondary" dusk="tc-adjustments-link">{{ __('TC fee adjustments') }}</x-button>
            @if ($report['rows'] !== [])
                <x-button wire:click="export" variant="ghost" wire:loading.attr="disabled" wire:target="export">
                    <span wire:loading.remove wire:target="export">{{ __('Export to Excel') }}</span>
                    <span wire:loading wire:target="export">{{ __('Preparing…') }}</span>
                </x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    {{-- ----------------------------------------------------------- filters --}}
    <x-filter-card>
        <x-filter-card.field>
            <x-form.select name="session" :label="__('Session')" wire:model.live="session" :options="$sessions" required />
        </x-filter-card.field>
        {{-- Paid and Balance count the receipts between these dates, as on Fee collection head-wise. --}}
        <x-filter-card.field date>
            <x-form.date name="from" :label="__('From')" :value="$from" range="any" required wire:model.live="from" />
        </x-filter-card.field>
        <x-filter-card.field date>
            <x-form.date name="to" :label="__('To')" :value="$to" range="any" required wire:model.live="to" />
        </x-filter-card.field>
        {{-- Several classes may be ticked at once; none is every class. --}}
        <x-filter-card.field>
            <x-form.multi-pick
                name="class" :label="__('Class')" wire:model="class" :live="true"
                :options="$classes" :placeholder="__('All classes')" :all-label="__('Tick every class')"
            />
        </x-filter-card.field>
        {{-- A section belongs to one class, so it waits for exactly one. --}}
        <x-filter-card.field>
            <x-form.select
                name="section" :label="__('Section')" wire:model.live="section"
                :options="$sections"
                :placeholder="match (count($class)) { 0 => __('Pick a class first'), 1 => __('All sections'), default => __('All sections of these classes') }"
                :disabled="count($class) !== 1"
            />
        </x-filter-card.field>
        <x-filter-card.field>
            <x-form.select
                name="students" :label="__('Students')" wire:model.live="students"
                :options="$studentTypes" :keyed="true" required dusk="filter-students"
            />
        </x-filter-card.field>
        @if ($companies !== [])
            <x-filter-card.field>
                <x-form.select
                    name="company" :label="__('School')" wire:model.live="company"
                    :options="$companies" :keyed="true" :placeholder="__('All schools')" dusk="filter-company"
                />
            </x-filter-card.field>
        @endif
        <x-filter-card.field wide>
            <x-form.field
                name="search" :label="__('Search')" wire:model.live.debounce.400ms="search"
                placeholder="{{ __('Name or admission number') }}"
            />
        </x-filter-card.field>
    </x-filter-card>

    {{-- ------------------------------------------------------------ figures --}}
    @if ($report['rows'] !== [])
        {{-- Every figure FeeStandingFigures', with the same note as on Fee collection head-wise. --}}
        @php $t = $report['totals']; @endphp
        <div class="grid grid-cols-2 gap-4 md:grid-cols-4 xl:grid-cols-7">
            <x-stat
                :label="__('Payable')"
                :value="Money::rupees($t['payable'], false)"
                :meta="trans_choice('{1}1 student|[2,*]:count students', count($report['rows']), ['count' => number_format(count($report['rows']))])"
                :note="FeeStandingFigures::note('payable')"
                accent="ink" :index="0" dusk="card-payable"
            />
            <x-stat :label="__('Concession')" :value="Money::rupees($t['concession'], false)" :note="FeeStandingFigures::note('concession')"
                accent="stone" :index="1" :click="'pickCard(\'concession\')'" :picked="$card === 'concession'" class="u-lift" dusk="card-concession" />
            <x-stat :label="__('Waive off')" :value="Money::rupees($t['waiver'], false)" :note="FeeStandingFigures::note('waiver')"
                accent="stone" :index="2" :click="'pickCard(\'waiver\')'" :picked="$card === 'waiver'" class="u-lift" dusk="card-waiver" />
            <x-stat :label="__('Adjusted on TC')" :value="Money::rupees($t['tc'], false)" :note="FeeStandingFigures::note('tc')" accent="stone" :index="3"
                :href="route('reports.fees.tc-adjustments')" dusk="card-tc" />
            <x-stat :label="__('RTE claim')" :value="Money::rupees($t['rte'], false)" :note="FeeStandingFigures::note('rte')" accent="stone" :index="4" dusk="card-rte" />
            <x-stat :label="__('Paid')" :value="Money::rupees($t['paid'], false)" :note="FeeStandingFigures::note('paid')"
                accent="copper" :index="5" :click="'pickCard(\'paid\')'" :picked="$card === 'paid'" class="u-lift" dusk="card-paid" />
            <x-stat :label="__('Balance')" :value="($t['balance'] < 0 ? '−' : '').Money::rupees(abs($t['balance']), false)" :note="FeeStandingFigures::note('balance')"
                accent="amber" :index="6" :click="'pickCard(\'balance\')'" :picked="$card === 'balance'" class="u-lift" dusk="card-balance" />
        </div>
    @endif

    {{-- -------------------------------------------------------------- list --}}
    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0 scroll-mt-20" id="card-list">
        <x-card-filter-chip :label="$this->cardLabel()" class="mb-4" />
        <div class="mb-5 flex flex-wrap items-end justify-between gap-3 border-b border-line-soft pb-4">
            <p class="text-lead text-ink">
                {{ $studentTypes[$students] }}
                <span class="t-num ml-2 text-ink-muted">{{ $sessions[$session] ?? '' }}</span>
                @if ($from !== '' && $to !== '')
                    <span class="t-num ml-2 text-ink-muted">{{ \Illuminate\Support\Carbon::parse($from)->format('d/m/Y') }} – {{ \Illuminate\Support\Carbon::parse($to)->format('d/m/Y') }}</span>
                @endif
            </p>
            <div class="w-32">
                <x-rows-per-page :options="$pageSizes" />
            </div>
        </div>

        @if ($list['rows'] === [])
            <div class="px-2 py-12 text-center">
                @if ($report['rows'] !== [] && $this->cardLabel())
                    <p class="text-lead text-ink">{{ __('Nothing under :card for these filters.', ['card' => $this->cardLabel()]) }}</p>
                @else
                    <p class="text-lead text-ink">{{ __('No students to show') }}</p>
                    <p class="mt-1 text-body text-ink-muted">{{ __('Try another session or class, or clear the filters.') }}</p>
                @endif
            </div>
        @else
            <div class="overflow-x-auto md:-mx-6">
                <table class="w-full border-collapse text-body">
                    <thead>
                        {{-- Group headings: each one-time head, each instalment. --}}
                        <tr class="border-b border-line-soft bg-surface-sunk text-left">
                            <th rowspan="2" class="t-overline sticky left-0 z-10 min-w-52 bg-surface-sunk px-4 py-3 align-bottom text-ink-muted">{{ __('Student') }}</th>
                            <th rowspan="2" class="t-overline px-2.5 py-3 align-bottom text-ink-muted">{{ __('Board') }}</th>
                            <th rowspan="2" class="t-overline px-2.5 py-3 align-bottom text-ink-muted">{{ __('Class') }}</th>
                            @foreach ($report['heads'] as $head)
                                <th colspan="2" class="t-overline border-l border-line-soft px-2.5 pt-3 pb-1 text-center whitespace-nowrap text-ink">{{ $head['name'] }}</th>
                            @endforeach
                            @foreach ($report['instalments'] as $instalment)
                                <th colspan="{{ count($parts) }}" class="t-overline border-l border-line-soft px-2.5 pt-3 pb-1 text-center whitespace-nowrap text-ink">
                                    {{ $instalment['label'] }}
                                    @if ($instalment['hint'] !== '')
                                        <span class="t-num ml-1 font-normal text-ink-muted">{{ $instalment['hint'] }}</span>
                                    @endif
                                </th>
                            @endforeach
                            <th colspan="7" class="t-overline border-l border-line px-2.5 pt-3 pb-1 text-center text-ink">{{ __('Session total') }}</th>
                        </tr>
                        <tr class="border-b border-line bg-surface-sunk text-right">
                            @foreach ($report['heads'] as $head)
                                <th class="t-overline border-l border-line-soft px-2.5 pb-3 text-ink-muted">{{ $parts['paid'] }}</th>
                                <th class="t-overline px-2.5 pb-3 text-ink-muted">{{ $parts['balance'] }}</th>
                            @endforeach
                            @foreach ($report['instalments'] as $instalment)
                                @foreach ($parts as $label)
                                    <th @class(['t-overline px-2.5 pb-3 text-ink-muted', 'border-l border-line-soft' => $loop->first])>{{ $label }}</th>
                                @endforeach
                            @endforeach
                            <th class="t-overline border-l border-line px-2.5 pb-3 text-ink-muted">{{ __('Payable') }}</th>
                            <th class="t-overline px-2.5 pb-3 text-ink-muted">{{ __('Concession') }}</th>
                            <th class="t-overline px-2.5 pb-3 text-ink-muted">{{ __('Waive off') }}</th>
                            <th class="t-overline px-2.5 pb-3 text-ink-muted">{{ __('Adjusted on TC') }}</th>
                            <th class="t-overline px-2.5 pb-3 text-ink-muted">{{ __('RTE claim') }}</th>
                            <th class="t-overline px-2.5 pb-3 text-ink-muted">{{ __('Paid') }}</th>
                            <th class="t-overline px-4 pb-3 text-ink-muted">{{ __('Balance') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($page as $row)
                            <tr class="u-row border-b border-line-soft last:border-0" wire:key="student-{{ $row['student']->id }}">
                                <th scope="row" class="sticky left-0 z-10 bg-surface-raised px-4 py-3 text-left font-normal">
                                    <span class="flex min-w-0 items-center">
                                        <a href="{{ route('fees.student', $row['student']->id) }}" wire:navigate class="truncate font-medium whitespace-nowrap text-ink underline-offset-4 hover:underline">{{ $row['student']->fullName() }}</a>
                                        <x-rte-badge :student="$row['student']" class="ml-1 shrink-0" />
                                    </span>
                                    <span class="t-num block text-sm whitespace-nowrap text-ink-muted">{{ $row['student']->admission_no }}</span>
                                </th>
                                {{-- Shown on this report (owner, 2026-12-06), unlike the ERP's other lists. --}}
                                <td class="px-2.5 py-3 whitespace-nowrap">{{ $row['student']->lookupLabel('board_code') ?? '—' }}</td>
                                <td class="px-2.5 py-3 whitespace-nowrap">
                                    {{ $row['enrollment']->schoolClass?->name }}@if ($row['enrollment']->section) - {{ $row['enrollment']->section->name }}@endif
                                </td>
                                @foreach ($report['heads'] as $head)
                                    @php $h = $row['heads'][$head['id']] ?? []; @endphp
                                    <td class="t-num border-l border-line-soft px-2.5 py-3 text-right whitespace-nowrap">{{ $cell($h['paid'] ?? 0) }}</td>
                                    <td @class(['t-num px-2.5 py-3 text-right whitespace-nowrap', 'text-error' => ($h['balance'] ?? 0) > 0.004])>{{ $signed($h['balance'] ?? 0) }}</td>
                                @endforeach
                                @foreach ($report['instalments'] as $instalment)
                                    @php $i = $row['instalments'][$instalment['key']] ?? []; @endphp
                                    @foreach (array_keys($parts) as $part)
                                        <td @class([
                                            't-num px-2.5 py-3 text-right whitespace-nowrap',
                                            'border-l border-line-soft' => $loop->first,
                                            'text-error' => $part === 'balance' && ($i['balance'] ?? 0) > 0.004,
                                            'text-ink-muted italic' => in_array($part, ['concession', 'waiver'], true) && ($i[$part] ?? 0) > 0.004,
                                        ])>{{ $part === 'balance' ? $signed($i[$part] ?? 0) : $cell($i[$part] ?? 0) }}</td>
                                    @endforeach
                                @endforeach
                                <td class="t-num border-l border-line px-2.5 py-3 text-right whitespace-nowrap">{{ $cell($row['payable']) }}</td>
                                <td class="t-num px-2.5 py-3 text-right whitespace-nowrap text-ink-muted italic">{{ $cell($row['concession']) }}</td>
                                <td class="t-num px-2.5 py-3 text-right whitespace-nowrap text-ink-muted italic">{{ $cell($row['waiver']) }}</td>
                                <td class="t-num px-2.5 py-3 text-right whitespace-nowrap text-ink-muted italic">{{ $cell($row['tc']) }}</td>
                                <td class="t-num px-2.5 py-3 text-right whitespace-nowrap text-ink-muted italic">{{ $cell($row['rte']) }}</td>
                                <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink">{{ $cell($row['paid']) }}</td>
                                <td @class(['t-num px-4 py-3 text-right font-medium whitespace-nowrap', 'text-error' => $row['balance'] > 0.004])>{{ $signed($row['balance']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    {{-- Every student on the list, not just this page. --}}
                    <tfoot>
                        @php $t = $list['totals']; @endphp
                        <tr class="border-t border-line bg-surface-sunk font-medium text-ink">
                            <th scope="row" colspan="3" class="t-overline sticky left-0 z-10 bg-surface-sunk px-4 py-3 text-left text-ink-muted">{{ __('Total (all pages)') }}</th>
                            @foreach ($report['heads'] as $head)
                                <td class="t-num border-l border-line-soft px-2.5 py-3 text-right whitespace-nowrap">{{ $cell($t['heads'][$head['id']]['paid'] ?? 0) }}</td>
                                <td class="t-num px-2.5 py-3 text-right whitespace-nowrap">{{ $signed($t['heads'][$head['id']]['balance'] ?? 0) }}</td>
                            @endforeach
                            @foreach ($report['instalments'] as $instalment)
                                @foreach (array_keys($parts) as $part)
                                    <td @class(['t-num px-2.5 py-3 text-right whitespace-nowrap', 'border-l border-line-soft' => $loop->first])>{{ $part === 'balance' ? $signed($t['instalments'][$instalment['key']][$part] ?? 0) : $cell($t['instalments'][$instalment['key']][$part] ?? 0) }}</td>
                                @endforeach
                            @endforeach
                            <td class="t-num border-l border-line px-2.5 py-3 text-right whitespace-nowrap">{{ $cell($t['payable']) }}</td>
                            <td class="t-num px-2.5 py-3 text-right whitespace-nowrap italic">{{ $cell($t['concession']) }}</td>
                            <td class="t-num px-2.5 py-3 text-right whitespace-nowrap italic">{{ $cell($t['waiver']) }}</td>
                            <td class="t-num px-2.5 py-3 text-right whitespace-nowrap italic">{{ $cell($t['tc']) }}</td>
                            <td class="t-num px-2.5 py-3 text-right whitespace-nowrap italic">{{ $cell($t['rte']) }}</td>
                            <td class="t-num px-2.5 py-3 text-right whitespace-nowrap">{{ $cell($t['paid']) }}</td>
                            <td class="t-num px-4 py-3 text-right whitespace-nowrap">{{ $signed($t['balance']) }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            <p class="mt-4 text-sm text-ink-muted">{{ __('Payable is fees + late fee − concession − waive off for the whole session; dues closed on TC and the RTE claim are not taken off. Paid is the money received on receipts between these dates, incl. late fee, advance and LWTC receipts; cancelled receipts are not counted. An instalment’s Paid is what came in for it in these dates; advance and LWTC money are in the student’s Paid but under no instalment. Balance is Payable − fees and late fee received in these dates; it shows a minus when more came in. Concession and waive off are not money received. Late fee is the late fee charged. The same figures as Fee collection head-wise.') }}</p>

            @if ($page->hasPages())
                <div class="mt-6 overflow-x-auto border-t border-line-soft pt-5">
                    {{ $page->onEachSide(0)->links() }}
                </div>
            @endif
        @endif
    </x-card>
</div>

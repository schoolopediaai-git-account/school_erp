{{--
 | Fee collection head-wise: the money received between two dates, one column
 | per fee head, then Payable, Concession, Waive off, Paid and Balance
 | (FeeStandingFigures, the same figures as the Fee collection summary). Student-wise lists every student
 | under their class and section with a subtotal row; Class-wise and Student
 | type-wise show only the subtotals.
 |
 | A wide table, so it scrolls sideways with the first column pinned. A zero
 | reads "–" so the money stands out.
--}}
@php
    use App\Services\FeeStandingFigures;
    use App\Support\Fees\Money;

    $cell = fn (float $v) => $v > 0.004 ? Money::group($v) : '–';
    $t = $report['totals'];
    // Columns after the fee heads: late fee, advance, (LWTC x3), payable,
    // concession, waive off, paid, balance, receipts.
    $lwtc = $report['has_lwtc'] ?? false;
    $moneyCols = count($report['heads']) + 8 + ($lwtc ? 3 : 0);
    $students = $by === 'students';
    $byType = $by === 'types';
    // Type-wise and Class-wise pin their first three columns: name, total
    // students, paid students.
    $pinned = ! $students;
@endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Fee collection head-wise')"
        :subtitle="__('Money received in these dates by fee head, with what is payable and what is left. Click a type for its classes, and a class for its students.')"
    >
        <x-slot:actions>
            <x-button href="{{ route('reports.fees.collection', array_filter(['from' => $range['from'], 'to' => $range['to'], 'class' => $range['class_id'], 'section' => $range['section_id']])) }}" wire:navigate variant="secondary">{{ __('Receipts list') }}</x-button>
            @if ($report['groups'] !== [])
                <x-button wire:click="export" variant="ghost" wire:loading.attr="disabled" wire:target="export" dusk="export">
                    <span wire:loading.remove wire:target="export">{{ __('Export to Excel') }}</span>
                    <span wire:loading wire:target="export">{{ __('Preparing…') }}</span>
                </x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    {{-- ----------------------------------------------------------- filters --}}
    <x-filter-card>
        <x-filter-card.field date>
            <x-form.date name="from" :label="__('From')" :value="$from" range="any" required wire:model.live="from" />
        </x-filter-card.field>
        <x-filter-card.field date>
            <x-form.date name="to" :label="__('To')" :value="$to" range="any" required wire:model.live="to" />
        </x-filter-card.field>
        <x-filter-card.field wide>
            <x-form.field
                name="search" :label="__('Search')" wire:model.live.debounce.400ms="search"
                placeholder="{{ __('Name or admission number') }}"
            />
        </x-filter-card.field>
        <x-filter-card.field>
            <x-form.select
                name="class" :label="__('Class')" wire:model.live="class"
                :options="$classes" :placeholder="__('All classes')"
            />
        </x-filter-card.field>
        <x-filter-card.field>
            <x-form.select
                name="section" :label="__('Section')" wire:model.live="section"
                :options="$sections"
                :placeholder="$class ? __('All sections') : __('Pick a class first')"
                :disabled="! $class"
            />
        </x-filter-card.field>
        <x-filter-card.field>
            <x-form.select
                name="mode" :label="__('Payment mode')" wire:model.live="mode"
                :options="$modes" :keyed="true" :placeholder="__('Every mode')"
            />
        </x-filter-card.field>
        <x-filter-card.field>
            <x-form.select
                name="students" :label="__('Students')" wire:model.live="students"
                :options="$studentChoices" :keyed="true" required dusk="filter-students"
            />
        </x-filter-card.field>
        <x-filter-card.field>
            <x-form.select
                name="type" :label="__('Student type')" wire:model.live="type"
                :options="$filterTypes" :keyed="true" :placeholder="__('All types')" dusk="filter-type"
            />
        </x-filter-card.field>
        {{-- No view picker (owner, 2026-11-24): the report opens type-wise;
             a type opens its classes, a class its students. --}}
        @if ($companies !== [])
            <x-filter-card.field>
                <x-form.select
                    name="company" :label="__('School')" wire:model.live="company"
                    :options="$companies" :keyed="true" :placeholder="__('All schools')" dusk="filter-company"
                />
            </x-filter-card.field>
        @endif
    </x-filter-card>

    {{-- ------------------------------------------------------------ figures --}}
    {{-- Every figure FeeStandingFigures', with the same note as on the Fee collection summary. --}}
    @if ($report['groups'] !== [])
        <div class="grid grid-cols-2 gap-4 md:grid-cols-3 xl:grid-cols-6">
            <x-stat :label="__('Payable')" :value="Money::rupees($t['payable'], false)" :meta="__('Whole session')"
                :note="FeeStandingFigures::note('payable')" accent="ink" :index="0" dusk="card-payable" />
            <x-stat :label="__('Concession')" :value="Money::rupees($t['concession'], false)"
                :note="FeeStandingFigures::note('concession')" accent="stone" :index="1" dusk="card-concession" />
            <x-stat :label="__('Waive off')" :value="Money::rupees($t['waiver'], false)"
                :note="FeeStandingFigures::note('waiver')" accent="stone" :index="2" dusk="card-waiver" />
            <x-stat
                :label="__('Paid')" :value="Money::rupees($t['total'], false)"
                :meta="trans_choice('{1}1 receipt|[2,*]:count receipts', $t['receipts'], ['count' => number_format($t['receipts'])])"
                :note="FeeStandingFigures::note('paid')"
                accent="copper" :index="3" dusk="card-paid"
            />
            <x-stat :label="__('Balance')" :value="($t['balance'] < 0 ? '−' : '').Money::rupees(abs($t['balance']), false)"
                :note="FeeStandingFigures::note('balance')" accent="amber" :index="4" dusk="card-balance" />
            <x-stat
                :label="__('Students')" :value="number_format($t['strength'])"
                :meta="__(':n paid in these dates', ['n' => number_format($t['students'])])"
                :note="FeeStandingFigures::note('students')"
                accent="stone" :index="5" dusk="card-students"
            />
        </div>
    @endif

    {{-- ------------------------------------------- where you are + the tabs --}}
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-3">
            <p class="text-lead text-ink">
                {{ $views[$by] }}
                @if (! $byType && $type !== '')
                    <span class="text-ink-muted">·</span> {{ $types[$type] ?? '' }}
                @endif
                @if ($students && $class)
                    <span class="text-ink-muted">·</span> {{ $classes[$class] ?? '' }}@if ($section) / {{ $sections[$section] ?? '' }}@endif
                @endif
                <span class="t-num ml-2 text-ink-muted">{{ \Illuminate\Support\Carbon::parse($range['from'])->format('d/m/Y') }} – {{ \Illuminate\Support\Carbon::parse($range['to'])->format('d/m/Y') }}</span>
            </p>
            @if ($students && $class)
                <x-button wire:click="allClasses" variant="ghost" size="sm" dusk="all-classes">← {{ __('All classes') }}</x-button>
            @elseif ($by === 'classes' && $type !== '')
                <x-button wire:click="allTypes" variant="ghost" size="sm" dusk="all-types">← {{ __('All student types') }}</x-button>
            @endif
        </div>

        {{-- Table or Graph: the same figures and the same drill-down. --}}
        <div class="flex" role="tablist" aria-label="{{ __('View') }}">
            @foreach (['table' => __('Table'), 'graph' => __('Graph')] as $key => $text)
                <x-button size="sm" :variant="$tab === $key ? 'primary' : 'ghost'" :active="$tab === $key"
                    role="tab" aria-selected="{{ $tab === $key ? 'true' : 'false' }}"
                    wire:click="showTab('{{ $key }}')" class="-ml-px first:ml-0" dusk="tab-{{ $key }}">{{ $text }}</x-button>
            @endforeach
        </div>
    </div>

    {{-- Student by student is always the table, on either tab (owner, 2026-11-24). --}}
    @if ($tab === 'graph' && ! $students)
        {{-- -------------------------------------------------------- graph --}}
        @if ($groups === [])
            <x-card :lift="false" tone="raised" accent="copper">
                <div class="px-2 py-12 text-center">
                    <p class="text-lead text-ink">{{ __('No students to show') }}</p>
                    <p class="mt-1 text-body text-ink-muted">{{ __('Try another class or Students choice, or clear the filters.') }}</p>
                </div>
            </x-card>
        @else
            @php
                $share = $grand['payable'] > 0.004 ? min(100, (int) round(($grand['received_fee'] + $grand['received_fine']) / $grand['payable'] * 100)) : null;
                $count = count($charts['collection']['categories']);
                $tall = max(280, 30 * $count + 70);
                $clickHint = $byType ? __('Click a bar to see that type class by class.') : __('Click a bar to see that class student by student.');
            @endphp

            <div class="grid grid-cols-2 gap-4 lg:grid-cols-4" dusk="graph-figures">
                <x-stat :label="__('Payable')" :value="Money::rupees($grand['payable'], false)" :note="FeeStandingFigures::note('payable')" accent="ink" :index="0" />
                <x-stat :label="__('Paid')" :value="Money::rupees($grand['total'], false)" :note="FeeStandingFigures::note('paid')" accent="copper" :index="1" />
                <x-stat :label="__('Balance')" :value="($grand['balance'] < 0 ? '−' : '').Money::rupees(abs($grand['balance']), false)" :note="FeeStandingFigures::note('balance')" accent="amber" :index="2" />
                <x-stat :label="__('Paid share')" :value="$share !== null ? $share.'%' : '–'" :meta="__('Of Payable')" :note="FeeStandingFigures::note('share')" :progress="$share" accent="stone" :index="3" />
            </div>

            <div class="grid min-w-0 gap-6 lg:grid-cols-2"
                x-on:chart-click="$wire.chartClick($event.detail.chart, $event.detail.id)">
                <x-chart class="lg:col-span-2" key="collection" :kind="$count > 8 ? 'hbars' : 'bars'"
                    :spec="$charts['collection']" :height="$count > 8 ? $tall : 340"
                    :title="__('Paid and balance')"
                    :caption="trim(__('Each bar is the Payable: the fees and late fee paid in these dates, and the balance.').' '.($clickHint ?? ''))"
                    :empty="__('Nothing payable or paid here.')" />

                @if ($charts['students'] !== null)
                    <x-chart key="students" :kind="$count > 8 ? 'hbars' : 'bars'" :spec="$charts['students']"
                        :height="$count > 8 ? $tall : 300"
                        :title="__('Total and paid students')"
                        :caption="trim(__('How many students there are, and how many paid in these dates.').' '.($clickHint ?? ''))"
                        :empty="__('No students here.')" />
                @endif

                <x-chart key="heads" kind="donut" :spec="$charts['heads']" :height="300"
                    :class="$charts['students'] === null ? 'lg:col-span-2' : ''"
                    :title="__('Received by fee head')"
                    :caption="__('The fees and late fee received in these dates, head by head.')"
                    :empty="__('No fees received.')" />
            </div>
        @endif
    @else
    {{-- -------------------------------------------------------------- table --}}
    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
        @if ($groups === [])
            <div class="px-2 py-12 text-center">
                <p class="text-lead text-ink">{{ __('No students to show') }}</p>
                <p class="mt-1 text-body text-ink-muted">{{ __('Try another class or Students choice, or clear the filters.') }}</p>
            </div>
        @else
            @if ($students)
                {{-- "Rows a page", as on the other lists (owner, 2026-12-06). --}}
                <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
                    <p class="t-num text-body text-ink-muted">{{ trans_choice('{1}1 student|[2,*]:count students', $paginator->total(), ['count' => number_format($paginator->total())]) }}</p>
                    <div class="w-32">
                        <x-rows-per-page :options="$pageSizes" />
                    </div>
                </div>
            @endif
            <div class="overflow-x-auto md:-mx-6">
                <table class="w-full border-collapse text-body" dusk="head-wise-table">
                    <thead>
                        <tr class="border-b border-line bg-surface-sunk text-right">
                            @if ($students)
                                <th class="t-overline sticky left-0 z-10 min-w-52 bg-surface-sunk px-4 py-3 text-left text-ink-muted">{{ __('Student') }}</th>
                                <th class="t-overline px-2.5 py-3 text-left text-ink-muted">{{ __('Roll no.') }}</th>
                                <th class="t-overline px-2.5 py-3 text-left text-ink-muted">{{ __('Type') }}</th>
                                <th class="t-overline px-2.5 py-3 text-left text-ink-muted">{{ __('Board') }}</th>
                            @else
                                <th class="t-overline sticky left-0 z-10 w-40 min-w-40 bg-surface-sunk px-4 py-3 text-left text-ink-muted">{{ $byType ? __('Student type') : __('Class') }}</th>
                                <th class="t-overline sticky left-40 z-10 w-28 min-w-28 bg-surface-sunk px-2.5 py-3 text-ink-muted">{{ __('Total students') }}</th>
                                <th class="t-overline sticky left-68 z-10 w-24 min-w-24 border-r border-line bg-surface-sunk px-2.5 py-3 text-ink-muted">{{ __('Paid students') }}</th>
                            @endif
                            @foreach ($report['heads'] as $head)
                                <th class="t-overline border-l border-line-soft px-2.5 py-3 whitespace-nowrap text-ink">{{ $head['name'] }}</th>
                            @endforeach
                            <th class="t-overline border-l border-line-soft px-2.5 py-3 whitespace-nowrap text-ink-muted">{{ __('Late fee') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Advance') }}</th>
                            @if ($lwtc)
                                {{-- LWTC: the amount due, what came in over these days, what is left on the last day. --}}
                                <th class="t-overline border-l border-line-soft px-2.5 py-3 whitespace-nowrap text-ink-muted">{{ __('LWTC due') }}</th>
                                <th class="t-overline px-2.5 py-3 whitespace-nowrap text-ink-muted">{{ __('LWTC paid') }}</th>
                                <th class="t-overline px-2.5 py-3 whitespace-nowrap text-ink-muted">{{ __('LWTC balance') }}</th>
                            @endif
                            {{-- Payable, the relief, what came in, what is left (FeeStandingFigures). --}}
                            <th class="t-overline border-l border-line px-2.5 py-3 whitespace-nowrap text-ink">{{ __('Payable') }}</th>
                            <th class="t-overline px-2.5 py-3 whitespace-nowrap text-ink-muted">{{ __('Concession') }}</th>
                            <th class="t-overline px-2.5 py-3 whitespace-nowrap text-ink-muted">{{ __('Waive off') }}</th>
                            <th class="t-overline px-2.5 py-3 whitespace-nowrap text-ink">{{ __('Paid') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink">{{ __('Balance') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Receipts') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($groups as $group)
                            @if ($students)
                                {{-- Class heading --}}
                                <tr class="border-b border-line-soft bg-surface-sunk/60" wire:key="class-{{ $group['key'] }}">
                                    <th scope="colgroup" colspan="{{ 4 + $moneyCols }}" class="t-overline sticky left-0 px-4 py-2 text-left text-ink">{{ __('Class') }} {{ $group['class'] }}@if ($group['continued'] ?? false) <span class="text-ink-muted">{{ __('(continued)') }}</span>@endif</th>
                                </tr>
                                @foreach ($group['rows'] as $row)
                                    <tr class="u-row border-b border-line-soft" wire:key="student-{{ $row['student']->id }}">
                                        <th scope="row" class="sticky left-0 z-10 bg-surface-raised px-4 py-3 text-left font-normal">
                                            <span class="flex min-w-0 items-center">
                                                <a href="{{ route('fees.student', $row['student']->id) }}" wire:navigate class="truncate font-medium whitespace-nowrap text-ink underline-offset-4 hover:underline">{{ $row['name'] }}</a>
                                                <x-rte-badge :student="$row['student']" class="ml-1 shrink-0" />
                                            </span>
                                            <span class="t-num block text-sm whitespace-nowrap text-ink-muted">{{ $row['admission_no'] }}</span>
                                        </th>
                                        <td class="t-num px-2.5 py-3 whitespace-nowrap text-ink-muted">{{ $row['roll_no'] !== '' ? $row['roll_no'] : '–' }}</td>
                                        <td class="px-2.5 py-3 text-sm whitespace-nowrap text-ink-muted">{{ $row['type_label'] }}</td>
                                        {{-- Shown on this report (owner, 2026-12-06), unlike the ERP's other lists. --}}
                                        <td class="px-2.5 py-3 text-sm whitespace-nowrap text-ink-muted">{{ $row['board'] }}</td>
                                        @foreach ($report['heads'] as $head)
                                            <td class="t-num border-l border-line-soft px-2.5 py-3 text-right whitespace-nowrap">{{ $cell($row['heads'][$head['key']] ?? 0) }}</td>
                                        @endforeach
                                        <td class="t-num border-l border-line-soft px-2.5 py-3 text-right whitespace-nowrap">{{ $cell($row['fine']) }}</td>
                                        <td class="t-num px-2.5 py-3 text-right whitespace-nowrap">{{ $cell($row['advance']) }}</td>
                            @if ($lwtc)
                                <td class="t-num border-l border-line-soft px-2.5 py-3 text-right whitespace-nowrap text-ink-muted">{{ $cell($row['lwtc_due'] ?? 0) }}</td>
                                <td class="t-num px-2.5 py-3 text-right whitespace-nowrap">{{ $cell($row['lwtc']) }}</td>
                                <td class="t-num px-2.5 py-3 text-right whitespace-nowrap">{{ $cell($row['lwtc_balance'] ?? 0) }}</td>
                            @endif
                                        @include('livewire.reports.partials.fee-standing-cells', ['f' => $row, 'cell' => $cell])
                                    </tr>
                                @endforeach
                            @endif

                            {{-- Class subtotal (the only row per class in Class-wise); Student-wise, under the class's last student. --}}
                            @continue($students && ! ($group['ends'] ?? true))
                            @php $g = $group['totals']; @endphp
                            <tr @class(['border-b font-medium text-ink', 'border-line bg-surface-sunk' => $students, 'u-row border-line-soft' => ! $students]) wire:key="total-{{ $group['key'] }}">
                                <th scope="row" @class(['sticky left-0 z-10 px-4 py-3 text-left', 'whitespace-nowrap' => $students, 'w-40 min-w-40' => $pinned, 'bg-surface-sunk t-overline text-ink-muted' => $students, 'bg-surface-raised' => ! $students])>
                                    @if ($byType)
                                        {{-- A type opens class by class, for that type only. --}}
                                        <button type="button" wire:click="drill('{{ $group['key'] }}')" class="text-left font-medium text-copper-text underline-offset-4 hover:underline" dusk="drill-{{ $group['key'] }}">{{ $group['class'] }}</button>
                                    @elseif (! $students && ! str_starts_with($group['key'], '0-'))
                                        {{-- A class opens student by student, for that class and section. --}}
                                        <button type="button" wire:click="drillClass('{{ $group['key'] }}')" class="text-left font-medium text-copper-text underline-offset-4 hover:underline" dusk="drill-class-{{ $group['key'] }}">{{ $group['class'] }}</button>
                                    @else
                                        {{ $students ? __('Total :class', ['class' => $group['class']]) : $group['class'] }}
                                    @endif
                                </th>
                                @if ($pinned)
                                    <td class="t-num sticky left-40 z-10 w-28 min-w-28 bg-surface-raised px-2.5 py-3 text-right whitespace-nowrap">{{ number_format($g['strength']) }}</td>
                                    <td class="t-num sticky left-68 z-10 w-24 min-w-24 border-r border-line bg-surface-raised px-2.5 py-3 text-right whitespace-nowrap">{{ number_format($g['students']) }}</td>
                                @else
                                    <td @class(['t-num px-2.5 py-3 whitespace-nowrap', 'text-right' => ! $students])>{{ $students ? '' : $g['students'] }}</td>
                                @endif
                                @if ($students)
                                    <td></td>
                                    <td></td>
                                @endif
                                @foreach ($report['heads'] as $head)
                                    <td class="t-num border-l border-line-soft px-2.5 py-3 text-right whitespace-nowrap">{{ $cell($g['heads'][$head['key']] ?? 0) }}</td>
                                @endforeach
                                <td class="t-num border-l border-line-soft px-2.5 py-3 text-right whitespace-nowrap">{{ $cell($g['fine']) }}</td>
                                <td class="t-num px-2.5 py-3 text-right whitespace-nowrap">{{ $cell($g['advance']) }}</td>
                            @if ($lwtc)
                                <td class="t-num border-l border-line-soft px-2.5 py-3 text-right whitespace-nowrap text-ink-muted">{{ $cell($g['lwtc_due'] ?? 0) }}</td>
                                <td class="t-num px-2.5 py-3 text-right whitespace-nowrap">{{ $cell($g['lwtc']) }}</td>
                                <td class="t-num px-2.5 py-3 text-right whitespace-nowrap">{{ $cell($g['lwtc_balance'] ?? 0) }}</td>
                            @endif
                                @include('livewire.reports.partials.fee-standing-cells', ['f' => $g, 'cell' => $cell])
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr class="border-t-2 border-line bg-surface-sunk font-semibold text-ink">
                            <th scope="row" class="t-overline sticky left-0 z-10 bg-surface-sunk px-4 py-3 text-left text-ink">{{ $pageCount > 1 ? __('Grand total (all pages)') : __('Grand total') }}</th>
                            @if ($pinned)
                                <td class="t-num sticky left-40 z-10 w-28 min-w-28 bg-surface-sunk px-2.5 py-3 text-right whitespace-nowrap">{{ number_format($grand['strength']) }}</td>
                                <td class="t-num sticky left-68 z-10 w-24 min-w-24 border-r border-line bg-surface-sunk px-2.5 py-3 text-right whitespace-nowrap">{{ number_format($grand['students']) }}</td>
                            @else
                                <td class="t-num px-2.5 py-3 text-right whitespace-nowrap">{{ $students ? '' : $grand['students'] }}</td>
                            @endif
                            @if ($students)
                                <td></td>
                                <td></td>
                            @endif
                            @foreach ($report['heads'] as $head)
                                <td class="t-num border-l border-line-soft px-2.5 py-3 text-right whitespace-nowrap">{{ $cell($grand['heads'][$head['key']] ?? 0) }}</td>
                            @endforeach
                            <td class="t-num border-l border-line-soft px-2.5 py-3 text-right whitespace-nowrap">{{ $cell($grand['fine']) }}</td>
                            <td class="t-num px-2.5 py-3 text-right whitespace-nowrap">{{ $cell($grand['advance']) }}</td>
                            @if ($lwtc)
                                <td class="t-num border-l border-line-soft px-2.5 py-3 text-right whitespace-nowrap text-ink-muted">{{ $cell($grand['lwtc_due'] ?? 0) }}</td>
                                <td class="t-num px-2.5 py-3 text-right whitespace-nowrap">{{ $cell($grand['lwtc']) }}</td>
                                <td class="t-num px-2.5 py-3 text-right whitespace-nowrap">{{ $cell($grand['lwtc_balance'] ?? 0) }}</td>
                            @endif
                            @include('livewire.reports.partials.fee-standing-cells', ['f' => $grand, 'cell' => $cell, 'dusk' => 'grand'])
                        </tr>
                    </tfoot>
                </table>
            </div>

            @if ($paginator->hasPages())
                <div class="mt-6 overflow-x-auto border-t border-line-soft pt-5">
                    {{ $paginator->onEachSide(0)->links() }}
                </div>
            @endif

            <p class="mt-4 text-sm text-ink-muted">{{ __('Payable is fees + late fee − concession − waive off for the whole session; dues closed on TC and the RTE claim are not taken off. Paid is the money received on receipts between these dates (and in the payment mode picked): fee heads, late fee, advance and LWTC paid. Cancelled receipts are left out. Balance is Payable − fees and late fee received in these dates; advance and LWTC paid are not taken off, and it shows a minus when more came in. LWTC due is the amount typed on LWTC students; LWTC balance is what is owed on the last day. Concession and waive off are not money received. The same figures as the Fee collection summary. Student type is today’s: LWTC, then TC taken, then RTE, else the admission type.') }}</p>
        @endif
    </x-card>
    @endif
</div>

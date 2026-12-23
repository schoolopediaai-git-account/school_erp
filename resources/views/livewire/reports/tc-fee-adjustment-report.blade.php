{{--
 | TC fee adjustments report: the dues closed because a student took a TC
 | without paying ("TC taken" on Collect fees).
 |
 | Built like Concessions and waivers: the same filter card, figure tiles and
 | header-filled table. The figures are the whole range, not the page on
 | screen, and so is the "Total (all pages)" line. An undone adjustment no
 | longer stands: it is hidden by default, and shown greyed - never counted -
 | when asked for.
--}}
@php use App\Support\Fees\Money; @endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('TC fee adjustments')"
        :subtitle="__('Fees closed when a student took a TC without paying. Undone ones are not counted in any total.')"
    >
        <x-slot:actions>
            @if ($summary['entries'] > 0 || $summary['undone'] > 0)
                <x-button wire:click="export" variant="ghost" size="sm" wire:loading.attr="disabled" wire:target="export">
                    <span wire:loading.remove wire:target="export">{{ __('Excel') }}</span>
                    <span wire:loading wire:target="export">{{ __('Preparing…') }}</span>
                </x-button>
                <x-button wire:click="printList" variant="ghost" size="sm" wire:loading.attr="disabled" wire:target="printList">
                    <span wire:loading.remove wire:target="printList">{{ __('Print') }}</span>
                    <span wire:loading wire:target="printList">{{ __('Preparing…') }}</span>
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
        <x-filter-card.field wide>
            <x-form.field
                name="search" :label="__('Search')" wire:model.live.debounce.400ms="search"
                placeholder="{{ __('Name or admission number') }}"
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

        <x-slot:footer>
            <x-form.checkbox name="undone" :label="__('Show undone')" wire:model.live="undone" />
        </x-slot:footer>
    </x-filter-card>

    {{-- -------------------------------------------------- whole session --}}
    {{-- The session's Payable, the same figure as on the Fee collection
         summary (FeeStandingFigures, owner 2026-12-15), and what TC closed
         of it. Whatever the filters. --}}
    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0" dusk="session-totals">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <p class="t-overline text-ink-muted">{{ __('Session :name — active students', ['name' => $session['session']]) }}</p>
            <a href="{{ route('reports.fees.summary') }}" wire:navigate class="text-sm text-copper-text underline underline-offset-4">{{ __('Same as Fee collection summary') }} →</a>
        </div>
        <div class="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-3">
            <div>
                <p class="text-sm text-ink-soft">{{ __('Payable') }}</p>
                <p class="t-num text-lead font-medium text-ink" dusk="session-payable">{{ Money::rupees($session['payable']) }}</p>
                <p class="text-sm text-ink-muted">{{ \App\Services\FeeStandingFigures::note('payable') }}</p>
            </div>
            <div>
                <p class="text-sm text-ink-soft">{{ __('Adjusted on TC') }}</p>
                <p class="t-num text-lead font-medium text-ink" dusk="session-adjusted">− {{ Money::rupees($session['adjusted']) }}</p>
                <p class="text-sm text-ink-muted">{{ trans_choice('{0}No students|{1}1 student|[2,*]:count students', $session['students'], ['count' => number_format($session['students'])]) }} · {{ \App\Services\FeeStandingFigures::note('tc') }}</p>
            </div>
            <div>
                <p class="text-sm text-ink-soft">{{ __('After TC adjustment') }}</p>
                <p class="t-num text-lead font-medium text-ink" dusk="session-after">{{ Money::rupees($session['after']) }}</p>
                <p class="text-sm text-ink-muted">{{ __('Payable − adjusted on TC.') }}</p>
            </div>
        </div>
        @if ($session['tc'] > 0.004)
            <p class="t-num mt-4 border-t border-line-soft pt-3 text-sm text-ink-muted" dusk="session-tc-students">
                {{ __('Students who have left (TC taken on the summary) are not in these figures: payable :amount.', ['amount' => Money::rupees($session['tc'])]) }}
            </p>
        @endif
    </x-card>

    {{-- ------------------------------------------------------------ figures --}}
    <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <x-stat
            :label="__('Students')"
            :value="number_format($summary['students'])"
            :meta="trans_choice('{0}No TCs|{1}1 TC taken|[2,*]:count TCs taken', $summary['entries'], ['count' => number_format($summary['entries'])])"
            :note="__('Count of students whose dues were closed on TC in these dates. Undone ones not counted.')"
            accent="copper" :index="0"
        />
        <x-stat :label="__('Fees assigned')" :value="Money::rupees($summary['assigned_amount'], false)" :note="__('Sum of these students’ session fees (before concession), as on the TC day.')" accent="amber" :index="1" />
        <x-stat
            :label="__('Adjusted on TC')"
            :value="Money::rupees($summary['adjusted_fee'], false)"
            :meta="$summary['adjusted_fine'] > 0 ? __('Late fee closed :amount', ['amount' => Money::rupees($summary['adjusted_fine'], false)]) : null"
            :note="__('Unpaid fee part closed on the TC day (late fee closed shown apart).')"
            accent="stone" :index="2"
        />
        <x-stat :label="__('Fees after TC')" :value="Money::rupees($summary['after_tc_amount'], false)" :note="__('Fees assigned − adjusted on TC.')" accent="copper" :index="3" />
    </div>

    {{-- -------------------------------------------------------------- list --}}
    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
        <div class="mb-5 flex flex-wrap items-end justify-between gap-3 border-b border-line-soft pb-4">
            <p class="text-lead text-ink">
                {{ __('TCs taken') }}
                <span class="t-num ml-2 text-ink-muted">
                    {{ \Illuminate\Support\Carbon::parse($range['from'])->format('d M Y') }} – {{ \Illuminate\Support\Carbon::parse($range['to'])->format('d M Y') }}
                </span>
            </p>
            <div class="w-32">
                <x-rows-per-page :options="$pageSizes" />
            </div>
        </div>

        @if ($adjustments->isEmpty())
            <div class="px-2 py-12 text-center">
                <p class="text-lead text-ink">{{ __('No TC fee adjustments in this range') }}</p>
                <p class="mt-1 text-body text-ink-muted">{{ __('They appear here when dues are closed with "TC taken" on Collect fees. Try a wider date range, or clear the filters.') }}</p>
            </div>
        @else
            {{-- Below 768 each adjustment is a card led by the student; from
                 768 the table scrolls inside the card with the student pinned. --}}
            <div class="overflow-x-auto md:-mx-6">
                <table class="w-full min-w-[78rem] border-collapse text-body" data-stack data-pin="1">
                    <thead>
                        <tr class="border-b border-line bg-surface-sunk text-left">
                            <x-sort-header column="student" :label="__('Student')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Adm. no') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Class') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Section') }}</th>
                            <x-sort-header column="date" :label="__('TC taken on')" :sort="$sort" :dir="$dir" class="px-2.5 py-3 text-ink-muted" />
                            @foreach ($money as $column => $label)
                                @if ($column === 'adjusted_fee')
                                    <x-sort-header column="adjusted" :label="__($label)" :sort="$sort" :dir="$dir" align="right" class="px-2.5 py-3 text-right text-ink-muted" />
                                @else
                                    <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __($label) }}</th>
                                @endif
                            @endforeach
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Reason') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Done by') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('TC no.') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($adjustments as $adjustment)
                            @php $row = $rows[$adjustment->id]; $void = $row['undone']; @endphp
                            <tr @class(['u-row border-b border-line-soft last:border-0', 'text-ink-muted' => $void]) wire:key="tc-adjustment-{{ $adjustment->id }}" @if ($void) data-undone @endif>
                                <td class="px-4 py-3" data-cell="identity">
                                    <a href="{{ route('fees.student', $row['student_id']) }}" wire:navigate
                                       @class(['font-medium whitespace-nowrap underline-offset-4 hover:underline', 'text-ink' => ! $void])>{{ $row['student'] }}</a>
                                    <x-rte-badge :rte="$row['rte']" class="ml-1" />
                                </td>
                                <td class="t-num px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Adm. no') }}">{{ $row['admission_no'] !== '' ? $row['admission_no'] : '—' }}</td>
                                <td class="px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Class') }}">{{ $row['class'] }}</td>
                                <td class="px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Section') }}">{{ $row['section'] }}</td>
                                <td class="t-num px-2.5 py-3 whitespace-nowrap" data-label="{{ __('TC taken on') }}">{{ $row['date']->format('d M Y') }}</td>
                                @foreach ($money as $column => $label)
                                    <td @class([
                                        't-num px-2.5 py-3 text-right whitespace-nowrap',
                                        'font-medium text-ink' => ! $void && in_array($column, ['adjusted_fee', 'after_tc_amount'], true),
                                        'line-through' => $void,
                                    ]) data-label="{{ __($label) }}">{{ Money::group($row[$column]) }}</td>
                                @endforeach
                                <td class="px-2.5 py-3" data-label="{{ __('Reason') }}">
                                    {{-- Capped on the span, not the cell: a capped cell collapses
                                         once the row stacks into a card on a phone. --}}
                                    <span class="block max-w-[14rem] truncate" title="{{ $row['reason'] }}">{{ $row['reason'] !== '' ? $row['reason'] : '—' }}</span>
                                    @if ($void)
                                        <span class="t-overline mt-1 inline-block bg-error-fill px-2 py-0.5 text-error">{{ __('Undone') }}</span>
                                        <span class="mt-1 block max-w-[14rem] text-sm" title="{{ $row['undo_reason'] }}">
                                            {{ __('Undone :date — :reason', ['date' => $row['undone_on']?->format('d M Y') ?? '', 'reason' => $row['undo_reason']]) }}
                                        </span>
                                    @endif
                                </td>
                                <td class="px-2.5 py-3" data-label="{{ __('Done by') }}">
                                    <span class="block max-w-[8.5rem] truncate" title="{{ $row['done_by'] }}">{{ $row['done_by'] !== '' ? $row['done_by'] : '—' }}</span>
                                </td>
                                <td class="t-num px-4 py-3 whitespace-nowrap" data-label="{{ __('TC no.') }}">{{ $row['tc_no'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot class="hidden md:table-footer-group">
                        <tr class="border-t border-line bg-surface-sunk">
                            <td colspan="5" class="t-overline px-4 py-3 text-ink-muted">{{ __('Total (all pages)') }}</td>
                            @foreach ($money as $column => $label)
                                <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink">{{ Money::group($summary[$column]) }}</td>
                            @endforeach
                            <td colspan="3" class="px-4 py-3"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        @endif

        @if ($adjustments->hasPages())
            <div class="mt-6 overflow-x-auto border-t border-line-soft pt-5">
                {{ $adjustments->onEachSide(0)->links() }}
            </div>
        @endif
    </x-card>
</div>

{{--
 | Concessions and waivers report: what the school let students off over a
 | date range - from its concession list, at the counter, fees and late fees
 | waived off.
 |
 | Built on the Fee collection report: the same filter card, figure tiles and
 | header-filled table. The figures are the whole range, not the page on
 | screen, and so is the "Total (all pages)" line. A reversed entry no longer
 | stands: it is hidden by default, and shown struck through - never counted -
 | when asked for.
--}}
@php use App\Support\Fees\Money; @endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Concessions and waivers')"
        :subtitle="__('Every concession given and every fee or late fee waived off between two dates. Reversed entries are left out of every total.')"
    >
        <x-slot:actions>
            {{-- One line an entry, or one line a student: the owner scanning
                 "who got how much" reads the second. --}}
            <div class="flex items-center gap-1 border border-line-soft p-1">
                <x-button wire:click="$set('view', 'entries')" size="sm" :variant="$view === 'entries' ? 'primary' : 'ghost'" :active="$view === 'entries'">
                    {{ __('Entries') }}
                </x-button>
                <x-button wire:click="$set('view', 'students')" size="sm" :variant="$view === 'students' ? 'primary' : 'ghost'" :active="$view === 'students'">
                    {{ __('By student') }}
                </x-button>
            </div>
            @if ($summary['entries'] > 0 || $summary['reversed'] > 0)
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
        <x-filter-card.field>
            <x-form.select
                name="type" :label="__('Type')" wire:model.live="type"
                :options="array_map(fn ($label) => __($label), $kinds)" :keyed="true" :placeholder="__('All types')"
            />
        </x-filter-card.field>
        <x-filter-card.field>
            <x-form.select
                name="head" :label="__('Fee head')" wire:model.live="head"
                :options="$heads" :placeholder="__('Every fee head')"
            />
        </x-filter-card.field>
        <x-filter-card.field>
            <x-form.select
                name="by" :label="__('Given by')" wire:model.live="by"
                :options="$givers" :placeholder="__('Anybody')"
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
            @if ($view === 'entries')
                <x-form.checkbox name="reversed" :label="__('Show reversed too')" wire:model.live="reversed" />
            @endif
        </x-slot:footer>
    </x-filter-card>

    {{-- ------------------------------------------------------------ figures --}}
    <div class="flex flex-col gap-3">
        <div class="grid grid-cols-2 gap-4 lg:grid-cols-6">
            <x-stat
                :label="__('Total relief')"
                :value="Money::rupees($summary['total'], false)"
                :meta="trans_choice('{0}No students|{1}1 student|[2,*]:count students', $summary['students'], ['count' => number_format($summary['students'])])"
                :note="__('Sum of the five cards beside it. Reversed ones not counted.')"
                accent="copper" :index="0" class="col-span-2 lg:col-span-1"
            />
            @foreach ([
                'LIST' => ['amber', __('Sum of concessions from the concession list, dated in these dates.')],
                'COUNTER' => ['amber', __('Sum of concessions typed at the fee counter, dated in these dates.')],
                'WAIVER_FEE' => ['stone', __('Sum of fees waived off, dated in these dates.')],
                'WAIVER_FINE' => ['stone', __('Sum of late fees waived off, dated in these dates.')],
                'TC' => ['stone', __('Sum of unpaid fees and late fee closed on TC, dated in these dates.')],
            ] as $code => [$tone, $note])
                <x-stat :label="__($kinds[$code])" :value="Money::rupees($summary[$code], false)" :accent="$tone" :index="$loop->iteration"
                        :note="$note" :click="'pickCard(\''.$code.'\')'" :picked="$card === $code" dusk="card-{{ strtolower($code) }}" />
            @endforeach
        </div>

        {{-- Waiting grants have taken nothing off yet, so they sit apart from
             the figures; whoever may approve them follows the link. --}}
        @if ($summary['pending'] > 0)
            <p class="text-body text-ink-muted">
                <span class="t-overline mr-2 bg-warning-fill px-2 py-0.5 text-warning">{{ __('Pending approval') }}</span>
                {{ trans_choice('{1}1 concession from the list is waiting for approval and is not counted above.|[2,*]:count concessions from the list are waiting for approval and are not counted above.', $summary['pending'], ['count' => number_format($summary['pending'])]) }}
                @can('fees.concession')
                    <a href="{{ route('fees.concessions') }}" wire:navigate class="ml-1 text-copper-text underline underline-offset-4">{{ __('Open Concessions') }}</a>
                @endcan
            </p>
        @endif
    </div>

    {{-- -------------------------------------------------------------- list --}}
    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0 scroll-mt-20" id="card-list">
        <x-card-filter-chip :label="$this->cardLabel()" class="mb-4" />

        <div class="mb-5 flex flex-wrap items-end justify-between gap-3 border-b border-line-soft pb-4">
            <p class="text-lead text-ink">
                {{ $view === 'students' ? __('By student') : __('Entries') }}
                <span class="t-num ml-2 text-ink-muted">
                    {{ \Illuminate\Support\Carbon::parse($range['from'])->format('d M Y') }} – {{ \Illuminate\Support\Carbon::parse($range['to'])->format('d M Y') }}
                </span>
            </p>
            <div class="w-32">
                <x-rows-per-page :options="$pageSizes" />
            </div>
        </div>

        @php $list = $view === 'students' ? $students : $entries; @endphp

        @if ($list->isEmpty())
            <div class="px-2 py-12 text-center">
                <p class="text-lead text-ink">{{ $this->cardLabel() ? __('Nothing under :card for these filters.', ['card' => $this->cardLabel()]) : __('No concessions or waivers in this range') }}</p>
                <p class="mt-1 text-body text-ink-muted">{{ __('Try a wider date range, or clear the filters.') }}</p>
            </div>
        @elseif ($view === 'students')
            {{-- One line a student: the four kinds side by side, then the total. --}}
            <div class="overflow-x-auto md:-mx-6">
                <table class="w-full min-w-[50rem] border-collapse text-body" data-stack data-pin="1">
                    <thead>
                        <tr class="border-b border-line bg-surface-sunk text-left">
                            <x-sort-header column="student" :label="__('Student')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Class') }}</th>
                            @foreach ($kinds as $label)
                                <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __($label) }}</th>
                            @endforeach
                            <x-sort-header column="amount" :label="__('Total')" :sort="$sort" :dir="$dir" align="right" class="px-4 py-3 text-right text-ink-muted" />
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($studentRows as $row)
                            <tr class="u-row border-b border-line-soft last:border-0" wire:key="student-{{ $row['student_id'] }}">
                                <td class="px-4 py-3" data-cell="identity">
                                    <a href="{{ route('fees.student', $row['student_id']) }}" wire:navigate
                                       class="block font-medium whitespace-nowrap text-ink underline-offset-4 hover:underline">{{ $row['student'] }}</a>
                                    <span class="t-num block text-sm whitespace-nowrap text-ink-muted">{{ $row['admission_no'] }}</span>
                                </td>
                                <td class="px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Class') }}">{{ $row['class'] }}</td>
                                @foreach ($kinds as $code => $label)
                                    <td class="t-num px-2.5 py-3 text-right whitespace-nowrap" data-label="{{ __($label) }}">{{ $row[$code] > 0 ? Money::group($row[$code]) : '—' }}</td>
                                @endforeach
                                <td class="t-num px-4 py-3 text-right font-medium whitespace-nowrap text-ink" data-label="{{ __('Total') }}">{{ Money::group($row['total']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot class="hidden md:table-footer-group">
                        <tr class="border-t border-line bg-surface-sunk">
                            <td colspan="2" class="t-overline px-4 py-3 text-ink-muted">{{ __('Total (all pages)') }}</td>
                            @foreach ($kinds as $code => $label)
                                <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink">{{ Money::group($listSummary[$code]) }}</td>
                            @endforeach
                            <td class="t-num px-4 py-3 text-right font-medium whitespace-nowrap text-ink">{{ Money::group($listSummary['total']) }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        @else
            {{-- Below 768 each entry is a card led by the student; 768-1023
                 the table scrolls with the date and student pinned. The
                 instalment sits under the fee head and the approver under the
                 giver, as on Fee collection: ten columns ran past the page. --}}
            <div class="overflow-x-auto md:-mx-6">
                <table class="w-full min-w-[54rem] border-collapse text-body" data-stack data-pin="2" style="--pin-offset: 7.5rem">
                    <thead>
                        <tr class="border-b border-line bg-surface-sunk text-left">
                            <x-sort-header column="date" :label="__('Date')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            <x-sort-header column="student" :label="__('Student')" :sort="$sort" :dir="$dir" class="px-2.5 py-3 text-ink-muted" />
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Class') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Fee head') }}</th>
                            <x-sort-header column="kind" :label="__('Type')" :sort="$sort" :dir="$dir" class="px-2.5 py-3 text-ink-muted" />
                            <x-sort-header column="amount" :label="__('Amount')" :sort="$sort" :dir="$dir" align="right" class="px-2.5 py-3 text-right text-ink-muted" />
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Reason') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Given by') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($entries as $entry)
                            @php $row = $rows[$entry->id]; $void = $row['reversed']; @endphp
                            <tr @class(['u-row border-b border-line-soft last:border-0', 'text-ink-muted' => $void]) wire:key="entry-{{ $entry->id }}">
                                <td class="t-num px-4 py-3 whitespace-nowrap" data-label="{{ __('Date') }}">{{ $row['date']->format('d M Y') }}</td>
                                <td class="px-2.5 py-3" data-cell="identity">
                                    <a href="{{ route('fees.student', $row['student_id']) }}" wire:navigate
                                       @class(['block font-medium whitespace-nowrap underline-offset-4 hover:underline', 'text-ink' => ! $void])>{{ $row['student'] }}</a>
                                    <span class="t-num block text-sm whitespace-nowrap text-ink-muted">{{ $row['admission_no'] }}</span>
                                </td>
                                <td class="px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Class') }}">{{ $row['class'] }}</td>
                                <td class="px-2.5 py-3" data-label="{{ __('Fee head') }}">
                                    <span class="block whitespace-nowrap">{{ $row['head'] }}</span>
                                    <span class="block text-sm whitespace-nowrap text-ink-muted">{{ $row['instalment'] }}</span>
                                </td>
                                <td class="px-2.5 py-3" data-label="{{ __('Type') }}">
                                    <span class="block whitespace-nowrap">{{ $row['kind_label'] }}</span>
                                    @if ($void)
                                        <span class="t-overline mt-1 inline-block bg-error-fill px-2 py-0.5 text-error">{{ __('Reversed') }}</span>
                                    @endif
                                </td>
                                <td @class(['t-num px-2.5 py-3 text-right font-medium whitespace-nowrap', 'text-ink' => ! $void, 'line-through' => $void]) data-label="{{ __('Amount') }}">{{ Money::group($row['amount']) }}</td>
                                <td class="px-2.5 py-3" data-label="{{ __('Reason') }}">
                                    {{-- Capped on the span, not the cell: a capped cell collapses
                                         once the row stacks into a card on a phone. --}}
                                    <span class="block max-w-[12rem] truncate" title="{{ $row['reason'] }}">{{ $row['reason'] !== '' ? $row['reason'] : '—' }}</span>
                                </td>
                                <td class="px-4 py-3" data-label="{{ __('Given by') }}">
                                    <x-by-at :name="$row['given_by']" :at="$row['given_at'] ?? null" class="max-w-[11rem]" />
                                    @if ($row['approved_by'] !== '')
                                        <span class="block max-w-[8.5rem] truncate text-sm text-ink-muted" title="{{ $row['approved_by'] }}">{{ __('Approved by :name', ['name' => $row['approved_by']]) }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot class="hidden md:table-footer-group">
                        <tr class="border-t border-line bg-surface-sunk">
                            <td colspan="5" class="t-overline px-4 py-3 text-ink-muted">{{ __('Total (all pages)') }}</td>
                            <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink">{{ Money::group($listSummary['total']) }}</td>
                            <td colspan="2" class="px-4 py-3"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        @endif

        @if ($list->hasPages())
            <div class="mt-6 overflow-x-auto border-t border-line-soft pt-5">
                {{ $list->onEachSide(0)->links() }}
            </div>
        @endif
    </x-card>
</div>

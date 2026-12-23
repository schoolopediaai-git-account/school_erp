{{--
 | Reports -> Students · class-wise.
 |
 | The students on this session's roll split by one Report (a student
 | detail, attendance, a result, fees ...), drilled down a level at a time:
 | every class (a stacked bar per class) -> one class (a donut and a bar per
 | section) -> the students in one value (a list). The Report's own filters
 | (a detail, two dates, an exam) are drawn from its filters().
 | Every bar, slice and number is a way down; the path at the top is the way
 | back up.
 |
 | The table is a matrix (ADR-018): it scrolls sideways inside its card, the
 | class pinned, and never stacks. The charts sit beside it from 1280 up and
 | above it below that.
--}}
@php
    $showChart = $layout !== 'table';
    $showTable = $layout !== 'chart';
    $groupWord = $class ? __('Section') : __('Class');
    $chartEmpty = __('No students to show in the chart.');
    $loadingTargets = 'report,f,class,section,value,layout,chartClick,openClass,openSection,openValue,back,clearFilters';
@endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Students · class-wise')"
        :subtitle="$teachesOnly
            ? __('Your students this session, split into groups. Click a bar or a number to look closer.')
            : __('Students this session, split into groups, class by class. Click a bar or a number to look closer.')"
    >
        <x-slot:actions>
            @if ($grand > 0)
                <x-button wire:click="export" variant="ghost" wire:loading.attr="disabled" wire:target="export" dusk="export-excel">
                    <span wire:loading.remove wire:target="export">{{ __('Export to Excel') }}</span>
                    <span wire:loading wire:target="export">{{ __('Preparing…') }}</span>
                </x-button>
            @endif
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            <x-button variant="ghost" href="{{ route('students.incomplete') }}" wire:navigate>{{ __('Incomplete data') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-guide id="reports-students-classwise" :steps="$guide" />

    <x-card tone="raised" accent="copper" :lift="false">
        {{--
         | Filters: the report, a class and a section, then the report's own -
         | one grid of equal fields: one column on a phone, two from 640,
         | four from 1024. Chart / Table / Both is the grid's last cell: the
         | last two columns of the last row, its buttons on the fields'
         | bottom line (a row of its own when the fields fill the row).
        --}}
        <div class="grid grid-cols-1 gap-x-6 gap-y-5 sm:grid-cols-2 lg:grid-cols-4" data-guide="breakdown-filters">
            <div class="min-w-0" data-filter-field>
                <x-form.select name="report" :label="__('Report')" :options="$reports" keyed wire:model.live="report" />
            </div>

            <div class="min-w-0" data-filter-field>
                <x-form.select name="class" :label="__('Class')" :options="$classes" keyed
                    :placeholder="__('All classes')" wire:model.live="class" />
            </div>

            <div class="min-w-0" data-filter-field>
                <x-form.select name="section" :label="__('Section')" :options="$sections" keyed
                    :placeholder="$class ? __('All sections') : __('Pick a class first')"
                    :disabled="! $class" wire:model.live="section" />
            </div>

            @foreach ($kindFilters as $name => $filter)
                <div class="min-w-0" data-filter-field wire:key="filter-{{ $report }}-{{ $name }}">
                    @if ($filter['type'] === 'date')
                        <x-form.date name="f.{{ $name }}" :label="$filter['label']" :value="$f[$name] ?? null"
                            range="any" wire:model.live="f.{{ $name }}" />
                    @else
                        <x-form.select name="f.{{ $name }}" :label="$filter['label']" :options="$filter['options'] ?? []"
                            keyed wire:model.live="f.{{ $name }}" />
                    @endif
                </div>
            @endforeach

            <div class="flex flex-wrap items-end justify-end gap-3 sm:col-span-2 lg:[grid-column:-3/-1]">
                {{-- Chart, table or both: one group of three, the chosen one marked. --}}
                <div class="flex" role="group" aria-label="{{ __('Show') }}">
                    @foreach (['chart' => __('Chart'), 'table' => __('Table'), 'both' => __('Both')] as $key => $text)
                        <x-button size="sm" :variant="$layout === $key ? 'primary' : 'ghost'" :active="$layout === $key"
                            wire:click="$set('layout', '{{ $key }}')" class="-ml-px first:ml-0">{{ $text }}</x-button>
                    @endforeach
                </div>

                @if ($filtered)
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear') }}</x-button>
                @endif
            </div>
        </div>
    </x-card>

    {{-- Where you are; every step but the last takes you back to it. --}}
    <nav aria-label="{{ __('Where you are') }}" data-guide="breakdown-crumbs" class="flex flex-wrap items-center gap-x-2 gap-y-1 text-body">
        @php
            $crumbs = [['label' => __('All classes'), 'to' => 'all']];
            if ($class) {
                $crumbs[] = ['label' => $classes[$class] ?? '', 'to' => 'class'];
            }
            if ($class && $section) {
                $crumbs[] = ['label' => $sections[$section] ?? '', 'to' => 'section'];
            }
            if ($value !== '' && $valueLabel !== null) {
                $crumbs[] = ['label' => $what.': '.$valueLabel, 'to' => null];
            }
            $last = count($crumbs) - 1;
        @endphp
        @foreach ($crumbs as $i => $crumb)
            @if ($i > 0)
                <span class="text-ink-muted" aria-hidden="true">&rsaquo;</span>
            @endif
            @if ($i < $last && $crumb['to'])
                <button type="button" wire:click="back('{{ $crumb['to'] }}')"
                    class="font-medium text-copper-text underline-offset-4 hover:underline">{{ $crumb['label'] }}</button>
            @else
                <span class="font-semibold text-ink" aria-current="page">{{ $crumb['label'] }}</span>
            @endif
        @endforeach
        <span class="t-overline ml-auto text-ink-muted" wire:loading wire:target="{{ $loadingTargets }}">{{ __('Counting…') }}</span>
    </nav>

    @if ($students !== null)
        {{-- Level 3: the students holding one value. --}}
        <x-card tone="raised" accent="copper" :lift="false">
            <div class="mb-6 flex flex-wrap items-center justify-between gap-4">
                <div>
                    <h2 class="t-title text-lg">{{ $what }}: {{ $valueLabel }}</h2>
                    <p class="mt-1 text-sm text-ink-muted">
                        {{ trans_choice('{0}No students|{1}1 student|[2,*]:count students', $students->total(), ['count' => $students->total()]) }}
                        · {{ $class ? ($classes[$class] ?? '').($section ? ' '.($sections[$section] ?? '') : '') : __('All classes') }}
                    </p>
                </div>
                <x-button variant="ghost" size="sm" wire:click="back('section')">{{ __('Back') }}</x-button>
            </div>

            @if ($students->isEmpty())
                <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-8">
                    <p class="t-overline text-ink-muted">{{ __('No students here') }}</p>
                    <p class="text-body text-ink-soft">{{ __('No student here is in this group. Go back and pick another number.') }}</p>
                </div>
            @else
                <div class="relative -mx-6 overflow-x-auto" wire:loading.class="opacity-60" wire:target="{{ $loadingTargets }}">
                    <table class="w-full border-collapse text-body" data-breakdown-students>
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th scope="col" class="t-overline sticky left-0 z-10 bg-surface-sunk px-6 py-3 font-medium text-ink-muted">{{ __('Student') }}</th>
                                <th scope="col" class="t-overline px-4 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Admission no') }}</th>
                                <th scope="col" class="t-overline px-4 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Class') }}</th>
                                <th scope="col" class="t-overline px-4 py-3 text-right font-medium whitespace-nowrap text-ink-muted">{{ __('Roll no') }}</th>
                                @foreach ($listColumns as $heading => $cells)
                                    <th scope="col" wire:key="list-col-{{ $loop->index }}" class="t-overline px-4 py-3 text-right font-medium whitespace-nowrap text-ink-muted">{{ $heading }}</th>
                                @endforeach
                                <th scope="col" class="px-6 py-3"><span class="sr-only">{{ __('Open') }}</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($students as $student)
                                @php $enrollment = $student->currentEnrollment; @endphp
                                <tr wire:key="student-{{ $student->id }}" class="u-row border-b border-line-soft last:border-0">
                                    <td class="sticky left-0 z-10 bg-surface-raised px-6 py-3">
                                        <span class="flex items-center gap-3">
                                            <x-student-photo :student="$student" size="sm" />
                                            <span class="font-medium whitespace-nowrap text-ink">{{ $student->fullName() }}</span>
                                            <x-rte-badge :student="$student" />
                                        </span>
                                    </td>
                                    <td class="t-num px-4 py-3 whitespace-nowrap text-ink-soft">{{ $student->admission_no }}</td>
                                    <td class="px-4 py-3 whitespace-nowrap text-ink-soft">
                                        {{ $enrollment?->schoolClass?->name }}{{ $enrollment?->section ? ' – '.$enrollment->section->name : '' }}
                                    </td>
                                    <td class="t-num px-4 py-3 text-right text-ink-soft">{{ $enrollment?->roll_no ?? '—' }}</td>
                                    @foreach ($listColumns as $heading => $cells)
                                        <td class="t-num px-4 py-3 text-right whitespace-nowrap text-ink">{{ $cells[$student->id] ?? '—' }}</td>
                                    @endforeach
                                    <td class="px-6 py-3 text-right">
                                        @can('students.view:edit')
                                            <a href="{{ route('students.edit', $student) }}" wire:navigate
                                                class="t-label whitespace-nowrap text-copper-text underline-offset-4 hover:underline">{{ __('Edit') }}</a>
                                        @endcan
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if ($students->hasPages())
                    <div class="mt-6 overflow-x-auto border-t border-line-soft pt-5">
                        {{ $students->onEachSide(0)->links() }}
                    </div>
                @endif
            @endif
        </x-card>
    @elseif ($grand === 0)
        <div class="flex flex-col items-start gap-4 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-10">
            <p class="t-overline text-ink-muted">{{ __('No students to count') }}</p>
            <p class="text-body leading-6 text-ink-soft">
                @if ($classes === [] && $teachesOnly)
                    {{ __('You have no class this session. Classes are given on Timetable setup.') }}
                @elseif ($class)
                    {{ __('This class has no students this session. Clear the filter to see every class.') }}
                @else
                    {{ __('No students in this session yet. Add admissions, or change to the right session.') }}
                @endif
            </p>
            @if ($class)
                <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
            @endif
        </div>
    @else
        <div @class([
                'grid min-w-0 gap-6',
                'xl:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]' => $showChart && $showTable && ! $class,
            ])
            wire:loading.class="opacity-60" wire:target="{{ $loadingTargets }}">
            @if ($showChart)
                {{-- A click on a bar or a slice goes down a level. --}}
                <div data-guide="breakdown-chart" @class(['grid min-w-0 gap-6', 'lg:grid-cols-2' => (bool) $class])
                    x-on:chart-click="$wire.chartClick($event.detail.chart, $event.detail.id, $event.detail.seriesId ?? null)">
                    @if ($class)
                        <x-chart key="breakup" kind="donut" :spec="$donutSpec" :height="300"
                            :title="__(':what, in :class', ['what' => $what, 'class' => $classes[$class] ?? ''])"
                            :caption="__('Click a slice to see those students.')" :empty="$chartEmpty" />
                        <x-chart key="by-section" kind="bars" :spec="$barSpec" :height="300"
                            :title="__('Section by section')"
                            :caption="__('Click a bar to open that section.')" :empty="$chartEmpty" />
                    @else
                        <x-chart key="by-class" kind="bars" :spec="$barSpec" :height="340"
                            :title="__(':what, class by class', ['what' => $what])"
                            :caption="__('Click a bar to open that class.')" :empty="$chartEmpty" />
                    @endif
                </div>
            @endif

            @if ($showTable)
                <x-card tone="raised" accent="copper" :lift="false" class="min-w-0">
                    <div class="relative -mx-6 -mb-6 overflow-x-auto" data-guide="breakdown-table">
                        <table class="w-full border-collapse text-body" data-breakdown-table>
                            <thead>
                                <tr class="bg-surface-sunk text-left">
                                    <th scope="col" class="t-overline sticky left-0 z-10 min-w-[8rem] bg-surface-sunk px-6 py-3 font-medium text-ink-muted">{{ $groupWord }}</th>
                                    @foreach ($columns as $key => $label)
                                        <th scope="col" wire:key="col-{{ $key }}" class="t-overline px-3 py-3 text-right font-medium whitespace-nowrap {{ in_array((string) $key, $muted, true) ? 'text-ink-muted' : 'text-ink' }}">{{ $label }}</th>
                                    @endforeach
                                    <th scope="col" class="t-overline px-6 py-3 text-right font-medium text-ink">{{ __('Total') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($groups as $id => $name)
                                    @php
                                        $row = $counts[$id] ?? [];
                                        $rowTotal = array_sum($row);
                                        // "No section" cannot be opened on its own.
                                        $opens = $class ? $id > 0 : true;
                                        $open = $class ? "openSection({$id}" : "openClass({$id}";
                                    @endphp
                                    <tr wire:key="row-{{ $id }}" class="u-row border-b border-line-soft last:border-0">
                                        <th scope="row" class="sticky left-0 z-10 bg-surface-raised px-6 py-3 text-left font-medium whitespace-nowrap">
                                            @if ($opens)
                                                <button type="button" wire:click="{{ $open }})" class="text-copper-text underline-offset-4 hover:underline" title="{{ $name }}">{{ $name }}</button>
                                            @else
                                                <span class="text-ink">{{ $name }}</span>
                                            @endif
                                        </th>
                                        @foreach ($columns as $key => $label)
                                            @php $n = $row[$key] ?? 0; @endphp
                                            <td class="t-num px-3 py-3 text-right">
                                                @if ($n > 0 && $opens)
                                                    <button type="button" wire:click="{{ $open }}, '{{ $key }}')"
                                                        class="font-medium text-copper-text underline-offset-4 hover:underline"
                                                        aria-label="{{ __(':count students in :group: :value', ['count' => $n, 'group' => $name, 'value' => $label]) }}">{{ $n }}</button>
                                                @else
                                                    <span class="{{ $n > 0 ? 'text-ink' : 'text-line-strong' }}">{{ $n }}</span>
                                                @endif
                                            </td>
                                        @endforeach
                                        <td class="t-num px-6 py-3 text-right font-medium">
                                            @if ($opens && $rowTotal > 0)
                                                <button type="button" wire:click="{{ $open }})" class="text-copper-text underline-offset-4 hover:underline">{{ $rowTotal }}</button>
                                            @else
                                                {{ $rowTotal }}
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot>
                                <tr class="border-t border-line-strong bg-surface-sunk">
                                    <th scope="row" class="t-overline sticky left-0 z-10 bg-surface-sunk px-6 py-3 text-left font-medium text-ink">{{ __('Total') }}</th>
                                    @foreach ($columns as $key => $label)
                                        <td class="t-num px-3 py-3 text-right font-medium">
                                            @if ($totals[$key] > 0)
                                                <button type="button" wire:click="openValue('{{ $key }}')"
                                                    class="text-copper-text underline-offset-4 hover:underline"
                                                    aria-label="{{ __(':count students: :value', ['count' => $totals[$key], 'value' => $label]) }}">{{ $totals[$key] }}</button>
                                            @else
                                                <span class="text-line-strong">0</span>
                                            @endif
                                        </td>
                                    @endforeach
                                    <td class="t-num px-6 py-3 text-right font-semibold text-ink">{{ $grand }}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </x-card>
            @endif
        </div>
    @endif
</div>

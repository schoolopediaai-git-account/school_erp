{{--
 | Fee setup → Who pays what. Read only.
 |
 | Every student this session, with the fee groups they carry and every head
 | with its amount, then what that bills in the year, what is paid and what is
 | due now. Filters in the URL; the figures above the table follow them, and
 | "No fees yet" opens the students who still have nothing - the April list.
 |
 | A student's heads read as one wrapped line ("Tuition ₹30,000 · Computer
 | ₹2,400"), one line per source, named ("Given on its own:", "via Transport:")
 | whenever the groups column alone would not say where a charge came from.
 |
 | The figures are one compact strip, and every row is one line on a laptop:
 | the screen is read forty times a day, so the list starts on the first
 | screen. Each row has one Actions menu, like every list: Collect fees,
 | Assign fees, and unassigning last, in red, behind a confirm.
 |
 | Below 768 each student is a card (data-stack); 768-1023 the table scrolls
 | inside its own box with the student pinned (data-pin).
--}}
@php
    $rs = fn (float $amount) => \App\Support\Fees\Money::rupees($amount, round($amount, 2) != floor($amount));
    // "Assign to students" is hidden (owner, 2026-10-14): a student's class
    // opens Give fees for that class; no class, the class fee chart.
    $assignUrl = fn (?int $classId = null, ?int $sectionId = null) => \App\Livewire\Fees\FeeSetup::assignUrl($classId);
    $here = fn (array $with) => route('fees.setup', array_filter([
        'tab' => 'overview',
        'class' => $class,
        'section' => $section,
        'search' => $search !== '' ? $search : null,
        ...$with,
    ], fn ($v) => $v !== null && $v !== ''));
    $targets = 'class,section,group,show,search,sortOn,clearFilters,gotoPage,nextPage,previousPage';
    // FeeOverviewService names a head given outside any group with this.
    $ownVia = \App\Services\FeeOverviewService::GIVEN_ON_ITS_OWN;
    $viaLabel = fn (string $via) => $via === $ownVia ? __('Given on its own') : __('via :group', ['group' => $via]);
@endphp
<div class="flex flex-col gap-6">
    @if ($session === null)
        <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-10" dusk="no-session">
            <p class="t-overline text-ink-muted">{{ __('No academic session') }}</p>
            <p class="text-body leading-6 text-ink-soft">{{ __('Set up the current academic session first. Fees are assigned one session at a time.') }}</p>
        </div>
    @else
        {{-- ======================================================= figures
             One compact strip, not six tiles: a label over a figure, six
             across on a laptop, three by two on a tablet, two by three on a
             phone - so the list is on the first screen at every width. The
             hairlines between the cells are the strip's own line colour
             showing through a 1px gap. --}}
        @php
            // Payable: fees + late fee - concession - waive off (FeeStandingFigures,
            // the same figure as every fee report).
            $billedAll = (float) $totals['payable'];
            $paidAll = (float) $totals['paid'];
            $dueAll = (float) $totals['due'];
            $without = (int) $totals['without'];
            $paidShare = $billedAll > 0 ? (int) min(100, round($paidAll / $billedAll * 100)) : 0;
            $cell = 'flex min-w-0 flex-col gap-1 bg-surface-raised px-4 py-3';
            $caption = 't-overline text-(length:--fs-card) tracking-[0.08em] text-ink-muted';
            $figure = 't-num text-xl leading-7 font-medium wrap-break-word';
            $showNone = $without > 0 && $show !== 'none' ? $here(['show' => 'none']) : null;
        @endphp
        <section class="grid grid-cols-2 gap-px border border-line bg-line-soft sm:grid-cols-3 lg:grid-cols-6" aria-label="{{ __('Fees in numbers') }}" data-guide="overview-totals" dusk="totals">
            <div class="{{ $cell }}" dusk="total-students">
                <span class="{{ $caption }}">{{ __('Students') }}</span>
                <span class="{{ $figure }} text-ink">{{ number_format((int) $totals['students']) }}</span>
                <span class="text-(length:--fs-card) leading-4 text-ink-muted">{{ __('Count of students on the roll this session who match the filters.') }}</span>
            </div>
            <div class="{{ $cell }}" dusk="total-with">
                <span class="{{ $caption }}">{{ __('With fees') }}</span>
                <span class="{{ $figure }} text-ink">{{ number_format((int) $totals['with_fees']) }}</span>
                <span class="text-(length:--fs-card) leading-4 text-ink-muted">{{ __('Count of those students given at least one fee.') }}</span>
            </div>

            {{-- The April list, one click away: it opens the students who
                 still have nothing. --}}
            @if ($showNone)
                <a href="{{ $showNone }}" wire:navigate class="{{ $cell }} group transition-colors hover:bg-surface-tint focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-copper" dusk="total-without">
                    <span class="{{ $caption }}">{{ __('No fees yet') }}</span>
                    <span class="flex flex-wrap items-baseline gap-x-2">
                        <span class="{{ $figure }} text-warning">{{ number_format($without) }}</span>
                        <span class="text-sm text-copper-text underline-offset-2 group-hover:underline">{{ __('Show them') }}</span>
                    </span>
                    <span class="text-(length:--fs-card) leading-4 text-ink-muted">{{ __('Students − with fees.') }}</span>
                </a>
            @else
                <div class="{{ $cell }}" dusk="total-without">
                    <span class="{{ $caption }}">{{ __('No fees yet') }}</span>
                    <span class="flex flex-wrap items-baseline gap-x-2">
                        <span @class([$figure, 'text-warning' => $without > 0, 'text-ink' => $without === 0])>{{ number_format($without) }}</span>
                        @if ($without === 0)
                            <span class="text-sm text-ink-muted">{{ __('Everybody has fees') }}</span>
                        @endif
                    </span>
                    <span class="text-(length:--fs-card) leading-4 text-ink-muted">{{ __('Students − with fees.') }}</span>
                </div>
            @endif

            <div class="{{ $cell }}" dusk="total-annual">
                <span class="{{ $caption }}">{{ __('Payable') }}</span>
                <span class="{{ $figure }} text-ink">{{ $rs($billedAll) }}</span>
                <span class="text-(length:--fs-card) leading-4 text-ink-muted">{{ \App\Services\FeeStandingFigures::note('payable') }}</span>
            </div>
            <div class="{{ $cell }}" dusk="total-paid">
                <span class="{{ $caption }}">{{ __('Paid') }}</span>
                <span class="{{ $figure }} text-ink">{{ $rs($paidAll) }}</span>
                @if ($billedAll > 0)
                    {{-- Paid as a share of Payable; the words say it too. --}}
                    <span class="flex items-center gap-2">
                        <span class="block h-1 flex-1 bg-line-soft" aria-hidden="true">
                            <span class="u-grow-x block h-full bg-copper" style="width: {{ $paidShare }}%;"></span>
                        </span>
                        <span class="t-num text-(length:--fs-card) whitespace-nowrap text-ink-muted">{{ __(':percent% of payable', ['percent' => $paidShare]) }}</span>
                    </span>
                @endif
                <span class="text-(length:--fs-card) leading-4 text-ink-muted">{{ __('All payments on these students’ fees this session, any date. Cancelled receipts not counted.') }}</span>
            </div>
            <div class="{{ $cell }}" dusk="total-due">
                <span class="{{ $caption }}">{{ __('Due now') }}</span>
                <span @class([$figure, 'text-error' => $dueAll > 0, 'text-ink' => $dueAll <= 0])>{{ $rs($dueAll) }}</span>
                <span class="text-(length:--fs-card) leading-4 text-ink-muted">{{ __('Left to pay on fees due on or before today, late fee included.') }}</span>
            </div>
        </section>

        <x-card tone="raised" accent="copper" :lift="false">
            {{-- Filters, all in the URL. Class and section are two fields,
                 never one. No wire:key on a select itself: it lands on the
                 native <select>, and the searchable layer keeps watching the
                 old one. --}}
            <div class="mb-6 flex flex-col gap-4 border-b border-line-soft pb-6 lg:flex-row lg:flex-wrap lg:items-end lg:gap-6" data-guide="overview-filters">
                <div class="grid grid-cols-2 gap-4 sm:grid-cols-4 sm:gap-6 lg:w-auto">
                    <x-form.select
                        name="class"
                        :label="__('Class')"
                        :options="$classes"
                        keyed
                        :placeholder="__('Every class')"
                        class="lg:w-36"
                        wire:model.live="class"
                    />

                    <x-form.select
                        name="section"
                        :label="__('Section')"
                        :options="$sections"
                        keyed
                        :placeholder="$class ? __('All sections') : __('Pick a class first')"
                        :disabled="! $class"
                        class="lg:w-36"
                        wire:model.live="section"
                    />

                    <x-form.select
                        name="group"
                        :label="__('Fee group')"
                        :options="$groups"
                        keyed
                        :placeholder="__('Any group')"
                        class="lg:w-48"
                        wire:model.live="group"
                    />

                    <x-form.select
                        name="show"
                        :label="__('Show')"
                        :options="$shows"
                        keyed
                        class="lg:w-44"
                        wire:model.live="show"
                    />
                </div>

                <div class="lg:max-w-xs lg:flex-1">
                    <x-form.field
                        name="search"
                        :label="__('Search')"
                        :placeholder="__('Name or admission number')"
                        wire:model.live.debounce.300ms="search"
                    />
                </div>

                <div class="flex flex-wrap items-center gap-4 lg:ml-auto lg:pb-1">
                    <p class="t-overline text-ink-muted" wire:loading.remove wire:target="{{ $targets }}" dusk="count">
                        {{ trans_choice('{0}No students|{1}1 student|[2,*]:count students', $rows->total(), ['count' => number_format($rows->total())]) }}
                    </p>
                    <p class="t-overline text-ink-muted" wire:loading wire:target="{{ $targets }}">{{ __('Searching…') }}</p>

                    @if ($filtered)
                        <x-button variant="ghost" size="sm" wire:click="clearFilters" dusk="clear">{{ __('Clear') }}</x-button>
                    @endif

                    {{-- Everybody the filters leave, every page, as Excel. --}}
                    @can('fees.setup')
                        @if ($rows->total() > 0)
                            <x-button variant="ghost" size="sm" wire:click="export" wire:loading.attr="disabled" wire:target="export" data-guide="overview-export" dusk="export">
                                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M8 2.5v8M4.5 7 8 10.5 11.5 7M2.5 13.5h11"/></svg>
                                <span wire:loading.remove wire:target="export">{{ __('Export to Excel') }}</span>
                                <span wire:loading wire:target="export">{{ __('Preparing…') }}</span>
                            </x-button>
                        @endif
                    @endcan
                </div>
            </div>

            @if (! $anyAssigned)
                {{-- Nobody at all has a fee this session: a list of every
                     student with the same amber tag says nothing. --}}
                <div class="flex flex-col items-start gap-4 border-l-[3px] border-l-warning bg-warning-fill px-6 py-10" data-guide="overview-give" dusk="none-assigned">
                    <p class="t-overline text-warning">{{ __('No fees assigned yet') }}</p>
                    <p class="text-body leading-6 text-ink-soft">
                        {{ __('Nobody has a fee this session. Type the fees on the class fee chart, tick the classes and press Give fees, and every student’s heads and amounts show up here.') }}
                    </p>
                    <x-button variant="ghost" size="sm" :href="$assignUrl($class, $section)" wire:navigate dusk="none-assigned-link">{{ __('Give fees to students') }}</x-button>
                </div>
            @elseif ($rows->total() === 0)
                <div class="flex flex-col items-start gap-4 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-10" dusk="no-students">
                    <p class="t-overline text-ink-muted">{{ __('No students found') }}</p>
                    <p class="text-body leading-6 text-ink-soft">
                        @if ($show === 'none')
                            {{ __('Everybody these filters leave has fees assigned.') }}
                        @elseif ($filtered)
                            {{ __('Nobody on the roll matches these filters. Clear them to see everybody.') }}
                        @else
                            {{ __('Nobody is on the roll this session yet.') }}
                        @endif
                    </p>
                    @if ($filtered)
                        <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                    @endif
                </div>
            @else
                {{-- One line a student: who, where, which group, the heads in
                     one wrapped line, then the money. Everything a row can do sits
                     in its Actions menu - never a × on a chip, one slip away
                     from reversing a fee - and unassigning still asks first.
                     Below 768 each row is a card: the identity carries the
                     class and roll, and the money closes the card in one row,
                     so the cells that would say it again are left out
                     (data-stack-hide). --}}
                {{-- Many at once: tick students, pick a fee group, then Assign or
                     Unassign - one confirm, and each student goes through the
                     same checks as one at a time. --}}
                @php
                    $canBulk = $canBulkAssign || $canBulkUnassign;
                    $pageIds = collect($rows->items())->map(fn (array $r) => (int) $r['student']->id)->all();
                    $pickedSet = array_map('intval', $picked);
                    $pageAll = $pageIds !== [] && array_diff($pageIds, $pickedSet) === [];
                @endphp
                @if ($canBulk)
                    <div class="mb-5 flex flex-col gap-4 border border-line-soft bg-surface-alt px-4 py-4 lg:flex-row lg:items-end lg:justify-between" data-guide="overview-bulk" dusk="bulk-bar">
                        <div class="flex flex-wrap items-center gap-x-5 gap-y-2">
                            <label class="flex items-center gap-2 text-body text-ink">
                                <input type="checkbox" class="h-4 w-4 accent-copper" @checked($pageAll)
                                    wire:click="pickPage({{ $pageAll ? 'false' : 'true' }}, {{ Js::from($pageIds) }})" dusk="pick-page" />
                                {{ __('Tick everybody on this page') }}
                            </label>
                            <span class="t-overline text-ink-muted" dusk="picked-count">
                                {{ trans_choice('{0}Nobody ticked|{1}1 student ticked|[2,*]:count students ticked', count($picked), ['count' => count($picked)]) }}
                            </span>
                            @if ($picked !== [])
                                <x-button variant="ghost" size="sm" wire:click="clearPicked">{{ __('Clear ticks') }}</x-button>
                            @endif
                        </div>
                        @if ($picked !== [])
                            <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
                                <div class="sm:w-64">
                                    <x-form.select name="bulkGroup" :label="__('Fee group')" :options="$groups" :placeholder="__('Pick a fee group')" wire:model.live="bulkGroup" />
                                </div>
                                <div class="flex flex-wrap gap-2 pb-1">
                                    @if ($canBulkAssign)
                                        <x-button size="sm" wire:click="askBulk('assign')" dusk="bulk-assign">{{ __('Assign') }}</x-button>
                                    @endif
                                    @if ($canBulkUnassign)
                                        <x-button size="sm" variant="danger" wire:click="askBulk('unassign')" dusk="bulk-unassign">{{ __('Unassign') }}</x-button>
                                    @endif
                                </div>
                            </div>
                        @endif
                    </div>
                @endif

                <div @class(['relative overflow-x-auto md:-mx-6', 'md:-mb-6' => $whole || ! $rows->hasPages()]) wire:loading.class="opacity-60" wire:target="{{ $targets }}">
                    <table class="w-full min-w-4xl border-collapse md:max-lg:min-w-5xl text-body" data-stack data-pin="1" data-guide="overview-table" dusk="overview-table">
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <x-sort-header column="name" :label="__('Student')" :sort="$sort" :dir="$dir" class="py-3 pr-2.5 pl-6 text-ink-muted" />
                                {{-- Class and roll share a column: sorting by class already
                                     runs class, section, then roll - the register's order -
                                     and the width goes to the heads. ?sort=roll still works. --}}
                                <x-sort-header column="class" :label="__('Class')" :sort="$sort" :dir="$dir" class="px-2.5 py-3 text-ink-muted" />
                                <th class="t-overline px-2.5 py-3 font-medium text-ink-muted">{{ __('Fee groups') }}</th>
                                <th class="t-overline px-2.5 py-3 font-medium text-ink-muted">{{ __('Heads') }}</th>
                                <x-sort-header column="billed" :label="__('Payable')" :sort="$sort" :dir="$dir" align="right" class="px-2.5 py-3 text-right text-ink-muted" />
                                <x-sort-header column="paid" :label="__('Paid')" :sort="$sort" :dir="$dir" align="right" class="px-2.5 py-3 text-right text-ink-muted" />
                                <x-sort-header column="due" :label="__('Due')" :sort="$sort" :dir="$dir" align="right" class="px-2.5 py-3 text-right text-ink-muted" />
                                <th class="py-3 pr-6 pl-2"><span class="sr-only">{{ __('Actions') }}</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                @php
                                    $student = $row['student'];
                                    $enrollment = $row['enrollment'];
                                    $id = (int) $student->id;
                                    $classLabel = collect([$enrollment?->schoolClass?->name, $enrollment?->section?->name])->filter();
                                    $classText = $classLabel->isEmpty() ? '—' : $classLabel->first().($classLabel->count() > 1 ? ' ('.$classLabel->last().')' : '');
                                    $roll = $enrollment?->roll_no;
                                    $heads = collect($row['heads'] ?? []);
                                    $oneOff = collect($row['one_off'] ?? []);
                                    // One-off lines (previous year dues, transport, a library fine) count in
                                    // Payable/Paid/Due, so they are listed too (owner, 2026-11-24).
                                    $hasFees = $heads->isNotEmpty() || ! empty($row['groups']) || $oneOff->isNotEmpty();
                                    // Heads under the group that gave them; heads given
                                    // apart from any group last.
                                    $bySource = $heads->groupBy(fn (array $h) => (string) ($h['via'] ?? $ownVia));
                                    // A fee given by mistake comes off - only while nothing
                                    // has been collected from this student this session.
                                    $paidAny = (bool) ($row['has_payment'] ?? false);
                                    $removable = $canUnassign && ! $paidAny;
                                    $billed = (float) ($row['payable'] ?? 0);
                                    $paid = (float) ($row['paid'] ?? 0);
                                    $due = (float) ($row['due'] ?? 0);
                                    $share = $billed > 0 ? (int) min(100, round($paid / $billed * 100)) : null;

                                    // One Actions menu a row, like every other list: open
                                    // the student in Collect fees, or assign them fees,
                                    // then - last, in red, each behind a confirm - what
                                    // can come off: a group whole (its heads go with it),
                                    // or a head given on its own.
                                    $actions = [];
                                    if ($canCollect && $hasFees) {
                                        $actions[] = ['label' => __('Collect fees'), 'href' => route('fees.collect', ['student' => $id]), 'dusk' => "collect-{$id}"];
                                    }
                                    if (! $hasFees) {
                                        $actions[] = ['label' => __('Assign fees'), 'href' => $assignUrl($enrollment?->school_class_id ? (int) $enrollment->school_class_id : null, $enrollment?->section_id ? (int) $enrollment->section_id : null), 'dusk' => "assign-{$id}"];
                                    }
                                    $unassigns = [];
                                    if ($removable) {
                                        foreach ($row['groups'] ?? [] as $g) {
                                            $aid = $heads->first(fn (array $h) => ($h['group_id'] ?? null) === $g['id'])['assignment_id'] ?? null;
                                            if ($aid) {
                                                $unassigns[] = ['label' => __('Unassign :fee', ['fee' => $g['name']]), 'click' => "confirmUnassign({$id}, {$aid})", 'danger' => true, 'dusk' => "unassign-{$id}-{$aid}"];
                                            }
                                        }
                                        foreach ($heads->filter(fn (array $h) => ($h['group_id'] ?? null) === null) as $h) {
                                            $unassigns[] = ['label' => __('Unassign :fee', ['fee' => $h['head']]), 'click' => "confirmUnassign({$id}, {$h['assignment_id']})", 'danger' => true, 'dusk' => "unassign-{$id}-{$h['assignment_id']}"];
                                        }
                                    }
                                    $actions = [...$actions, ...$unassigns];
                                    $locked = $canUnassign && $paidAny && $heads->isNotEmpty();
                                    // The walk-through points at the first row's menu only.
                                    $firstRow = $loop->first;
                                @endphp
                                <tr wire:key="fo-{{ $id }}" class="u-row border-b border-line-soft align-top last:border-0" dusk="row-{{ $id }}">
                                    <td class="py-2.5 pr-2.5 pl-6" data-cell="identity">
                                        <span class="flex items-center gap-3">
                                            @if ($canBulk)
                                                <input type="checkbox" value="{{ $id }}" wire:model.live="picked" class="h-4 w-4 shrink-0 accent-copper"
                                                    aria-label="{{ __('Tick :name', ['name' => $student->fullName()]) }}" dusk="pick-{{ $id }}" />
                                            @endif
                                            <x-student-photo :student="$student" size="sm" />
                                            <span class="min-w-0">
                                                <span class="block leading-5 font-medium wrap-break-word text-ink">{{ $student->fullName() }} <x-rte-badge :student="$student" class="ml-1" /></span>
                                                <span class="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-sm leading-5">
                                                    <span class="t-num text-ink-muted">{{ $student->admission_no ?? '—' }}</span>
                                                    @if ($row['is_new'] ?? false)
                                                        <span class="t-overline bg-surface-tint px-1.5 text-(length:--fs-card) leading-4 tracking-[0.08em] whitespace-nowrap text-copper-text" title="{{ __('New admission') }}">{{ __('New') }}</span>
                                                    @endif
                                                </span>
                                                {{-- On a phone the class and roll ride here, not in two cells of their own. --}}
                                                <span class="block text-sm leading-5 text-ink-soft md:hidden">
                                                    {{ $classText }}@if (filled($roll))<span class="text-ink-muted"> · {{ __('Roll') }}</span> <span class="t-num">{{ $roll }}</span>@endif
                                                </span>
                                                @isset($feeCharts[$id])
                                                    <span class="block text-sm leading-5 text-copper-text md:hidden">{{ __(':chart chart', ['chart' => $feeCharts[$id]]) }}</span>
                                                @endisset
                                            </span>
                                        </span>
                                    </td>

                                    <td class="px-2.5 py-2.5 whitespace-nowrap" data-stack-hide data-label="{{ __('Class') }}">
                                        <span class="block leading-6 text-ink-soft">{{ $classText }}</span>
                                        <span class="block text-sm leading-5 text-ink-muted">{{ __('Roll') }} <span class="t-num text-ink">{{ $roll ?? '—' }}</span></span>
                                        @isset($feeCharts[$id])
                                            {{-- The fee chart the student follows (owner, 2026-11-01). --}}
                                            <span class="t-overline mt-1 inline-block border border-copper bg-surface-tint px-1.5 text-copper-text" title="{{ __('The fee chart this student follows') }}" dusk="fee-chart-{{ $id }}">{{ $feeCharts[$id] }}</span>
                                        @endisset
                                    </td>

                                    {{-- Nothing assigned: the tag runs across groups and heads. --}}
                                    <td class="px-2.5 py-2.5" @if (! $hasFees) colspan="2" @endif data-stack-wide data-label="{{ __('Fee groups') }}" dusk="groups-{{ $id }}">
                                        @if (! empty($row['groups']))
                                            <span class="block leading-6 wrap-break-word text-ink">
                                                @foreach ($row['groups'] as $g)
                                                    <span wire:key="fo-{{ $id }}-g-{{ $g['id'] }}">{{ $g['name'] }}</span>@if (! $loop->last)<span class="text-ink-muted">, </span>@endif
                                                @endforeach
                                            </span>
                                        @elseif (! $hasFees)
                                            <span class="t-overline inline-block bg-warning-fill px-1.5 text-(length:--fs-card) leading-5 tracking-[0.08em] whitespace-nowrap text-warning" dusk="no-fees-{{ $id }}">{{ __('No fees assigned') }}</span>
                                        @else
                                            <span class="text-ink-muted">—</span>
                                        @endif
                                    </td>

                                    @if ($hasFees)
                                    <td class="px-2.5 py-2.5" data-stack-wide data-label="{{ __('Heads') }}" dusk="heads-{{ $id }}">
                                        @if ($heads->isEmpty() && $oneOff->isEmpty())
                                            <span class="text-ink-muted">—</span>
                                        @else
                                            <span class="flex flex-col gap-1">
                                                @foreach ($bySource as $via => $lines)
                                                    {{-- One wrapped line per source; where it came from is named
                                                         only when the groups column does not already say it. --}}
                                                    <span class="block text-sm leading-6 text-ink" wire:key="fo-{{ $id }}-v-{{ $loop->index }}">
                                                        @if ($bySource->count() > 1 || $via === $ownVia)
                                                            <span class="text-ink-muted">{{ $viaLabel((string) $via) }}:</span>
                                                        @endif
                                                        @foreach ($lines as $h)
                                                            <span>{{ $h['head'] }} <span class="t-num whitespace-nowrap text-ink-muted">{{ $rs((float) $h['amount']) }}</span></span>@if (! $loop->last)<span class="px-1 text-ink-muted" aria-hidden="true">·</span>@endif
                                                        @endforeach
                                                    </span>
                                                @endforeach
                                                @if ($oneOff->isNotEmpty())
                                                    <span class="block text-sm leading-6 text-ink" dusk="one-off-{{ $id }}">
                                                        <span class="text-ink-muted">{{ __('Other charges') }}:</span>
                                                        @foreach ($oneOff as $o)
                                                            <span>{{ $o['head'] }} <span class="t-num whitespace-nowrap text-ink-muted">{{ $rs((float) $o['amount']) }}</span></span>@if (! $loop->last)<span class="px-1 text-ink-muted" aria-hidden="true">·</span>@endif
                                                        @endforeach
                                                    </span>
                                                @endif
                                            </span>
                                        @endif
                                        @if ($locked)
                                            {{-- On a phone there is no hover for the padlock's reason. --}}
                                            <span class="mt-1 block text-sm leading-5 text-ink-muted md:hidden" aria-hidden="true">{{ __('Fee collected — cancel the receipt in Collect fees to change') }}</span>
                                        @endif
                                    </td>
                                    @endif

                                    <td class="t-num px-2.5 py-2.5 text-right whitespace-nowrap text-ink" data-stack-hide data-label="{{ __('Payable') }}">{{ $rs($billed) }}</td>
                                    <td class="t-num px-2.5 py-2.5 text-right whitespace-nowrap text-ink-soft" data-stack-hide data-label="{{ __('Paid') }}">{{ $rs($paid) }}</td>
                                    <td data-stack-hide @class([
                                        't-num px-2.5 py-2.5 text-right whitespace-nowrap',
                                        'font-medium text-error' => $due > 0,
                                        'text-ink-muted' => $due <= 0,
                                    ]) data-label="{{ __('Due') }}" dusk="due-{{ $id }}">
                                        {{ $rs($due) }}
                                        @if ($share !== null)
                                            {{-- How much of Payable is paid. --}}
                                            <span class="mt-1.5 ml-auto block h-1 w-16 bg-line-soft" title="{{ __(':percent% of payable', ['percent' => $share]) }}">
                                                <span class="u-grow-x block h-full bg-copper" style="width: {{ $share }}%; --i: {{ $loop->index % 10 }};"></span>
                                                <span class="sr-only">{{ __(':percent% of payable', ['percent' => $share]) }}</span>
                                            </span>
                                        @endif
                                    </td>

                                    <td class="py-2.5 pr-6 pl-2 text-right whitespace-nowrap" data-cell="actions">
                                        {{-- A phone's card closes on the money, in one row. --}}
                                        @if ($hasFees)
                                            <span class="mb-3 block md:hidden">
                                                <span class="flex flex-wrap justify-between gap-x-4 gap-y-2 text-left">
                                                    @foreach ([[__('Payable'), $billed, 'text-ink'], [__('Paid'), $paid, 'text-ink-soft'], [__('Due'), $due, $due > 0 ? 'font-medium text-error' : 'text-ink-muted']] as [$moneyLabel, $amount, $tone])
                                                        <span class="flex min-w-0 flex-col">
                                                            <span class="t-overline text-(length:--fs-card) tracking-[0.08em] text-ink-muted">{{ $moneyLabel }}</span>
                                                            <span class="t-num whitespace-nowrap {{ $tone }}">{{ $rs((float) $amount) }}</span>
                                                        </span>
                                                    @endforeach
                                                </span>
                                                @if ($share !== null)
                                                    <span class="mt-2 flex items-center gap-2">
                                                        <span class="block h-1 flex-1 bg-line-soft" aria-hidden="true"><span class="u-grow-x block h-full bg-copper" style="width: {{ $share }}%;"></span></span>
                                                        <span class="t-num text-(length:--fs-card) text-ink-muted">{{ __(':percent% of payable', ['percent' => $share]) }}</span>
                                                    </span>
                                                @endif
                                            </span>
                                        @endif

                                        {{-- ml-auto + w-fit: right-aligned on the table and on a phone's card alike. --}}
                                        <span class="ml-auto flex w-fit items-center gap-2" @if ($firstRow) data-guide="overview-actions" @endif>
                                            @if ($locked)
                                                {{-- Nothing comes off once a fee is collected; the padlock says why. --}}
                                                <span class="inline-flex h-9 w-6 items-center justify-center text-ink-muted" title="{{ __('Fee collected — cancel the receipt in Collect fees to change') }}" dusk="locked-{{ $id }}">
                                                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5 shrink-0" aria-hidden="true"><rect x="3" y="7" width="10" height="7"/><path d="M5.5 7V5a2.5 2.5 0 015 0v2"/></svg>
                                                    <span class="sr-only">{{ __('Fee collected — cancel the receipt in Collect fees to change') }}</span>
                                                </span>
                                            @endif
                                            <x-row-actions menu :actions="$actions" dusk="actions-{{ $id }}" />
                                        </span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if (! $whole && $rows->hasPages())
                    <div class="mt-6 border-t border-line-soft pt-5">{{ $rows->onEachSide(1)->links() }}</div>
                @endif
            @endif
        </x-card>
    @endif

    {{-- Many at once: the group, how many, and what is skipped - asked first. --}}
    @if ($bulkAction !== '' && $bulkGroupName)
        <div class="fixed inset-0 z-50 flex items-end justify-center p-4 sm:items-center" style="background-color: var(--overlay-scrim);" wire:key="fo-bulk">
            <div class="w-full max-w-md border border-line-strong bg-surface-raised p-6" role="alertdialog" aria-modal="true" aria-labelledby="fo-bulk-title">
                <h2 id="fo-bulk-title" class="t-title text-xl">
                    {{ $bulkAction === 'assign'
                        ? trans_choice('{1}Assign :group to 1 student?|[2,*]Assign :group to :count students?', count($picked), ['group' => $bulkGroupName, 'count' => count($picked)])
                        : trans_choice('{1}Unassign :group from 1 student?|[2,*]Unassign :group from :count students?', count($picked), ['group' => $bulkGroupName, 'count' => count($picked)]) }}
                </h2>
                <p class="mt-4 text-body leading-6 text-ink-soft">
                    {{ $bulkAction === 'assign'
                        ? __('Each ticked student is billed this group on its instalment dates. A student who already has it, or is in a class it is not for, is left as they are.')
                        : __('Its unpaid charges are reversed for each ticked student. A student who has paid any fee this session keeps it, and is named.') }}
                </p>
                <div class="mt-6 flex flex-col gap-3 sm:flex-row sm:justify-end">
                    <x-button variant="ghost" wire:click="cancelBulk">{{ __('Cancel') }}</x-button>
                    <x-button :variant="$bulkAction === 'assign' ? 'primary' : 'danger'" wire:click="runBulk" wire:loading.attr="disabled" wire:target="runBulk" dusk="bulk-confirm">
                        {{ $bulkAction === 'assign' ? __('Assign') : __('Unassign') }}
                    </x-button>
                </div>
            </div>
        </div>
    @endif

    {{-- Unassign: named, with the money, before anything is reversed. --}}
    @if ($unassigning)
        <div class="fixed inset-0 z-50 flex items-end justify-center p-4 sm:items-center" style="background-color: var(--overlay-scrim);" wire:key="fo-unassign">
            <div class="w-full max-w-md border border-line-strong bg-surface-raised p-6" role="alertdialog" aria-modal="true" aria-labelledby="fo-unassign-title">
                <h2 id="fo-unassign-title" class="t-title text-xl">{{ __('Unassign :fee from :name?', ['fee' => $unassigning['label'], 'name' => $unassigning['student']]) }}</h2>
                <p class="mt-4 text-body leading-6 text-ink-soft">
                    {{ trans_choice('{1}Its unpaid charge (:amount) is reversed.|[2,*]Its :count heads and their unpaid charges (:amount) are reversed.', $unassigning['heads'], ['amount' => $rs($unassigning['amount']), 'count' => $unassigning['heads']]) }}
                    {{ __('Nothing has been collected from this student yet.') }}
                </p>
                <p class="mt-3 text-sm leading-6 text-ink-muted">{{ __('The record keeps the charge and its reversal. It can be assigned again on “Assign to students”.') }}</p>
                <div class="mt-6 flex flex-col gap-3 sm:flex-row sm:justify-end">
                    <x-button variant="ghost" wire:click="cancelUnassign">{{ __('Cancel') }}</x-button>
                    <x-button variant="danger" wire:click="unassign" wire:loading.attr="disabled" wire:target="unassign" dusk="unassign-confirm">{{ __('Unassign') }}</x-button>
                </div>
            </div>
        </div>
    @endif
</div>

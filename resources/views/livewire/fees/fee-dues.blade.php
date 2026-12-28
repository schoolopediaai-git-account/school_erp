{{--
 | Dues and defaulters (M08-12).
 |
 | The aging tiles are the point of this screen. "Four lakh outstanding" and
 | "four lakh outstanding, three of it past ninety days" are different schools,
 | and the legacy system could only say the first.
--}}
@php use App\Support\Fees\Money; @endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Fee dues')"
        :subtitle="__('Who owes what, and for how long. Late fees are posted nightly, and again whenever money is taken.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" size="sm" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            @if ($rows->isNotEmpty())
                <x-button wire:click="export" variant="ghost" size="sm" wire:loading.attr="disabled" wire:target="export" dusk="dues-export">
                    <span wire:loading.remove wire:target="export">{{ __('Export to Excel') }}</span>
                    <span wire:loading wire:target="export">{{ __('Preparing…') }}</span>
                </x-button>
            @endif
            <div class="flex items-center gap-1 border border-line-soft p-1" data-guide="dues-view">
                <x-button wire:click="$set('view', 'dues')" size="sm" :variant="$view === 'dues' ? 'primary' : 'ghost'">
                    {{ __('All dues') }}
                </x-button>
                <x-button wire:click="$set('view', 'defaulters')" size="sm" :variant="$view === 'defaulters' ? 'primary' : 'ghost'">
                    {{ __('Defaulters') }}
                </x-button>
            </div>
        </x-slot:actions>
    </x-page-header>

    <x-guide id="fee-dues" :steps="$guide" />

    {{-- ------------------------------------------------------------- aging
         A band opens the defaulters in it, keeping the class, section and
         search it was read under; the band already chosen lets go of it. A
         link rather than a button, so a band can be bookmarked or sent on. --}}
    @php
        // What each band counts, in plain words (owner, 2026-12-13).
        $bandNotes = [
            '0-30' => __('Late up to 30 days, from the oldest unpaid due date.'),
            '31-60' => __('Late 31 to 60 days, from the oldest unpaid due date.'),
            '61-90' => __('Late 61 to 90 days, from the oldest unpaid due date.'),
            '90+' => __('Late more than 90 days. Follow these up first.'),
        ];
    @endphp
    <div class="grid grid-cols-2 gap-4 lg:grid-cols-4" data-guide="dues-aging">
        @foreach ($aging as $band => $figures)
            <x-stat
                wire:key="bucket-{{ $band }}"
                :picked="$bucket === $band"
                :note="$bandNotes[$band] ?? __('Late fees in this band of days.')"
                :label="__(':band days', ['band' => $band])"
                :value="Money::rupees($figures['total'], false)"
                :meta="trans_choice('{0}nobody|{1}1 student|[2,*]:count students', $figures['count'], ['count' => $figures['count']])"
                :accent="$bucket === $band ? 'copper' : 'stone'"
                :index="$loop->index"
                :href="route('fees.dues', array_filter([
                    'view' => 'defaulters',
                    'bucket' => $bucket === $band ? null : $band,
                    'class' => $class,
                    'section' => $section,
                    'search' => $search,
                    'min' => $min,
                    // The sort, when it is not the default, goes along too.
                    'sort' => $sort !== 'class' ? $sort : null,
                    'dir' => $dir !== 'asc' ? $dir : null,
                ], fn ($value) => $value !== null && $value !== ''))"
            />
        @endforeach
    </div>

    {{-- ----------------------------------------------------------- filters --}}
    <x-card :lift="false" tone="raised" accent="copper" data-guide="dues-filters">
        <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 xl:grid-cols-4">
            <x-form.field
                name="search" :label="__('Search')" wire:model.live.debounce.400ms="search"
                placeholder="{{ __('Name or admission number') }}"
            />
            <x-form.select
                name="class" :label="__('Class')" wire:model.live="class"
                :options="$classes" :placeholder="__('Every class')"
            />
            <x-form.select
                name="section" :label="__('Section')" wire:model.live="section"
                :options="$sections"
                :placeholder="$class ? __('Every section') : __('Pick a class first')"
                :disabled="! $class"
            />
            <x-form.field
                name="min" type="number" min="0" :label="__('At least')"
                :helper="__('Hide balances under this.')" wire:model.live.debounce.500ms="min"
            />
            @if ($companies !== [])
                <x-form.select
                    name="company" :label="__('School')" wire:model.live="company"
                    :options="$companies" :keyed="true" :placeholder="__('All schools')" dusk="filter-company"
                />
            @endif
        </div>

        @if ($search || $class || $section || $bucket || $min !== '' || $company)
            <div class="mt-5 flex flex-wrap items-center gap-3 border-t border-line-soft pt-4">
                @if ($bucket)
                    <span class="t-overline border border-line-soft bg-surface-tint px-3 py-1.5 text-copper-text">
                        {{ __(':band days', ['band' => $bucket]) }}
                    </span>
                @endif
                <x-button wire:click="clearFilters" variant="ghost" size="sm">{{ __('Clear filters') }}</x-button>
            </div>
        @endif
    </x-card>

    {{-- -------------------------------------------------------------- list --}}
    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0 scroll-mt-20" id="card-list">
        {{-- What a picked band has narrowed the list to; "Show all" lets go of it. --}}
        @if ($bucket)
            <p class="mb-4 flex flex-wrap items-center gap-2">
                <span class="t-overline bg-copper px-2 py-1 text-ink-invert">{{ __('Showing: :card', ['card' => __(':band days', ['band' => $bucket])]) }}</span>
                <button type="button" wire:click="showBucket('{{ $bucket }}')" class="t-label text-sm text-copper-text underline underline-offset-4" dusk="card-clear">{{ __('Show all') }}</button>
            </p>
        @endif
        <div class="mb-5 flex flex-wrap items-baseline justify-between gap-3 border-b border-line-soft pb-4" data-guide="dues-list">
            <p class="text-lead text-ink">
                {{ $view === 'defaulters' ? __('Defaulters') : __('Outstanding') }}
                <span class="t-num ml-2 text-ink-muted">{{ trans_choice('{0}nobody|{1}1 student|[2,*]:count students', $totals['students'], ['count' => $totals['students']]) }}</span>
            </p>
            <p class="t-num text-lead font-medium text-ink">{{ Money::rupees($totals['total']) }}</p>
        </div>

        @if ($rows->isEmpty())
            <div class="px-2 py-12 text-center">
                @if ($bucket)
                    <p class="text-lead text-ink">{{ __('Nothing under :card for these filters.', ['card' => __(':band days', ['band' => $bucket])]) }}</p>
                @else
                    <p class="text-lead text-ink">{{ $view === 'defaulters' ? __('Nobody is late') : __('Nothing outstanding') }}</p>
                    <p class="mt-1 text-body text-ink-muted">{{ __('Try a wider filter, or check that fees have been assigned.') }}</p>
                @endif
            </div>
        @else
            {{-- The project's one answer for a list of records (app.css):
                 below 768 each row becomes a card, 768-1023 it scrolls with the
                 student pinned. No screen invents its own. --}}
            <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                <table class="w-full min-w-[46rem] border-collapse text-body" data-stack data-pin="1">
                    <thead>
                        <tr class="border-b border-line bg-surface-sunk text-left">
                            <x-sort-header column="name" :label="__('Student')" :sort="$sort" :dir="$dir" class="px-6 py-3 text-ink-muted" />
                            <x-sort-header column="class" :label="__('Class')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            <x-sort-header column="oldest" :label="__('Oldest due')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Age') }}</th>
                            <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Lines') }}</th>
                            <x-sort-header column="balance" :label="$view === 'defaulters' ? __('Late amount') : __('Balance')" :sort="$sort" :dir="$dir" align="right" class="px-4 py-3 text-right text-ink-muted" />
                            <th class="t-overline px-6 py-3 text-right text-ink-muted"><span class="sr-only">{{ __('Actions') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            {{-- A click anywhere on the row opens or closes its lines, but not on the name, a button or the menu (owner, 2026-12-22). --}}
                            <tr class="u-row cursor-pointer border-b border-line-soft last:border-0" wire:key="due-{{ $row['student_id'] }}" dusk="row-{{ $row['student_id'] }}"
                                x-on:click="if (! $event.target.closest('a, button, input, label, select, [role=menu]')) $wire.toggle({{ $row['student_id'] }})">
                                <td class="px-6 py-3" data-cell="identity">
                                    {{-- The name is the way into the record, so the
                                         row needs two buttons rather than three: at
                                         1280 a third pushed the table past the page. --}}
                                    <a href="{{ route('fees.student', $row['student_id']) }}" wire:navigate
                                       class="font-medium text-ink underline-offset-4 hover:underline">{{ $row['name'] }}</a>
                                    <x-rte-badge :rte="(bool) ($row['rte'] ?? false)" class="ml-1" />
                                    @if (in_array((int) $row['student_id'], $tcTaken, true))
                                        <span class="t-overline ml-1 inline-block bg-surface-sunk px-2 py-0.5 align-middle text-ink-muted" title="{{ __('Some dues were closed when the student took a TC') }}" dusk="tc-taken-{{ $row['student_id'] }}">{{ __('TC taken') }}</span>
                                    @endif
                                    <span class="t-num block text-sm text-ink-muted">{{ $row['admission_no'] }}</span>
                                </td>
                                <td class="px-4 py-3 text-ink-soft" data-label="{{ __('Class') }}">{{ $row['class'] }}</td>
                                <td class="t-num px-4 py-3 whitespace-nowrap text-ink-soft" data-label="{{ __('Oldest due') }}">
                                    {{ $row['oldest_due']->format('d M Y') }}
                                </td>
                                <td class="px-4 py-3 whitespace-nowrap" data-label="{{ __('Age') }}">
                                    @if ($row['days_overdue'] > 0)
                                        <span class="t-overline {{ $row['bucket'] === '90+' ? 'text-error' : 'text-copper-text' }}">
                                            {{ __(':band days', ['band' => $row['bucket']]) }}
                                        </span>
                                    @else
                                        <span class="t-overline text-ink-muted">{{ __('Not due yet') }}</span>
                                    @endif
                                </td>
                                <td class="t-num px-4 py-3 text-right text-ink-muted" data-label="{{ __('Lines') }}">{{ $row['lines'] }}</td>
                                <td class="t-num px-4 py-3 text-right font-medium text-ink" data-label="{{ $view === 'defaulters' ? __('Late amount') : __('Balance') }}">
                                    {{ Money::group($row['balance']) }}
                                </td>
                                <td class="px-6 py-3 text-right whitespace-nowrap" data-cell="actions">
                                    {{-- One Actions menu a row (owner, 2026-12-22): the lines, Collect, and the fee demand slip. --}}
                                    <x-row-actions menu :data-guide="$loop->first ? 'dues-actions' : null" :actions="[
                                        ['label' => $openId === $row['student_id'] ? __('Hide lines') : __('Show lines'), 'click' => 'toggle('.$row['student_id'].')', 'active' => $openId === $row['student_id'], 'dusk' => 'lines-'.$row['student_id']],
                                        ['label' => __('Collect'), 'href' => route('fees.collect', ['student' => $row['student_id']]), 'can' => 'fees.collect', 'dusk' => 'collect-'.$row['student_id']],
                                        ['label' => __('Print demand slip'), 'href' => route('fees.demand-slip', ['student' => $row['student_id']] + ($view === 'defaulters' ? ['late' => 1] : [])), 'navigate' => false, 'target' => '_blank', 'can' => 'reports.fees.demand-slip', 'dusk' => 'slip-'.$row['student_id']],
                                    ]" />
                                </td>
                            </tr>

                            @if ($openId === $row['student_id'])
                                <tr class="border-b border-line-soft bg-surface-alt" wire:key="lines-{{ $row['student_id'] }}">
                                    @php $canSlip = \Illuminate\Support\Facades\Gate::allows('reports.fees.demand-slip'); @endphp
                                    {{-- Tick instalments, then Print demand slip: only those are on it, in a new tab (owner, 2026-12-22). --}}
                                    <td colspan="7" class="px-6 py-4" data-cell="identity"
                                        @if ($canSlip) x-data="{ picked: [], slip: @js(route('fees.demand-slip', ['student' => $row['student_id']])) }" @endif>
                                        <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
                                            <p class="t-overline text-ink-muted">{{ $view === 'defaulters' ? __('What is late') : __('What is outstanding') }}</p>
                                            @if ($canSlip && $lines->contains('paid', false))
                                                <div class="flex flex-wrap items-center gap-3">
                                                    <span class="t-num text-sm text-ink-muted" x-text="picked.length + ' ' + @js(__('selected'))"></span>
                                                    <x-button type="button" size="sm" x-bind:disabled="picked.length === 0" dusk="slip-picked-{{ $row['student_id'] }}"
                                                        x-on:click="window.open(slip + '?ids=' + picked.join(','), '_blank')">{{ __('Print demand slip') }}</x-button>
                                                </div>
                                            @endif
                                        </div>
                                        <div class="flex flex-col gap-2">
                                            @foreach ($lines as $line)
                                                <div class="grid grid-cols-1 gap-1 border-b border-line-soft pb-2 sm:grid-cols-[minmax(0,1fr)_8rem_8rem] sm:gap-4">
                                                    <span class="text-ink">
                                                        @if ($canSlip && ! $line->paid)
                                                            <label class="inline-flex items-center gap-2">
                                                                <input type="checkbox" value="{{ $line->id }}" x-model="picked" class="h-4 w-4 shrink-0 accent-copper" dusk="slip-line-{{ $line->id }}"
                                                                    aria-label="{{ __('Tick :fee for the demand slip', ['fee' => ($line->head?->name ?? '').' '.$line->instalmentLabel()]) }}" />
                                                                <span>{{ $line->head?->name }} <span class="text-ink-muted">· {{ $line->instalmentLabel() }}</span></span>
                                                            </label>
                                                        @else
                                                            {{-- A paid line has no tick; the box's room is kept so the names line up. --}}
                                                            <span @class(['inline-flex items-center gap-2', 'pl-6' => $canSlip])>
                                                                <span>{{ $line->head?->name }} <span class="text-ink-muted">· {{ $line->instalmentLabel() }}</span></span>
                                                            </span>
                                                        @endif
                                                    </span>
                                                    <span class="t-num text-sm text-ink-muted">{{ $line->due_date->format('d M Y') }}</span>
                                                    @if ($line->paid)
                                                        <span class="sm:text-right"><span class="t-overline inline-block bg-success-fill px-2 py-0.5 text-success" dusk="paid-{{ $line->id }}">{{ __('Paid') }}</span></span>
                                                    @else
                                                        <span class="t-num font-medium text-ink sm:text-right">{{ Money::group((float) $line->balance) }}</span>
                                                    @endif
                                                </div>
                                            @endforeach
                                        </div>
                                    </td>
                                </tr>
                            @endif
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($rows->hasPages())
                <div class="mt-6 border-t border-line-soft pt-5">{{ $rows->onEachSide(1)->links() }}</div>
            @endif
        @endif
    </x-card>
</div>

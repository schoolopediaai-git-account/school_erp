{{--
 | Fee dues report and Fee defaulters report ($late): laid out like Fee
 | collection. The cards and the totals are the whole filtered list, not the page on screen.
--}}
@php
    use App\Support\Fees\Money;
@endphp

<div class="flex flex-col gap-8">
    <x-page-header :title="$late ? __('Fee defaulters report') : __('Fee dues report')"
        :subtitle="$late ? __('Only fees whose due date has passed. Fees still to come are not here.') : __('Every unpaid instalment: late ones, and those still to come.')">
        @if ($summary['students'] > 0)
            <x-slot:actions>
                <x-button wire:click="export" variant="ghost" wire:loading.attr="disabled" wire:target="export" dusk="export">
                    <span wire:loading.remove wire:target="export">{{ __('Export to Excel') }}</span>
                    <span wire:loading wire:target="export">{{ __('Preparing…') }}</span>
                </x-button>
            </x-slot:actions>
        @endif
    </x-page-header>

    {{-- ----------------------------------------------------------- filters --}}
    <x-filter-card :hint="__('Leave the dates empty to see every due date of this session.')">
        <x-filter-card.field date wire:key="from-{{ $from }}">
            <x-form.date name="from" :label="__('Due from')" :value="$from" range="any" wire:model.live="from" />
        </x-filter-card.field>
        <x-filter-card.field date wire:key="to-{{ $to }}">
            <x-form.date name="to" :label="__('Due to')" :value="$to" range="any" wire:model.live="to" />
        </x-filter-card.field>
        <x-filter-card.field wide>
            <x-form.field name="search" :label="__('Search')" wire:model.live.debounce.400ms="search" placeholder="{{ __('Name or admission number') }}" />
        </x-filter-card.field>
        <x-filter-card.field>
            <x-form.select name="class" :label="__('Class')" wire:model.live="class" :options="$classes" :placeholder="__('All classes')" />
        </x-filter-card.field>
        <x-filter-card.field>
            <x-form.select name="section" :label="__('Section')" wire:model.live="section" :options="$sections"
                :placeholder="$class ? __('All sections') : __('Pick a class first')" :disabled="! $class" />
        </x-filter-card.field>
        @if ($companies !== [])
            <x-filter-card.field>
                <x-form.select name="company" :label="__('School')" wire:model.live="company" :options="$companies" :keyed="true" :placeholder="__('All schools')" />
            </x-filter-card.field>
        @endif
    </x-filter-card>

    {{-- ----------------------------------------------------------- figures --}}
    <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <x-stat :label="$late ? __('Late amount') : __('Total dues')" :value="Money::rupees($summary['balance'], false)" accent="copper" :index="0"
            :meta="trans_choice('{0}No students|{1}1 student|[2,*]:count students', $summary['students'], ['count' => number_format($summary['students'])])"
            :note="$late ? __('Fees + late fee left to pay on instalments late by the defaulter rule (Fee settings).') : __('Fees + late fee left to pay on every instalment in these due dates.')"
            click="pickCard" class="u-lift" dusk="card-total" />
        <x-stat :label="__('Fees')" :value="Money::rupees($summary['fees'], false)" accent="amber" :index="1"
            :note="__('Left to pay on each instalment − late fee still owed.')"
            click="pickCard('fees')" :picked="$card === 'fees'" class="u-lift" dusk="card-fees" />
        <x-stat :label="__('Late fee')" :value="Money::rupees($summary['fine'], false)" accent="stone" :index="2"
            :note="__('Late fee charged − late fee waived − late fee paid.')"
            click="pickCard('fine')" :picked="$card === 'fine'" class="u-lift" dusk="card-fine" />
        @if ($late)
            <x-stat :label="__('Students')" :value="number_format($summary['students'])" accent="ink" :index="3"
                :note="__('Count of students with at least one late instalment.')" />
        @else
            <x-stat :label="__('Not due yet')" :value="Money::rupees($summary['upcoming'], false)" accent="ink" :index="3"
                :note="__('Total dues − dues already late by the defaulter rule (Fee settings).')"
                click="pickCard('upcoming')" :picked="$card === 'upcoming'" class="u-lift" dusk="card-upcoming" />
        @endif
    </div>

    @if ($late)
        <section class="flex flex-col gap-4" aria-labelledby="late-heading">
            <p id="late-heading" class="t-overline border-b border-line-soft pb-2 text-ink-muted">{{ __('How late, by the oldest due date of each student') }}</p>
            <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
                @foreach ($summary['aging'] as $band => $of)
                    <x-stat :label="__('Late :band days', ['band' => $band])" :value="Money::rupees($of['total'], false)"
                        :meta="trans_choice('{0}No students|{1}1 student|[2,*]:count students', $of['count'], ['count' => number_format($of['count'])])"
                        :accent="['amber', 'stone', 'copper', 'ink'][$loop->index]" :index="$loop->index"
                        :note="__('All late dues of students whose oldest late instalment is :band days past its due date.', ['band' => $band])"
                        :click="'pickCard(\''.$band.'\')'" :picked="$card === (string) $band" class="u-lift" :dusk="'card-'.$band" />
                @endforeach
            </div>
        </section>
    @endif

    {{-- --------------------------------------------------------- breakdown --}}
    @if ($summary['students'] > 0)
        <div @class(['grid grid-cols-1 gap-4', 'lg:grid-cols-2' => ! $class])>
            @foreach (['by_head' => __('By fee head'), 'by_class' => __('By class')] as $key => $title)
                @continue($key === 'by_class' && $class)
                <x-card :lift="false" tone="raised" accent="copper" class="min-w-0" wire:key="{{ $key }}">
                    <p class="t-overline mb-3 text-ink-muted">{{ $title }}</p>
                    <ul class="-mx-2 flex flex-col">
                        @foreach ($summary[$key] as $line)
                            @php
                                $pick = ($key === 'by_head' ? 'head:' : 'class:').$line['id'];
                                $picked = $card === $pick;
                            @endphp
                            <li class="border-b border-line-soft last:border-0" wire:key="{{ $key }}-{{ $line['id'] }}">
                                <button type="button" wire:click="pickCard('{{ $pick }}')" aria-pressed="{{ $picked ? 'true' : 'false' }}" dusk="pick-{{ $pick }}"
                                    title="{{ $picked ? __('Show all') : __('Show only :name in the list', ['name' => $line['name']]) }}"
                                    @class([
                                        'u-row grid w-full grid-cols-[minmax(0,1fr)_auto_9rem] items-baseline gap-4 px-2 py-2 text-left focus-visible:outline-2 focus-visible:outline-copper',
                                        'bg-surface-tint' => $picked,
                                    ])>
                                    <span class="truncate text-ink">{{ $line['name'] }}</span>
                                    <span class="t-num text-sm text-ink-muted">{{ trans_choice('{1}1 student|[2,*]:count students', $line['students'], ['count' => number_format($line['students'])]) }}</span>
                                    <span class="t-num text-right font-medium text-ink underline decoration-line underline-offset-4">{{ Money::rupees($line['total'], false) }}</span>
                                </button>
                            </li>
                        @endforeach
                    </ul>
                </x-card>
            @endforeach
        </div>
    @endif

    {{-- -------------------------------------------------------------- list --}}
    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0 scroll-mt-20" id="dues-list">
        <div class="mb-5 flex flex-wrap items-end justify-between gap-3 border-b border-line-soft pb-4">
            <div class="flex flex-wrap items-center gap-2">
                <p class="text-lead text-ink">{{ $late ? __('Late instalments') : __('Unpaid instalments') }}</p>
                @if ($cardLabel)
                    <span class="t-overline ml-2 bg-copper px-2 py-1 text-ink-invert">{{ __('Showing: :card', ['card' => $cardLabel]) }}</span>
                    <button type="button" wire:click="pickCard" class="t-label text-sm text-copper-text underline underline-offset-4" dusk="card-clear">{{ __('Show all') }}</button>
                @endif
                <span class="t-num ml-2 text-ink-muted">{{ trans_choice('{0}Nothing|{1}1 row|[2,*]:count rows', $rows->total(), ['count' => number_format($rows->total())]) }}</span>
            </div>
            <div class="w-32"><x-rows-per-page :options="$pageSizes" /></div>
        </div>

        @if ($rows->isEmpty())
            <div class="px-2 py-12 text-center">
                <p class="text-lead text-ink">{{ $cardLabel ? __('Nothing under :card for these filters.', ['card' => $cardLabel]) : ($late ? __('Nobody is late') : __('Nothing is due')) }}</p>
                <p class="mt-1 text-body text-ink-muted">{{ __('Try other dates, or clear the filters.') }}</p>
            </div>
        @else
            {{-- Ticks for Send notice (Defaulters) and Print demand slip (both lists), each with its own permission. --}}
            @if ($canNotify || $canSlip)
                @php $pageIds = $rows->getCollection()->pluck('id')->map(fn ($id) => (string) $id)->values()->all(); @endphp
                <div class="mb-4 flex flex-wrap items-center gap-3" wire:key="tick-bar-{{ md5(implode(',', $pageIds)) }}"
                    x-data="{
                        ids: @js($pageIds),
                        all() { return this.ids.every(id => $wire.picked.map(String).includes(id)) },
                        toggle() {
                            const rest = $wire.picked.map(String).filter(id => ! this.ids.includes(id));
                            $wire.picked = this.all() ? rest : [...rest, ...this.ids];
                        },
                    }">
                    <label class="flex items-center gap-2 text-body text-ink">
                        <input type="checkbox" class="h-4 w-4 accent-copper" x-bind:checked="all()" x-on:change="toggle()" dusk="tick-page" />
                        <span>{{ __('Tick all on this page') }}</span>
                    </label>
                    <span class="t-num text-sm text-ink-muted" x-text="$wire.picked.length + ' ' + @js(__('ticked'))"></span>
                    <x-button type="button" variant="ghost" size="sm" x-show="$wire.picked.length > 0" x-on:click="$wire.picked = []" dusk="tick-none">{{ __('Untick all') }}</x-button>
                    @if ($canSlip)
                        {{-- A new tab, opened on the click itself so the browser allows it, then sent to the print view. --}}
                        <x-button type="button" size="sm" x-bind:disabled="$wire.picked.length === 0" wire:loading.attr="disabled" wire:target="slipUrl" dusk="slip-print"
                            x-on:click="const tab = window.open('', '_blank'); $wire.slipUrl().then(url => { if (! tab) { if (url) location.href = url; return } url ? tab.location.href = url : tab.close() })">
                            <span wire:loading.remove wire:target="slipUrl">{{ __('Print demand slip') }}</span>
                            <span wire:loading wire:target="slipUrl">{{ __('Please wait…') }}</span>
                        </x-button>
                    @endif
                    @if ($canNotify)
                        <x-button type="button" size="sm" wire:click="openNotice" x-bind:disabled="$wire.picked.length === 0" wire:loading.attr="disabled" wire:target="openNotice" dusk="notice-open">
                            <span wire:loading.remove wire:target="openNotice">{{ __('Send notice') }}</span>
                            <span wire:loading wire:target="openNotice">{{ __('Please wait…') }}</span>
                        </x-button>
                    @endif
                </div>
            @endif
            <div class="overflow-x-auto md:-mx-6">
                <table class="w-full min-w-[62rem] border-collapse text-body" data-stack data-pin="1">
                    <thead>
                        <tr class="border-b border-line bg-surface-sunk text-left">
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Student') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Board') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Class') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Fee / instalment') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Due date') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Status') }}</th>
                            <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Fees') }}</th>
                            <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Late fee') }}</th>
                            <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Balance') }}</th>
                            @if ($canCollect)
                                <th class="px-4 py-3"><span class="sr-only">{{ __('Actions') }}</span></th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr class="u-row border-b border-line-soft last:border-0" wire:key="line-{{ $row['id'] }}">
                                <td class="px-4 py-3" data-cell="identity">
                                    <div class="flex items-start gap-3 text-left">
                                        @if ($canNotify || $canSlip)
                                            <input type="checkbox" value="{{ $row['id'] }}" wire:model="picked" class="mt-1 h-4 w-4 shrink-0 accent-copper"
                                            aria-label="{{ __('Tick :name, :fee', ['name' => $row['name'], 'fee' => $row['head'].' '.$row['instalment']]) }}" dusk="tick-{{ $row['id'] }}" />
                                        @endif
                                        <div class="min-w-0">
                                            <a href="{{ route('fees.student', $row['student_id']) }}" wire:navigate class="font-medium text-ink underline-offset-4 hover:underline">{{ $row['name'] }}</a>
                                            <x-rte-badge :student="$row['student']" class="ml-1" />
                                            <span class="t-num block text-sm text-ink-muted">{{ $row['admission_no'] }}</span>
                                        </div>
                                    </div>
                                </td>
                                {{-- Shown on Fee dues and Fee defaulters (owner, 2026-12-06), unlike the ERP's other lists. --}}
                                <td class="px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Board') }}">{{ $row['board'] ?? '—' }}</td>
                                <td class="px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Class') }}">{{ $row['class'] }}{{ $row['section'] !== '' ? ' ('.$row['section'].')' : '' }}</td>
                                <td class="px-2.5 py-3" data-label="{{ __('Fee / instalment') }}">
                                    <span class="text-sm whitespace-nowrap text-ink">{{ $row['head'] }} · {{ $row['instalment'] }}</span>
                                </td>
                                <td class="t-num px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Due date') }}">{{ $row['due_date']->format('d M Y') }}</td>
                                <td class="px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Status') }}">
                                    @if ($row['days'] > 0)
                                        <span class="t-overline {{ $row['days'] > 90 ? 'text-error' : 'text-copper-text' }}">{{ trans_choice('{1}1 day late|[2,*]:count days late', $row['days'], ['count' => $row['days']]) }}</span>
                                    @else
                                        <span class="t-overline text-ink-muted">{{ __('Not due yet') }}</span>
                                    @endif
                                </td>
                                <td class="t-num px-2.5 py-3 text-right whitespace-nowrap" data-label="{{ __('Fees') }}">{{ Money::group($row['fees']) }}</td>
                                <td class="t-num px-2.5 py-3 text-right whitespace-nowrap" data-label="{{ __('Late fee') }}">{{ Money::group($row['fine']) }}</td>
                                <td class="t-num px-4 py-3 text-right font-medium whitespace-nowrap text-ink" data-label="{{ __('Balance') }}">{{ Money::group($row['balance']) }}</td>
                                @if ($canCollect)
                                    <td class="px-4 py-3 text-right" data-cell="actions">
                                        <x-button :href="route('fees.collect', ['student' => $row['student_id']])" wire:navigate variant="ghost" size="sm">{{ __('Collect') }}</x-button>
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot class="hidden md:table-footer-group">
                        <tr class="border-t border-line bg-surface-sunk">
                            <td colspan="6" class="t-overline px-4 py-3 text-ink-muted">{{ __('Total (all pages)') }}</td>
                            <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink">{{ Money::group($totals['fees']) }}</td>
                            <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink">{{ Money::group($totals['fine']) }}</td>
                            <td class="t-num px-4 py-3 text-right font-medium whitespace-nowrap text-ink">{{ Money::group($totals['balance']) }}</td>
                            @if ($canCollect)
                                <td></td>
                            @endif
                        </tr>
                    </tfoot>
                </table>
            </div>
            @if ($rows->hasPages())
                <div class="mt-6 overflow-x-auto border-t border-line-soft pt-5">{{ $rows->onEachSide(0)->links() }}</div>
            @endif
        @endif
    </x-card>

    @if ($drafts)
        @include('livewire.reports.fee-defaulters-notice')
    @endif
</div>

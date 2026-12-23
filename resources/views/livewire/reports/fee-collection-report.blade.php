{{--
 | Fee collection report: the receipts taken over a date range and, beside
 | them, the concessions and waive offs given over the same days.
 |
 | Cash and relief are never confused: every line carries a Type tag; relief
 | lines sit on a softer band with their amount in italics in a Relief column
 | of their own; the Collected figures never include relief, and relief has its
 | own row of figures and its own totals under the table.
 |
 | The figures at the top are the whole range, not the page on screen, and so
 | are the totals under the table. Cancelled receipts can be shown for the
 | record, but never count towards any total.
--}}
@php use App\Support\Fees\Money; @endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Fee collection')"
        :subtitle="__('Every receipt taken between two dates, and the concessions and waive offs given over the same days. Relief is not money: it is never added to what was collected.')"
    >
        @if ($lines->total() > 0)
            <x-slot:actions>
                <x-button wire:click="export" variant="ghost" wire:loading.attr="disabled" wire:target="export">
                    <span wire:loading.remove wire:target="export">{{ __('Export to Excel') }}</span>
                    <span wire:loading wire:target="export">{{ __('Preparing…') }}</span>
                </x-button>
            </x-slot:actions>
        @endif
    </x-page-header>

    {{-- ----------------------------------------------------------- filters --}}
    @include('livewire.reports.partials.fee-collection-filters')

    {{-- ------------------------------------------------------------ figures
         Money first, always: what came in. Relief has a row of its own below,
         under a heading that says it is not money. Each card, clicked, narrows
         the list below to what it counts; clicked again, shows everything. --}}
    @php
        $pick = fn (string $key) => [
            'click' => "pickCard('{$key}')",
            'on' => $card === $key,
            'class' => $card === $key ? 'outline-2 outline-offset-2 outline-copper u-lift' : 'u-lift',
        ];
    @endphp
    <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <x-stat
            :label="__('Collected')"
            :value="Money::rupees($summary['total'], false)"
            :meta="trans_choice('{0}No receipts|{1}1 receipt|[2,*]:count receipts', $summary['receipts'], ['count' => number_format($summary['receipts'])])"
            :note="__('Fees + late fee + advance on receipts in these dates. Cancelled receipts not counted.')"
            accent="copper" :index="0"
            :click="$pick('collected')['click']" :class="$pick('collected')['class']" :aria-current="$pick('collected')['on'] ? 'true' : null" dusk="card-collected"
        />
        <x-stat :label="__('Fees')" :value="Money::rupees($summary['fees'], false)" :note="__('Collected − late fee − advance.')" accent="amber" :index="1" :click="$pick('fees')['click']" :class="$pick('fees')['class']" :aria-current="$pick('fees')['on'] ? 'true' : null" dusk="card-fees" />
        <x-stat :label="__('Late fee')" :value="Money::rupees($summary['fine'], false)" :note="__('Late fee part of the receipts in these dates.')" accent="stone" :index="2" :click="$pick('fine')['click']" :class="$pick('fine')['class']" :aria-current="$pick('fine')['on'] ? 'true' : null" dusk="card-fine" />
        <x-stat
            :label="__('Advance held')"
            :value="Money::rupees($summary['advance'], false)"
            :meta="$summary['cancelled'] > 0 ? trans_choice('{1}1 receipt cancelled, not counted|[2,*]:count receipts cancelled, not counted', $summary['cancelled'], ['count' => $summary['cancelled']]) : null"
            :note="__('Paid over what was owed, on receipts in these dates.')"
            accent="ink" :index="3"
            :click="$pick('advance')['click']" :class="$pick('advance')['class']" :aria-current="$pick('advance')['on'] ? 'true' : null" dusk="card-advance"
        />
    </div>

    @if ($relief !== null)
        <section class="flex flex-col gap-4" aria-labelledby="relief-heading">
            <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 border-b border-line-soft pb-2">
                <p id="relief-heading" class="t-overline text-ink-muted">{{ __('Relief given - not money, not in Collected') }}</p>
                <a href="{{ $reliefReport }}" wire:navigate class="t-overline text-copper-text underline-offset-4 hover:underline">
                    {{ __('See the concessions and waivers report') }}
                </a>
            </div>
            <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
                <x-stat
                    :label="__('Concessions')"
                    :value="Money::rupees($relief['concessions'], false)"
                    :meta="__('List :list · counter :counter', ['list' => Money::rupees($relief['LIST'], false), 'counter' => Money::rupees($relief['COUNTER'], false)])"
                    :note="__('Concession from list + at counter, dated in these dates. Not money.')"
                    accent="stone" :index="0"
                    :click="$pick('concessions')['click']" :class="$pick('concessions')['class']" :aria-current="$pick('concessions')['on'] ? 'true' : null" dusk="card-concessions"
                />
                <x-stat
                    :label="__('Waive off')"
                    :value="Money::rupees($relief['waive_off'], false)"
                    :meta="__('Fee :fee · late fee :fine', ['fee' => Money::rupees($relief['WAIVER_FEE'], false), 'fine' => Money::rupees($relief['WAIVER_FINE'], false)])"
                    :note="__('Fee waived off + late fee waived off, dated in these dates. Not money.')"
                    accent="stone" :index="1"
                    :click="$pick('waive_off')['click']" :class="$pick('waive_off')['class']" :aria-current="$pick('waive_off')['on'] ? 'true' : null" dusk="card-waive_off"
                />
                <x-stat
                    :label="__('Total relief')"
                    :value="Money::rupees($relief['total'], false)"
                    :meta="trans_choice('{0}None given|{1}1 entry|[2,*]:count entries', $relief['entries'], ['count' => number_format($relief['entries'])])"
                    :note="__('Concessions + waive off + adjusted on TC, in these dates. Reversed ones not counted.')"
                    accent="ink" :index="2"
                    :click="$pick('relief')['click']" :class="$pick('relief')['class']" :aria-current="$pick('relief')['on'] ? 'true' : null" dusk="card-relief"
                />
                @if ($relief['TC'] > 0)
                    <x-stat :label="__('Adjusted on TC')" :value="Money::rupees($relief['TC'], false)" :meta="__('Dues closed on TC')" :note="__('Unpaid fees and late fee closed on TC, dated in these dates.')" accent="stone" :index="3"
                        :href="route('reports.fees.tc-adjustments')" />
                @endif
                @if ($show === 'both')
                    <x-stat
                        :label="__('Fees settled')"
                        :value="Money::rupees($summary['total'] + $relief['total'], false)"
                        :note="__('Collected + total relief.')"
                        accent="copper" :index="3"
                        :click="$pick('settled')['click']" :class="$pick('settled')['class']" :aria-current="$pick('settled')['on'] ? 'true' : null" dusk="card-settled"
                    />
                @endif
            </div>
        </section>
    @endif

    {{-- ----------------------------------------------------------- breakdown
         Compact lists rather than charts: a cashier reconciling the drawer
         reads "Cash · 41 · ₹2,10,400" against the till, not a bar length. By
         class only shows across the whole school - inside one class it would
         be a single line repeating the Collected figure. Money only. --}}
    @if ($summary['receipts'] > 0 && $show !== 'relief')
        <div @class(['grid grid-cols-1 gap-4', 'lg:grid-cols-2' => ! $class])>
            <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
                <p class="t-overline mb-3 text-ink-muted">{{ __('By mode') }}</p>
                <ul class="-mx-2 flex flex-col">
                    @foreach ($summary['by_mode'] as $line)
                        @php $on = $card === 'mode:'.$line['id']; @endphp
                        <li class="border-b border-line-soft last:border-0" wire:key="mode-{{ $line['id'] }}">
                            <button type="button" wire:click="pickCard('mode:{{ $line['id'] }}')" aria-pressed="{{ $on ? 'true' : 'false' }}" dusk="pick-mode-{{ $line['id'] }}"
                                title="{{ $on ? __('Show all') : __('Show only :name in the list', ['name' => $line['mode']]) }}"
                                @class([
                                    'u-row grid w-full grid-cols-[minmax(0,1fr)_auto_9rem] items-baseline gap-4 px-2 py-2 text-left focus-visible:outline-2 focus-visible:outline-copper',
                                    'bg-surface-tint' => $on,
                                ])>
                                <span class="truncate text-ink">{{ $line['mode'] }}</span>
                                <span class="t-num text-sm text-ink-muted">{{ trans_choice('{1}1 receipt|[2,*]:count receipts', $line['count'], ['count' => number_format($line['count'])]) }}</span>
                                <span class="t-num text-right font-medium text-ink underline decoration-line underline-offset-4">{{ Money::rupees($line['total'], false) }}</span>
                            </button>
                        </li>
                    @endforeach
                </ul>
            </x-card>

            @unless ($class)
                <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
                    <p class="t-overline mb-3 text-ink-muted">{{ __('By class') }}</p>
                    <ul class="-mx-2 flex flex-col">
                        @foreach ($summary['by_class'] as $line)
                            @php $on = $card === 'class:'.$line['id']; @endphp
                            <li class="border-b border-line-soft last:border-0" wire:key="class-{{ $line['id'] }}">
                                <button type="button" wire:click="pickCard('class:{{ $line['id'] }}')" aria-pressed="{{ $on ? 'true' : 'false' }}" dusk="pick-class-{{ $line['id'] }}"
                                    title="{{ $on ? __('Show all') : __('Show only :name in the list', ['name' => $line['class']]) }}"
                                    @class([
                                        'u-row grid w-full grid-cols-[minmax(0,1fr)_auto_9rem] items-baseline gap-4 px-2 py-2 text-left focus-visible:outline-2 focus-visible:outline-copper',
                                        'bg-surface-tint' => $on,
                                    ])>
                                    <span class="truncate text-ink">{{ $line['class'] }}</span>
                                    <span class="t-num text-sm text-ink-muted">{{ trans_choice('{1}1 receipt|[2,*]:count receipts', $line['count'], ['count' => number_format($line['count'])]) }}</span>
                                    <span class="t-num text-right font-medium text-ink underline decoration-line underline-offset-4">{{ Money::rupees($line['total'], false) }}</span>
                                </button>
                            </li>
                        @endforeach
                    </ul>
                </x-card>
            @endunless
        </div>
    @endif

    {{-- -------------------------------------------------------------- list --}}
    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0 scroll-mt-20" id="collection-list">
        <div class="mb-5 flex flex-wrap items-end justify-between gap-3 border-b border-line-soft pb-4">
            <p class="text-lead text-ink">
                @if ($cardLabel)
                    <span class="t-overline mr-2 bg-copper px-2 py-1 text-ink-invert">{{ $cardLabel }}</span>
                    <button type="button" wire:click="pickCard('{{ $card }}')" class="t-label mr-2 text-sm text-copper-text underline underline-offset-4" dusk="card-clear">{{ __('Show all') }}</button>
                @else
                    {{ $shows[$show] }}
                @endif
                <span class="t-num ml-2 text-ink-muted">
                    {{ \Illuminate\Support\Carbon::parse($range['from'])->format('d M Y') }} – {{ \Illuminate\Support\Carbon::parse($range['to'])->format('d M Y') }}
                </span>
            </p>
            <div class="w-32">
                <x-rows-per-page :options="$pageSizes" />
            </div>
        </div>

        @if ($lines->isEmpty())
            <div class="px-2 py-12 text-center">
                <p class="text-lead text-ink">
                    @switch($cardLabel ? 'card' : $show)
                        @case('card') {{ __('Nothing under :card in this range', ['card' => $cardLabel]) }} @break
                        @case('receipts') {{ __('No receipts in this range') }} @break
                        @case('relief') {{ __('No concessions or waive offs in this range') }} @break
                        @default {{ __('No receipts, concessions or waive offs in this range') }}
                    @endswitch
                </p>
                <p class="mt-1 text-body text-ink-muted">{{ __('Try a wider date range, or clear the filters.') }}</p>
            </div>
        @else
            {{-- Below 768 each line is a card led by the student, its type tag
                 beside the name; 768-1023 the table scrolls with the date and
                 the entry pinned. A relief line has no receipt, mode or money,
                 so those cells say "—" on a wide screen and leave the card. --}}
            <div class="overflow-x-auto md:-mx-6">
                <table class="w-full min-w-[62rem] border-collapse text-body" data-stack data-pin="2" style="--pin-offset: {{ $canDelete ? '10rem' : '7.5rem' }}">
                    <thead>
                        <tr class="border-b border-line bg-surface-sunk text-left">
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Date') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Type / entry') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Student') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Board') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Class') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Mode') }}</th>
                            <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Fees') }}</th>
                            <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Fine') }}</th>
                            <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Collected') }}</th>
                            <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Relief') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Collected / given by') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            @php
                                $isRelief = $row['relief'];
                                $void = $row['status'] === 'CANCELLED';
                                $tag = $isRelief
                                    ? 'border border-line-strong text-ink-muted'
                                    : 'bg-surface-tint text-copper-text';
                            @endphp
                            <tr @class([
                                'u-row border-b border-line-soft last:border-0',
                                'bg-surface-alt' => $isRelief,
                                'text-ink-muted' => $void,
                            ]) wire:key="line-{{ $row['key'] }}">
                                <td class="t-num px-4 py-3 whitespace-nowrap" data-label="{{ __('Date') }}">
                                    <span class="inline-flex items-center gap-2">
                                        {{ $row['date']->format('d M Y') }}
                                        @if ($canDelete && (! $isRelief || in_array($row['type'], \App\Services\FeeEntryRemovalService::RELIEF, true)))
                                            <x-delete-icon wire:click="askRemove('{{ $row['key'] }}')" dusk="delete-{{ $row['key'] }}" :label="__('Delete this entry of :name', ['name' => $row['student']])" />
                                        @endif
                                    </span>
                                </td>
                                <td class="px-2.5 py-3" data-label="{{ $isRelief ? __('For') : __('Receipt no') }}">
                                    <span class="t-overline hidden max-w-[11rem] px-2 py-0.5 md:inline-block {{ $tag }}">{{ $row['type_label'] }}</span>
                                    @if ($isRelief)
                                        {{-- One block, so on a card the reason stays beside its label. --}}
                                        <div class="min-w-0">
                                        <span class="block max-w-[11rem] text-sm text-ink md:mt-1">
                                            {{ $row['head'] }}@if (filled($row['instalment']) && $row['instalment'] !== '—') · {{ $row['instalment'] }}@endif
                                        </span>
                                        @if (filled($row['reason']))
                                            <span class="block max-w-[11rem] truncate text-sm text-ink-muted italic" title="{{ $row['reason'] }}">{{ $row['reason'] }}</span>
                                        @endif
                                        </div>
                                    @else
                                        <span class="block whitespace-nowrap md:mt-1">
                                            {{-- The PDF in a new tab, so the list stays where it was. --}}
                                            <a href="{{ route('fees.receipt', $row['id']) }}" target="_blank" rel="noopener"
                                               @class(['t-num underline-offset-4 hover:underline', 'text-ink' => ! $void, 'line-through' => $void])>{{ $row['receipt_no'] }}</a>
                                            @if ($void)
                                                <span class="t-overline ml-2 bg-error-fill px-2 py-0.5 text-error">{{ __('Cancelled') }}</span>
                                            @endif
                                        </span>
                                        @if (filled($row['head']))
                                            <span class="block max-w-[11rem] truncate text-sm text-ink-muted" title="{{ $row['head'] }}">{{ $row['head'] }}</span>
                                        @endif
                                    @endif
                                </td>
                                <td class="px-2.5 py-3" data-cell="identity">
                                    {{-- On a card the tag rides with the name, so cash and relief
                                         are told apart before anything else is read. --}}
                                    <span class="t-overline mb-1 inline-block px-2 py-0.5 md:hidden {{ $tag }}">{{ $row['type_label'] }}</span>
                                    <a href="{{ route('fees.student', $row['student_id']) }}" wire:navigate
                                       @class(['block font-medium whitespace-nowrap underline-offset-4 hover:underline', 'text-ink' => ! $void])>{{ $row['student'] }}</a>
                                    <span class="t-num block text-sm whitespace-nowrap text-ink-muted">{{ $row['admission_no'] }}</span>
                                </td>
                                {{-- Shown on this report (owner, 2026-12-06), unlike the ERP's other lists. --}}
                                <td class="px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Board') }}">{{ $row['board'] }}</td>
                                <td class="px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Class') }}">{{ $row['class'] }}</td>
                                <td class="px-2.5 py-3" data-label="{{ __('Mode') }}" @if ($isRelief) data-stack-hide @endif>
                                    <span @class(['block whitespace-nowrap', 'text-ink-muted' => $isRelief])>{{ $row['mode'] }}</span>
                                    @if (filled($row['reference']))
                                        <span class="t-num block text-sm break-all text-ink-muted">{{ $row['reference'] }}</span>
                                    @endif
                                </td>
                                @if ($isRelief)
                                    <td class="px-2.5 py-3 text-right text-ink-muted" data-stack-hide>—</td>
                                    <td class="px-2.5 py-3 text-right text-ink-muted" data-stack-hide>—</td>
                                    <td class="px-2.5 py-3 text-right text-ink-muted" data-stack-hide>—</td>
                                    <td class="t-num px-2.5 py-3 text-right whitespace-nowrap text-ink-muted" data-label="{{ __('Relief') }}"><span class="italic">{{ Money::group((float) $row['relief_amount']) }}</span></td>
                                @else
                                    <td class="t-num px-2.5 py-3 text-right whitespace-nowrap" data-label="{{ __('Fees') }}">{{ Money::group((float) $row['fees']) }}</td>
                                    <td class="t-num px-2.5 py-3 text-right whitespace-nowrap" data-label="{{ __('Fine') }}">{{ Money::group((float) $row['fine']) }}</td>
                                    <td @class(['t-num px-2.5 py-3 text-right font-medium whitespace-nowrap', 'text-ink' => ! $void, 'line-through' => $void]) data-label="{{ __('Collected') }}">{{ Money::group((float) $row['total']) }}</td>
                                    <td class="px-2.5 py-3 text-right text-ink-muted" data-stack-hide>—</td>
                                @endif
                                <td class="px-4 py-3" data-label="{{ $isRelief ? __('Given by') : __('Collected by') }}">
                                    {{-- Capped on the span, not the cell: a capped cell collapses
                                         once the row stacks into a card on a phone. --}}
                                    <x-by-at :name="$row['by']" :at="$row['at']" class="max-w-[11rem]" />
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    {{-- The whole range, not this page, one line a type. Hidden on a
                         phone, where the stacked cards have no columns to total
                         under and the same figures stand in the tiles above. --}}
                    <tfoot class="hidden md:table-footer-group">
                        @if ($totals['receipts'])
                            <tr class="border-t border-line bg-surface-sunk">
                                <td colspan="6" class="t-overline px-4 py-3 text-ink-muted">{{ __('Receipts - collected (all pages)') }}</td>
                                <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink">{{ Money::group($totals['fees']) }}</td>
                                <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink">{{ Money::group($totals['fine']) }}</td>
                                <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink">{{ Money::group($totals['total']) }}</td>
                                <td class="px-2.5 py-3"></td>
                                <td class="px-4 py-3"></td>
                            </tr>
                        @endif
                        @if ($relief !== null && $totals['kinds'] !== [])
                            @foreach (array_intersect(['LIST', 'COUNTER', 'WAIVER_FEE', 'WAIVER_FINE', 'TC'], $totals['kinds']) as $kind)
                                @if ($relief[$kind] > 0)
                                    <tr class="border-t border-line-soft bg-surface-alt" wire:key="foot-{{ $kind }}">
                                        <td colspan="9" class="t-overline px-4 py-2.5 text-ink-muted">{{ __($types[$kind]) }} - {{ __('relief (all pages)') }}</td>
                                        <td class="t-num px-2.5 py-2.5 text-right whitespace-nowrap text-ink-muted italic">{{ Money::group($relief[$kind]) }}</td>
                                        <td class="px-4 py-2.5"></td>
                            </tr>
                                @endif
                            @endforeach
                            <tr class="border-t border-line bg-surface-sunk">
                                <td colspan="9" class="t-overline px-4 py-3 text-ink-muted">{{ __('Total relief - not money (all pages)') }}</td>
                                <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink-muted italic">{{ Money::group(collect($totals['kinds'])->sum(fn ($kind) => $relief[$kind])) }}</td>
                                <td class="px-4 py-3"></td>
                            </tr>
                        @endif
                    </tfoot>
                </table>
            </div>

            @if ($lines->hasPages())
                <div class="mt-6 overflow-x-auto border-t border-line-soft pt-5">
                    {{ $lines->onEachSide(0)->links() }}
                </div>
            @endif
        @endif
    </x-card>

    @include('livewire.reports.partials.fee-entry-delete')
</div>

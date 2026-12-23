{{--
 | One table for every store report. Reports do not stack into cards: below
 | 768 the table scrolls inside its own box with the first column pinned, and
 | the page itself never scrolls sideways (ADR-018). A row with something
 | behind it opens the drawer; on One item's story the entry number opens the
 | entry on All entries.
--}}
@php
    use App\Services\Inventory\StockListService;
    use App\Support\Fees\Money;

    $show = function (?string $v, string $type): string {
        if ($v === null || $v === '') {
            return '';
        }

        return match ($type) {
            'qty' => StockListService::qty($v),
            'money' => Money::rupees((float) $v),
            'num' => number_format((int) $v),
            default => $v,
        };
    };
    $width = count($table['columns']);
    // Status colour never travels alone: a word goes with it.
    $toneLabel = fn (?string $tone) => match (true) {
        $tone === null => null,
        $report === 'loans' => __('Late'),
        $tone === 'danger' => __('Nothing left'),
        default => __('Low'),
    };
@endphp

<x-card tone="raised" accent="amber" :lift="false">
    <div class="-m-6">
        @if ($table['rows'] === [])
            <div class="flex flex-col items-start gap-3 px-6 py-10" data-state="empty">
                <p class="t-overline text-ink-muted">{{ __('Nothing to show') }}</p>
                <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ $table['empty'] }}</p>
                @if ($hasFilters)
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                @endif
            </div>
        @else
            <div class="flex flex-wrap items-end justify-between gap-3 border-b border-line-soft px-6 py-4">
                <p class="text-lead text-ink">{{ trans_choice('{1}1 line|[2,*]:count lines', $lines->total(), ['count' => number_format($lines->total())]) }}</p>
                <div class="w-32"><x-rows-per-page /></div>
            </div>
            <div class="overflow-x-auto">
                <table @class([
                    'w-full border-collapse text-body',
                    'min-w-[64rem]' => $width >= 8,
                    'min-w-[52rem]' => $width >= 6 && $width < 8,
                    'min-w-[36rem]' => $width < 6,
                ]) data-report="{{ $report }}">
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            @foreach ($table['columns'] as $col)
                                <th scope="col" @class([
                                    't-overline px-3 py-3 font-medium whitespace-nowrap text-ink-muted',
                                    'sticky left-0 z-10 bg-surface-sunk pl-6' => $loop->first,
                                    'pr-6' => $loop->last,
                                    'text-right' => $col['align'] === 'right',
                                ])>{{ $col['label'] }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($table['rows'] as $row)
                            @php
                                $kind = $row['kind'];
                                $drill = $row['drill'];
                                $strong = in_array($kind, ['subtotal', 'total', 'heading'], true);
                                $label = $toneLabel($row['tone']);
                            @endphp
                            @if ($kind === 'heading')
                                <tr wire:key="h-{{ $report }}-{{ $lines->currentPage() }}-{{ $loop->index }}" class="border-b border-line-soft bg-surface-tint">
                                    <td colspan="{{ $width }}" class="t-overline px-6 pt-4 pb-2 font-semibold text-ink">{{ $row['cells'][0] }}</td>
                                </tr>
                            @else
                                <tr wire:key="r-{{ $report }}-{{ $lines->currentPage() }}-{{ $loop->index }}"
                                    @if ($drill) wire:click="openDrill(@js($drill))" data-drill @endif
                                    @class([
                                        'border-b border-line-soft',
                                        'u-row' => $kind === 'row',
                                        'cursor-pointer' => $drill !== null,
                                        'text-ink-muted italic' => $kind === 'opening',
                                        'border-t border-t-line-soft' => $kind === 'subtotal',
                                        'border-t border-t-line bg-surface-sunk' => $kind === 'total',
                                        'bg-error-fill' => $row['tone'] === 'danger',
                                        'bg-warning-fill' => $row['tone'] === 'warn',
                                    ])>
                                    @foreach ($table['columns'] as $i => $col)
                                        @php $cell = $row['cells'][$i] ?? null; @endphp
                                        <td @class([
                                            'px-3 py-2.5 align-top',
                                            'sticky left-0 z-10 pl-6' => $i === 0,
                                            'pr-6' => $loop->last,
                                            'bg-surface-raised' => $i === 0 && in_array($kind, ['row', 'subtotal', 'opening'], true) && $row['tone'] === null,
                                            'bg-error-fill' => $i === 0 && $row['tone'] === 'danger',
                                            'bg-warning-fill' => $i === 0 && $row['tone'] === 'warn',
                                            'bg-surface-sunk' => $i === 0 && $kind === 'total',
                                            'pl-10' => $i === 0 && $kind === 'row' && ! in_array($report, ['item', 'low', 'idle'], true),
                                            't-num text-right whitespace-nowrap' => $col['align'] === 'right',
                                            't-num whitespace-nowrap' => $col['type'] === 'date',
                                            'font-semibold text-ink' => $strong,
                                        ])>
                                            @if ($i === 0 && $drill !== null)
                                                <button type="button" wire:click.stop="openDrill(@js($drill))"
                                                    class="text-left text-ink underline decoration-line underline-offset-4 hover:text-copper-text hover:decoration-copper focus-visible:outline-2 focus-visible:outline-copper"
                                                    title="{{ __('See the entries behind this') }}">{{ $show($cell, $col['type']) }}</button>
                                                @if ($label)
                                                    <span @class(['t-overline ml-2 inline-block bg-surface-raised px-1.5 py-0.5', 'text-error' => $row['tone'] === 'danger', 'text-warning' => $row['tone'] === 'warn'])>{{ $label }}</span>
                                                @endif
                                            @elseif ($i === 1 && $row['link'] !== null && $cell !== null)
                                                <a href="{{ $row['link'] }}" wire:navigate class="t-num text-ink underline decoration-line underline-offset-4 hover:text-copper-text hover:decoration-copper">{{ $cell }}</a>
                                            @else
                                                {{ $show($cell, $col['type']) }}
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                            @endif
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($lines->hasPages())
                <div class="overflow-x-auto border-t border-line-soft px-6 py-5">{{ $lines->onEachSide(0)->links() }}</div>
            @endif
        @endif
    </div>
</x-card>

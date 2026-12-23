{{--
 | The last cells of one row or total on Fee collection head-wise: Payable,
 | Concession, Waive off, Paid, Balance, Receipts - FeeStandingFigures'
 | figures, in that column order. Balance below zero (more came in than was
 | payable) keeps its minus sign.
 | Needs $f (the figures) and $cell (the money formatter); $dusk optional.
--}}
@php
    $owing = (float) $f['balance'];
    $balanceText = abs($owing) > 0.004 ? ($owing < 0 ? '−' : '').\App\Support\Fees\Money::group(abs($owing)) : '–';
@endphp
<td class="t-num border-l border-line px-2.5 py-3 text-right whitespace-nowrap" @isset($dusk) dusk="{{ $dusk }}-payable" @endisset>{{ $cell($f['payable']) }}</td>
<td class="t-num px-2.5 py-3 text-right whitespace-nowrap text-ink-muted italic">{{ $cell($f['concession']) }}</td>
<td class="t-num px-2.5 py-3 text-right whitespace-nowrap text-ink-muted italic">{{ $cell($f['waiver']) }}</td>
<td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink" @isset($dusk) dusk="{{ $dusk }}-total" @endisset>{{ $cell($f['total']) }}</td>
<td @class(['t-num px-2.5 py-3 text-right whitespace-nowrap', 'text-error' => $owing > 0.004]) @isset($dusk) dusk="{{ $dusk }}-balance" @endisset>{{ $balanceText }}</td>
<td class="t-num px-4 py-3 text-right whitespace-nowrap text-ink-muted">{{ $f['receipts'] }}</td>

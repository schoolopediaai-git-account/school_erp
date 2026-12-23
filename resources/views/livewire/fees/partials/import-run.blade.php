{{--
 | A big fee payments sheet imported in the background (owner, 2026-11-18):
 | where it is, the report so far, Stop and Carry on. The page polls while it
 | runs (wire:poll on the root), and the poll works the queue itself.
 |
 | $run      the FeePaymentImportRun
 | $runView  FeePaymentImportRunService::view()
 |
 | While it runs, the rest of the app stays open (owner, 2026-11-25: "block
 | karne ke badle upload process page main show karo and main dusre page pe
 | kaam kar pau"): the progress is shown here on the page only, and the
 | import goes on on the server while the person works elsewhere. Stop asks
 | on this card. (Until 2026-11-25 a box locked the rest of the app.)
--}}
@php
    use App\Livewire\Fees\FeePaymentImport;
    use App\Models\FeePaymentImportRun;

    $v = $runView;
    $totals = $v['totals'];
    $title = match ($v['status']) {
        FeePaymentImportRun::WAITING => __('Importing in the background'),
        FeePaymentImportRun::DONE => __('Imported'),
        FeePaymentImportRun::STOPPED => __('Import stopped'),
        default => __('Import stopped part way'),
    };
@endphp

<x-card tone="raised" accent="copper" :lift="false" :title="$title">
    <x-slot:action>
        <span class="t-overline truncate text-ink-muted">{{ $session?->name }} · {{ $v['file'] }}</span>
    </x-slot:action>

    <div class="flex flex-col gap-8" data-import-state="run-{{ strtolower($v['status']) }}" data-run="{{ $run->id }}">
        @if ($v['waiting'])
            <div class="flex flex-col gap-3" data-run-progress>
                <p class="max-w-prose border-l-[3px] border-l-copper pl-4 text-body leading-6 text-ink-soft">
                    {{ __('The sheet has more than :count rows, so it is imported on the server, a few rows at a time. You can work on other pages or close this one: the import goes on. Come back here to see where it is.', ['count' => number_format($backgroundAbove)]) }}
                </p>
                <div class="flex items-baseline justify-between gap-4">
                    <span class="text-body text-ink">{{ $v['step'] }}</span>
                    <span class="t-num text-sm text-ink-muted" data-run-count>{{ __(':done of :total rows', ['done' => number_format($v['rows_done']), 'total' => number_format($v['rows_total'])]) }} · {{ $v['percent'] }}%</span>
                </div>
                <div class="h-2 w-full bg-surface-sunk" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $v['percent'] }}">
                    <div class="h-2 bg-copper transition-[width] duration-500" style="width: {{ $v['percent'] }}%"></div>
                </div>
                @if ($v['stale'])
                    <p class="text-sm text-error" data-run-stale>
                        {{ __('Nothing has moved for a while (the server may have restarted). Press Carry on: it goes on from where it stopped and brings no row in twice.') }}
                    </p>
                @endif
            </div>
        @else
            @if ($v['error'] && $v['status'] !== FeePaymentImportRun::DONE)
                <p class="max-w-prose border-l-[3px] border-l-error pl-4 text-body leading-6 text-ink-soft" data-run-error>
                    {{ $v['error'] }}
                    {{ __(':done of :total rows were done. Carry on goes on from there; no row is brought in twice.', ['done' => number_format($v['rows_done']), 'total' => number_format($v['rows_total'])]) }}
                </p>
            @endif
        @endif

        <dl class="grid grid-cols-2 gap-px border border-line bg-line sm:grid-cols-4" data-totals>
            <div class="bg-surface-raised px-5 py-4">
                <dt class="t-overline text-ink-muted">{{ __('Rows imported') }}</dt>
                <dd class="t-num pt-1 text-2xl text-ink" data-count="rows-in">{{ number_format($totals['rows_in']) }}</dd>
            </div>
            <div class="bg-surface-raised px-5 py-4">
                <dt class="t-overline text-ink-muted">{{ __('Rows left out') }}</dt>
                <dd @class(['t-num pt-1 text-2xl', 'text-error' => $totals['rows_out'] > 0, 'text-ink' => $totals['rows_out'] === 0]) data-count="rows-out">{{ number_format($totals['rows_out']) }}</dd>
            </div>
            <div class="bg-surface-raised px-5 py-4">
                <dt class="t-overline text-ink-muted">{{ __('Receipts') }}</dt>
                <dd class="t-num pt-1 text-2xl text-ink" data-count="receipts">{{ number_format($totals['receipts']) }}</dd>
            </div>
            <div class="bg-surface-raised px-5 py-4">
                <dt class="t-overline text-ink-muted">{{ __('Money received') }}</dt>
                <dd class="t-num pt-1 text-2xl text-ink" data-count="received">{{ FeePaymentImport::rupees($totals['received']) }}</dd>
            </div>
            <div class="bg-surface-raised px-5 py-4">
                <dt class="t-overline text-ink-muted">{{ __('Fees paid') }}</dt>
                <dd class="t-num pt-1 text-lg text-ink">{{ FeePaymentImport::rupees($totals['paid']) }}</dd>
            </div>
            <div class="bg-surface-raised px-5 py-4">
                <dt class="t-overline text-ink-muted">{{ __('Fine') }}</dt>
                <dd class="t-num pt-1 text-lg text-ink">{{ FeePaymentImport::rupees($totals['fine']) }}</dd>
            </div>
            <div class="bg-surface-raised px-5 py-4">
                <dt class="t-overline text-ink-muted">{{ __('Concession') }}</dt>
                <dd class="t-num pt-1 text-lg text-ink">{{ FeePaymentImport::rupees($totals['concession']) }}</dd>
            </div>
            <div class="bg-surface-raised px-5 py-4">
                <dt class="t-overline text-ink-muted">{{ __('Discount') }}</dt>
                <dd class="t-num pt-1 text-lg text-ink">{{ FeePaymentImport::rupees($totals['discount']) }}</dd>
            </div>
        </dl>

        @if ($v['dues'] !== [] || $v['transport'] !== [])
            <p class="text-sm text-ink-muted" data-run-setup>
                {{ __('Previous year dues entered for :dues students; transport fees given to :transport students.', ['dues' => count($v['dues']), 'transport' => count($v['transport'])]) }}
            </p>
        @endif

        @if ($v['rejected'] !== [])
            <div class="flex flex-col gap-3">
                <h3 class="t-title text-lg">{{ trans_choice('{1}1 row left out so far|[2,*]:count rows left out so far', $totals['rows_out'], ['count' => number_format($totals['rows_out'])]) }}</h3>
                <p class="text-sm text-ink-muted">
                    {{ __('Fix these in the Excel (or in the ERP: give the student fees, add the student) and upload it again. Rows already brought in are not brought in twice.') }}
                    @if ($totals['rows_out'] > count($v['rejected']))
                        {{ __('The first :count are shown; the report has them all.', ['count' => count($v['rejected'])]) }}
                    @endif
                </p>
                <div class="overflow-x-auto md:-mx-6">
                    <table class="w-full min-w-[44rem] border-collapse text-body" data-stack data-pin="1">
                        <thead>
                            <tr class="border-b border-line">
                                <th class="px-6 py-3 t-overline text-left text-ink-muted">{{ __('Row') }}</th>
                                <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Student') }}</th>
                                <th class="px-4 py-3 t-overline text-right text-ink-muted">{{ __('Amount') }}</th>
                                <th class="px-6 py-3 t-overline text-left text-ink-muted">{{ __('Why') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($v['rejected'] as $r)
                                <tr class="border-b border-line-soft align-top" wire:key="run-out-{{ $r['row'] }}" data-rejected="{{ $r['row'] }}">
                                    <td data-label="{{ __('Row') }}" class="t-num px-6 py-3 text-ink">{{ $r['row'] }}</td>
                                    <td data-label="{{ __('Student') }}" class="px-4 py-3 text-ink-soft">{{ $r['admission_no'] ?? '—' }} · {{ $r['name'] ?? '—' }}</td>
                                    <td data-label="{{ __('Amount') }}" class="t-num px-4 py-3 text-right text-ink-soft">{{ $r['amount'] !== null ? FeePaymentImport::rupees((float) $r['amount']) : '—' }}</td>
                                    <td data-label="{{ __('Why') }}" class="px-6 py-3 text-error">{{ $r['reason'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        <div class="flex flex-col gap-3 border-t border-line-soft pt-6 sm:flex-row sm:flex-wrap sm:items-center">
            @if (! $v['waiting'] && $v['status'] !== FeePaymentImportRun::DONE)
                <x-button wire:click="resumeRun" wire:loading.attr="disabled" wire:target="resumeRun" dusk="resume-run">{{ __('Carry on') }}</x-button>
            @elseif ($v['stale'])
                <x-button wire:click="resumeRun" wire:loading.attr="disabled" wire:target="resumeRun" dusk="resume-run">{{ __('Carry on') }}</x-button>
            @endif
            <x-button variant="ghost" wire:click="downloadRunReport" wire:loading.attr="disabled" wire:target="downloadRunReport" dusk="download-run-report">
                {{ $v['waiting'] ? __('Download the report so far') : __('Download the report') }}
            </x-button>
            @if ($totals['rows_out'] > 0)
                <x-not-imported-button :count="$totals['rows_out']" wire:click="downloadRunNotImported" wire:target="downloadRunNotImported" dusk="download-run-not-imported" />
            @endif
            @if ($v['waiting'])
                <x-button variant="ghost" wire:click="askStop" dusk="stop-run">{{ __('Stop the import') }}</x-button>
            @else
                <x-button variant="ghost" wire:click="closeRun" dusk="close-run">{{ __('Import another file') }}</x-button>
            @endif
        </div>

        @if ($v['waiting'] && $confirmingStop)
            {{-- Stop asks here, on the card: the app's own question, never the browser's. --}}
            <div class="flex flex-col gap-3 border-l-[3px] border-l-error bg-surface-sunk px-4 py-3" data-confirm-stop>
                <p class="text-body font-medium text-ink">{{ __('Stop the import?') }}</p>
                <p class="text-sm leading-6 text-ink-soft">{{ __('Rows already imported stay in. The rest is not imported until you press Carry on.') }}</p>
                <div class="flex flex-wrap gap-3">
                    <x-button variant="danger" wire:click="stopRun" wire:loading.attr="disabled" wire:target="stopRun" dusk="confirm-stop-run">{{ __('Stop') }}</x-button>
                    <x-button variant="ghost" wire:click="$set('confirmingStop', false)">{{ __('Cancel') }}</x-button>
                </div>
            </div>
        @endif
    </div>
</x-card>

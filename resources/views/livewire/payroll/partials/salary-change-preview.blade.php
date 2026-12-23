{{--
 | What a template change or a raise would do, staff by staff (Salary setup,
 | payroll design §4.3, §4.4). Shown in a drawer before Apply; nothing here
 | is saved. Expects $preview from SalarySetupService::previewTemplateChange()
 | or previewRaise(), and $dusk.
--}}
@php
    use App\Livewire\Payroll\SalarySetup as Screen;

    $totals = $preview['totals'];
    // Only the people something happens to: a row of "No change" for
    // everybody else is noise on a long staff list.
    $shown = array_values(array_filter($preview['rows'], fn (array $r) => $r['changed'] || $r['error'] !== null));
@endphp
<section class="flex flex-col gap-4" aria-live="polite" dusk="{{ $dusk }}">
    <h3 class="t-title text-xl">{{ __('Who changes') }}</h3>

    @if ($shown === [])
        <div class="px-2 py-10 text-center" dusk="{{ $dusk }}-nobody">
            <p class="text-lead text-ink">{{ __('Nobody to change') }}</p>
            <p class="mt-1 text-body text-ink-muted">{{ $preview['rows'] === [] ? __('No working staff have a salary this applies to on that date.') : __('Every salary this applies to already says this. Nothing would change.') }}</p>
        </div>
    @else
        <dl class="grid max-w-xl grid-cols-1 gap-3 border-y border-line py-4" dusk="{{ $dusk }}-totals">
            <div class="flex flex-wrap items-baseline justify-between gap-3">
                <dt class="t-overline text-ink-muted">{{ __('Salaries that change') }}</dt>
                <dd class="t-num font-medium text-ink">{{ $totals['changed'] }}</dd>
            </div>
            <div class="flex flex-wrap items-baseline justify-between gap-3">
                <dt class="t-overline text-ink-muted">{{ __('Monthly gross, all of them') }}</dt>
                <dd class="t-num text-ink">{{ Screen::rupees($totals['gross_before']) }} → {{ Screen::rupees($totals['gross_after']) }}</dd>
            </div>
            <div class="flex flex-wrap items-baseline justify-between gap-3">
                <dt class="t-overline text-ink-muted">{{ __('Difference a month') }}</dt>
                <dd class="t-num font-medium text-ink" dusk="{{ $dusk }}-difference">{{ Screen::signed($totals['difference']) }}</dd>
            </div>
            @if ($totals['skipped'] > 0)
                <div class="flex flex-wrap items-baseline justify-between gap-3">
                    <dt class="t-overline text-warning">{{ __('Left out') }}</dt>
                    <dd class="t-num text-warning">{{ $totals['skipped'] }}</dd>
                </div>
            @endif
        </dl>

        <div class="overflow-x-auto md:-mx-6">
            <table class="w-full min-w-[46rem] border-collapse text-body" data-stack data-pin="1">
                <thead>
                    <tr class="bg-surface-sunk text-left">
                        <th class="t-overline px-6 py-3 text-ink-muted">{{ __('Staff') }}</th>
                        <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Gross now') }}</th>
                        <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Gross after') }}</th>
                        <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Difference') }}</th>
                        <th class="t-overline px-6 py-3 text-right text-ink-muted">{{ __('Take-home after') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($shown as $row)
                        <tr class="border-b border-line-soft last:border-0" wire:key="{{ $dusk }}-{{ $row['staff_id'] }}">
                            <td class="px-6 py-3" data-cell="identity">
                                <span class="block font-medium text-ink">{{ $row['name'] }}</span>
                                <span class="t-num block text-sm text-ink-muted">{{ $row['employee_code'] }}</span>
                            </td>
                            @if ($row['error'] !== null)
                                <td colspan="4" class="px-3 py-3 text-sm text-warning" data-label="{{ __('Left out') }}">{{ __('Left out:') }} {{ $row['error'] }}</td>
                            @else
                                <td class="t-num px-3 py-3 text-right whitespace-nowrap" data-label="{{ __('Gross now') }}">{{ Screen::rupees($row['gross_before']) }}</td>
                                <td class="t-num px-3 py-3 text-right whitespace-nowrap" data-label="{{ __('Gross after') }}">{{ Screen::rupees($row['gross_after']) }}</td>
                                <td class="t-num px-3 py-3 text-right font-medium whitespace-nowrap text-ink" data-label="{{ __('Difference') }}">{{ Screen::signed($row['difference']) }}</td>
                                <td class="t-num px-6 py-3 text-right whitespace-nowrap" data-label="{{ __('Take-home after') }}">{{ Screen::rupees($row['net_after']) }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>

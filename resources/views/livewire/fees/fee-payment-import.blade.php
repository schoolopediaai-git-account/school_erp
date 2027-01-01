{{--
 | Import old fee payments (owner, 2026-11-06).
 |
 | Download the Excel made from Fee setup -> fill "Fee Payments" -> upload and
 | Check (nothing written) -> the totals, previous-year dues to enter, and every
 | row left out with why -> Import, behind the app's own confirm -> the same,
 | done, and the report workbook.
--}}
@php use App\Livewire\Fees\FeePaymentImport; @endphp
<div class="flex flex-col gap-10" @if ($runView && $runView['waiting']) wire:poll.5s.keep-alive="pollRun" @endif>
    <x-busy-overlay
        :upload="__('Uploading the file…')"
        :targets="[
            'check' => __('Checking the file…'),
            'import' => __('Importing the payments… this can take a minute.'),
            'downloadReport,downloadNotImported' => __('Making the file to download…'),
        ]"
        :background="$background"
    />
    {{-- The import runs in parts (owner, 2026-11-14): each part, once in,
         renders a new key here, and that asks for the next one. --}}
    @if ($running)
        <div wire:key="import-part-{{ $partsDone }}" x-init="$wire.importNext({{ $partsDone }})" hidden data-import-part="{{ $partsDone }}"></div>
    @endif
    {{-- Check, one row a request (owner, 2026-11-26): each row, once
         checked, renders a new key here, and that asks for the next. --}}
    @if ($checking)
        {{-- No answer (the host cut the request off) or a failed request:
             the check stops with a reason, never left hanging. --}}
        <div wire:key="check-row-{{ $checkDone }}" hidden data-check-row="{{ $checkDone }}"
             x-data="{
                 wait: null,
                 init() {
                     this.wait = setTimeout(() => $wire.checkStopped({{ $checkDone }}, 'timeout'), {{ FeePaymentImport::CHECK_WAIT_SECONDS * 1000 }});
                     $wire.checkNext({{ $checkDone }}).catch(() => { clearTimeout(this.wait); $wire.checkStopped({{ $checkDone }}, 'error'); });
                 },
                 destroy() { clearTimeout(this.wait); },
             }"></div>
    @endif
    <x-page-header
        :title="__('Import old fee payments')"
        :subtitle="__('Fees your school took before this ERP: type them in the Excel made from your Fee setup and upload it. Each payment becomes a receipt, with its fine, concession and discount.')"
    >
        <x-slot:actions>
            <x-button variant="ghost" :href="route('fees.import.template')" dusk="download-template">
                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M8 2.5v8M4.5 7 8 10.5 11.5 7M2.5 13.5h11"/></svg>
                {{ __('Download the Excel') }}
            </x-button>
        </x-slot:actions>
    </x-page-header>

    @if ($checkStopped)
        <div class="flex flex-col gap-3 border-l-[3px] border-l-error bg-error-fill px-6 py-5" role="alert" data-check-stopped>
            <p class="t-overline text-error">{{ __('Check stopped') }}</p>
            <p class="text-body text-ink">
                @if ($checkStopped['at'])
                    {{ __('The check stopped at :row, after :done of :total rows.', ['row' => $checkStopped['at'], 'done' => number_format($checkStopped['done']), 'total' => number_format($checkStopped['total'])]) }}
                @else
                    {{ __('The check stopped after :done of :total rows.', ['done' => number_format($checkStopped['done']), 'total' => number_format($checkStopped['total'])]) }}
                @endif
            </p>
            <p class="text-body text-ink"><span class="text-ink-muted">{{ __('Reason:') }}</span> {{ $checkStopped['reason'] }}</p>
            <p class="text-sm text-ink-muted">{{ __('Nothing was saved. Look at that row in the Excel, fix it or take it out, and upload the file again.') }}</p>
            <div><x-button variant="ghost" type="button" wire:click="startOver" dusk="check-stopped-start-over">{{ __('Start over') }}</x-button></div>
        </div>
    @endif

    @if ($run && $runView)
        {{-- ====================================== big sheet, in the background --}}
        @include('livewire.fees.partials.import-run')
    @elseif ($closed)
        <x-card tone="raised" accent="copper" :lift="false">
            <div class="flex flex-col items-start gap-2 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-8" data-import-state="closed">
                <p class="t-overline text-ink-muted">{{ __('Read only') }}</p>
                <p class="text-body leading-6 text-ink-soft">
                    {{ $session ? __('The :session session is closed, so no fees can be brought into it.', ['session' => $session->name]) : __('There is no current session yet. Start one on Sessions first.') }}
                </p>
            </div>
        </x-card>
    @elseif ($totals !== null)
        {{-- ================================================ checked / done --}}
        <x-card tone="raised" accent="copper" :lift="false" :title="$done ? __('Imported') : __('Check before importing')">
            <x-slot:action>
                <span class="t-overline truncate text-ink-muted">{{ $session->name }} · {{ $fileName }}</span>
            </x-slot:action>

            <div class="flex flex-col gap-8" data-import-state="{{ $done ? 'done' : 'checked' }}">
                @unless ($done)
                    <p class="max-w-prose border-l-[3px] border-l-copper pl-4 text-body leading-6 text-ink-soft">
                        {{ __('Nothing has been saved yet. This is what Import will do.') }}
                    </p>
                @endunless

                <dl class="grid grid-cols-2 gap-px border border-line bg-line sm:grid-cols-4" data-totals>
                    <div class="bg-surface-raised px-5 py-4">
                        <dt class="t-overline text-ink-muted">{{ $done ? __('Rows imported') : __('Rows that will come in') }}</dt>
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

                @if ($dues !== [])
                    <div class="flex flex-col gap-3" data-dues>
                        <h3 class="t-title text-lg">{{ $done ? __('Previous year dues entered') : __('Previous year dues to enter') }}</h3>
                        <p class="text-sm text-ink-muted">{{ __('These students get previous year fees from the sheet: what the rows paid and let off. Rows of 2025-26 count too. Unpaid dues already entered are raised to the total in the sheet.') }}</p>
                        <ul class="flex flex-col gap-1 text-body text-ink-soft">
                            @foreach ($dues as $i => $due)
                                <li wire:key="due-{{ $i }}">{{ $due['admission_no'] }} · {{ $due['name'] }} · <span class="t-num">{{ FeePaymentImport::rupees($due['amount']) }}</span> {{ __('for :year', ['year' => $due['for_year']]) }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if ($transport !== [])
                    <div class="flex flex-col gap-3" data-transport>
                        <h3 class="t-title text-lg">{{ $done ? __('Transport fees given') : __('Transport fees to give') }}</h3>
                        <p class="text-sm text-ink-muted">{{ __('These students get a transport fee from the sheet: what their Transport Fee rows paid and let off, as one line, the same as Collect fees -> Transport fees. An unpaid transport fee already given is raised to the total in the sheet.') }}</p>
                        <ul class="flex flex-col gap-1 text-body text-ink-soft">
                            @foreach ($transport as $i => $fee)
                                <li wire:key="transport-{{ $i }}">{{ $fee['admission_no'] }} · {{ $fee['name'] }} · <span class="t-num">{{ FeePaymentImport::rupees($fee['amount']) }}</span></li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if ($done && $lateFee === FeePaymentImport::LATE_FEE_OFF)
                    <p class="max-w-prose border-l-[3px] border-l-copper pl-4 text-body leading-6 text-ink-soft" data-late-fee-off>
                        {{ __('The automatic late fee is now off (Fee setup -> Late fee: No late fee). Turn it on there again when you want it.') }}
                    </p>
                @endif

                @if ($rejected !== [])
                    <div class="flex flex-col gap-3">
                        <h3 class="t-title text-lg">{{ trans_choice('{1}1 row left out|[2,*]:count rows left out', $totals['rows_out'], ['count' => number_format($totals['rows_out'])]) }}</h3>
                        <p class="text-sm text-ink-muted">
                            {{ __('Fix these in the Excel (or in the ERP: give the student fees, add the student) and upload it again. Rows already brought in are not brought in twice.') }}
                            @if ($totals['rows_out'] > $listed)
                                {{ __('The first :count are shown; the report has them all.', ['count' => $listed]) }}
                            @endif
                        </p>
                        @if ($notImported)
                            <div><x-not-imported-button :count="$totals['rows_out']" wire:click="downloadNotImported" wire:target="downloadNotImported" dusk="download-not-imported" /></div>
                        @endif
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
                                    @foreach ($rejected as $r)
                                        <tr class="border-b border-line-soft align-top" wire:key="out-{{ $r['row'] }}" data-rejected="{{ $r['row'] }}">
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

                @if (! $done && ($replaced['receipts'] ?? 0) > 0)
                    <p class="text-sm leading-6 text-warning" dusk="replace-note">
                        {{ __('Import deletes first what an earlier import brought in for :students students of this sheet: :receipts receipts of :amount. Their rows then come in again from this sheet.', [
                            'students' => number_format($replaced['students']),
                            'receipts' => number_format($replaced['receipts']),
                            'amount' => FeePaymentImport::rupees($replaced['amount']),
                        ]) }}
                    </p>
                @endif

                <div class="flex flex-col gap-3 border-t border-line-soft pt-6 sm:flex-row sm:flex-wrap sm:items-center">
                    @if (! $done && $totals['rows_in'] > 0)
                        <x-button wire:click="askImport" dusk="import-payments">{{ __('Import') }}</x-button>
                    @endif
                    <x-button variant="ghost" wire:click="downloadReport" wire:loading.attr="disabled" wire:target="downloadReport" dusk="download-report">{{ __('Download the report') }}</x-button>
                    <x-button variant="ghost" wire:click="startOver" dusk="start-over">{{ $done ? __('Import another file') : __('Upload a different file') }}</x-button>
                    @if (! $done && $totals['rows_in'] === 0)
                        <p class="text-sm text-ink-muted">{{ __('No row can come in yet. Fix the rows left out and upload the file again.') }}</p>
                    @endif
                </div>
            </div>
        </x-card>
    @else
        {{-- ========================================================= upload --}}
        <x-card tone="raised" accent="copper" :lift="false">
            <div class="grid gap-8 lg:grid-cols-2 lg:gap-10">
                <div class="flex min-w-0 flex-col gap-4">
                    <h2 class="t-title text-xl">{{ __('How it works') }}</h2>
                    <ul class="flex flex-col gap-3 text-body leading-6 text-ink-soft">
                        <li class="border-l-[3px] border-l-copper pl-4">{{ __('1. Download the Excel. It is made from your Fee setup: your fees and instalments, sample rows and your students.') }}</li>
                        <li class="border-l-[3px] border-l-line-strong pl-4">{{ __('2. Type each payment on the "Fee Payments" sheet: one row for each fee paid on a day, with any fine, concession or discount. Fees left from last year too.') }}</li>
                        <li class="border-l-[3px] border-l-line-strong pl-4">{{ __('3. Upload it and press Check. Nothing is saved until you press Import.') }}</li>
                    </ul>
                    @if ($types === [])
                        <p class="border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-sm text-error" role="alert" data-no-types>{{ __('Your Fee setup has no fee with instalments for this session yet. Set the fees up first, then download the Excel.') }}</p>
                    @else
                        <p class="text-sm text-ink-muted">{{ trans_choice('{1}The Excel knows 1 fee and instalment of this session.|[2,*]The Excel knows :count fees and instalments of this session.', count($types), ['count' => count($types)]) }} {{ __('Fees must be given to a student (Fee setup -> Assign fees to students) before their payments can come in.') }}</p>
                    @endif
                </div>

                <div class="flex min-w-0 flex-col gap-5">
                    <h2 class="t-title text-xl">{{ __('Upload the Excel') }}</h2>

                    <form wire:submit="check" class="flex flex-col gap-5">
                        <div class="flex flex-col gap-3 border border-dashed border-line-strong bg-surface-sunk p-5">
                            <label for="import-file" class="t-label text-ink-muted">{{ __('Excel file (.xlsx or .csv, up to 10 MB)') }}</label>

                            @if ($file && ! $errors->has('file'))
                                <p class="flex min-w-0 items-center gap-3">
                                    <span class="truncate font-mono text-sm tracking-[0.06em] text-ink">{{ $file->getClientOriginalName() }}</span>
                                    <button type="button" wire:click="clearFile" class="t-label shrink-0 text-sm text-ink-muted hover:text-error">{{ __('Remove') }}</button>
                                </p>
                            @else
                                <input id="import-file" type="file" dusk="import-file"
                                    accept=".xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv"
                                    wire:model="file"
                                    class="block w-full min-w-0 text-sm text-ink-soft file:mr-4 file:cursor-pointer file:border file:border-line-strong file:bg-surface-raised file:px-3 file:py-2 file:font-mono file:text-xs file:capitalize file:tracking-[0.06em] file:text-ink hover:file:bg-surface-sunk" />
                            @endif

                            <p class="text-sm text-ink-muted" wire:loading wire:target="file">{{ __('Uploading…') }}</p>
                            @error('file') <p class="text-sm text-error" role="alert">{{ $message }}</p> @enderror
                        </div>

                        <div class="flex flex-col gap-4">
                            <x-form.checkbox name="addPreviousDues" wire:model="addPreviousDues" :disabled="! $canDues"
                                :label="__('Add previous year dues from the Previous Year Fee and 2025-26 rows')"
                                :helper="$canDues ? __('Each student gets one previous year fees line, equal to what the rows paid and let off. Unpaid dues already entered are raised to match.') : __('Needs the Previous year pending fees permission. Without it, add the dues on Collect fees first.')" />
                            <x-form.checkbox name="addTransport" wire:model="addTransport" :disabled="! $canTransport"
                                :label="__('Add transport fees from the Transport Fee rows')"
                                :helper="$canTransport ? __('Each student gets one transport fee line, equal to what their Transport Fee rows paid and let off. An unpaid transport fee already given is raised to match.') : __('Needs the Add permission on Fee setup. Without it, give transport fees on Collect fees first.')" />
                            <x-form.checkbox name="replaceEarlier" wire:model="replaceEarlier"
                                :label="__('Replace what was imported before for the students in this sheet')"
                                :helper="__('On: receipts an earlier import brought in for these students are deleted, and the rows of this sheet come in again, matched by admission number. Receipts taken at the counter and students not in the sheet are never touched. Tick it only for the whole corrected sheet, never for the file of rows not imported. Off: rows already imported are left out.')"
                                dusk="replace-earlier" />
                            <x-form.checkbox name="carryOver" wire:model="carryOver"
                                :label="__('Money above an instalment goes on to the next instalments')"
                                :helper="__('Off: a row that pays more than its instalment is left out.')" />
                            <x-form.radio-group name="lateFee" :label="__('Automatic late fee')" wire:model="lateFee"
                                :options="[
                                    FeePaymentImport::LATE_FEE_KEEP => __('Keep it'),
                                    FeePaymentImport::LATE_FEE_OFF => __('Turn it off'),
                                ]" />
                            <p class="-mt-2 text-sm leading-6 text-ink-muted">
                                {{ __('Either way only the fine typed on the sheet is charged on these payments. Keep it: the counter goes on charging late fee on instalments still unpaid. Turn it off: no late fee on any fee until you turn it on again in Fee setup -> Late fee.') }}
                                @unless ($canLateFeeOff)
                                    {{ __('Turning it off needs the Edit permission on Fee setup.') }}
                                @endunless
                            </p>
                        </div>

                        <div class="w-fit">
                            <x-button type="submit" wire:loading.attr="disabled" wire:target="check" :disabled="! $file || $errors->has('file')" dusk="check-sheet">
                                <span wire:loading.remove wire:target="check">{{ __('Check') }}</span>
                                <span wire:loading wire:target="check">{{ __('Reading the Excel…') }}</span>
                            </x-button>
                        </div>
                    </form>
                </div>
            </div>
        </x-card>
    @endif

    {{-- A big sheet's Import only starts the background run, so its answer
         comes back in seconds. Where the host never sends it back (owner,
         2026-11-25: the cover sat on "Reading the file" for half an hour while
         the run went on), the page reloads itself after 90 s and shows the
         run's card. Small sheets import in this request, so never for them. --}}
    @if ($totals && ! $done && ($totals['rows_in'] + $totals['rows_out']) > $backgroundAbove)
        <div hidden wire:ignore data-import-watchdog
            x-data
            x-init="
                if (window.feeImportWatchdog) return;
                window.feeImportWatchdog = true;
                Livewire.hook('commit', ({ commit, succeed, fail }) => {
                    // Only while a big sheet waits for Import (this element is on the page).
                    if (! document.querySelector('[data-import-watchdog]')) return;
                    if (! (commit.calls ?? []).some((call) => call?.method === 'import')) return;
                    const timer = setTimeout(() => { window.busyOverlayLeaving = true; window.location.reload(); }, 90000);
                    succeed(() => clearTimeout(timer));
                    fail(() => clearTimeout(timer));
                });
            "></div>
    @endif

    @if ($confirmingImport && $totals)
        <x-confirm
            variant="primary"
            :title="__('Import these fee payments?')"
            :body="trans_choice('{1}1 row comes in|[2,*]:count rows come in', $totals['rows_in'], ['count' => number_format($totals['rows_in'])]).', '.trans_choice('{0}no receipt|{1}1 receipt|[2,*]:count receipts', $totals['receipts'], ['count' => number_format($totals['receipts'])]).' '.__('of :amount.', ['amount' => FeePaymentImport::rupees($totals['received'])]).' '.($lateFee === FeePaymentImport::LATE_FEE_OFF ? __('The automatic late fee is turned off.') : '').' '.(($replaced['receipts'] ?? 0) > 0 ? __(':receipts receipts imported before for these students are deleted first.', ['receipts' => number_format($replaced['receipts'])]) : '').' '.__('Receipts go into Accounts on their own dates.')"
            :confirm="__('Import')"
            action="import"
            cancel="$set('confirmingImport', false)"
        />
    @endif
</div>

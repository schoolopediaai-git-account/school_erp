{{--
 | Student attendance -> Import from Excel (owner, 2026-11-09).
 |
 | Download the sample -> fill "Student Attendance" -> upload and Check
 | (nothing written) -> the counts and every row left out with why ->
 | Import, behind the app's own confirm -> the same, done.
--}}
<div class="flex flex-col gap-8 sm:gap-10">
    <x-busy-overlay
        :upload="__('Uploading the file…')"
        :targets="[
            'check,replace' => __('Checking the file…'),
            'import' => __('Importing… this can take a minute.'),
            'downloadReport' => __('Making the file to download…'),
        ]"
        :background="$background"
    />
    @if ($running)
        <x-import-parts :part="$partsDone" />
    @endif
    <x-page-header
        :title="__('Import student attendance')"
        :subtitle="__('Attendance kept in Excel: one row for each student on each day. Download the sample file, fill it in and upload it here.')"
    >
        <x-slot:actions>
            <x-button variant="ghost" :href="route('attendance.index')" wire:navigate dusk="back-to-attendance">{{ __('Back to student attendance') }}</x-button>
            <x-button variant="ghost" :href="route('attendance.import.sample')" dusk="download-sample">
                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M8 2.5v8M4.5 7 8 10.5 11.5 7M2.5 13.5h11"/></svg>
                {{ __('Download sample file') }}
            </x-button>
        </x-slot:actions>
    </x-page-header>

    @if ($closed)
        <x-card tone="raised" accent="copper" :lift="false">
            <div class="flex flex-col items-start gap-2 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-8" data-import-state="closed">
                <p class="t-overline text-ink-muted">{{ __('Read only') }}</p>
                <p class="text-body leading-6 text-ink-soft">
                    {{ $session ? __('The :session session is closed, so no attendance can be brought into it.', ['session' => $session->name]) : __('There is no current session yet. Start one on Sessions first.') }}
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
                        <dt class="t-overline text-ink-muted">{{ __('Students') }}</dt>
                        <dd class="t-num pt-1 text-2xl text-ink" data-count="students">{{ number_format($totals['students']) }}</dd>
                    </div>
                    <div class="bg-surface-raised px-5 py-4">
                        <dt class="t-overline text-ink-muted">{{ __('Days') }}</dt>
                        <dd class="t-num pt-1 text-2xl text-ink" data-count="days">{{ number_format($totals['days']) }}</dd>
                    </div>
                </dl>

                @if ($totals['replaced'] > 0)
                    <p class="max-w-prose border-l-[3px] border-l-copper pl-4 text-body leading-6 text-ink-soft" data-replaced>
                        {{ $done
                            ? trans_choice('{1}1 day that was already marked has been changed.|[2,*]:count days that were already marked have been changed.', $totals['replaced'], ['count' => number_format($totals['replaced'])])
                            : trans_choice('{1}1 day is already marked and will be changed.|[2,*]:count days are already marked and will be changed.', $totals['replaced'], ['count' => number_format($totals['replaced'])]) }}
                    </p>
                @endif

                @unless ($done)
                    <x-form.checkbox name="replace" wire:model.live="replace"
                        :label="__('Replace days already marked')"
                        :helper="__('Off: a student\'s day that is already marked in the ERP is left as it is.')" />
                @endunless

                @if ($rejected !== [])
                    <div class="flex flex-col gap-3">
                        <h3 class="t-title text-lg">{{ trans_choice('{1}1 row left out|[2,*]:count rows left out', $totals['rows_out'], ['count' => number_format($totals['rows_out'])]) }}</h3>
                        <p class="text-sm text-ink-muted">
                            {{ __('Download these rows, fix them in that file and upload it here again.') }}
                            @if ($totals['rows_out'] > $listed)
                                {{ __('The first :count are shown. Download the list to see them all.', ['count' => $listed]) }}
                            @endif
                        </p>
                        @if ($report)
                            <div><x-not-imported-button :count="$totals['rows_out']" wire:click="downloadReport" wire:target="downloadReport" dusk="download-left-out" /></div>
                        @endif
                        <div class="overflow-x-auto md:-mx-6">
                            <table class="w-full min-w-160 border-collapse text-body" data-stack data-pin="1">
                                <thead>
                                    <tr class="border-b border-line">
                                        <th class="px-6 py-3 t-overline text-left text-ink-muted">{{ __('Line') }}</th>
                                        <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Student') }}</th>
                                        <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Date') }}</th>
                                        <th class="px-6 py-3 t-overline text-left text-ink-muted">{{ __('Why') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($rejected as $r)
                                        <tr class="border-b border-line-soft align-top" wire:key="out-{{ $r['row'] }}" data-rejected="{{ $r['row'] }}">
                                            <td data-label="{{ __('Line') }}" class="t-num px-6 py-3 text-ink">{{ $r['row'] }}</td>
                                            <td data-label="{{ __('Student') }}" class="px-4 py-3 text-ink-soft">{{ $r['admission_no'] ?? '—' }} · {{ $r['name'] ?? '—' }} <x-rte-badge :rte="$r['rte']" class="ml-1" /></td>
                                            <td data-label="{{ __('Date') }}" class="t-num px-4 py-3 text-ink-soft">{{ $r['date'] ?? '—' }}</td>
                                            <td data-label="{{ __('Why') }}" class="px-6 py-3 text-error">{{ $r['reason'] }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endif

                <div class="flex flex-col gap-3 border-t border-line-soft pt-6 sm:flex-row sm:flex-wrap sm:items-center">
                    @if (! $done && $totals['rows_in'] > 0 && $canImport)
                        <x-button wire:click="askImport" wire:loading.attr="disabled" wire:target="replace,askImport" dusk="import-attendance">{{ __('Import') }}</x-button>
                    @endif
                    <x-button variant="ghost" wire:click="startOver" dusk="start-over">{{ $done ? __('Import another file') : __('Upload a different file') }}</x-button>
                    @if ($done)
                        <x-button variant="ghost" :href="route('attendance.index')" wire:navigate>{{ __('Back to student attendance') }}</x-button>
                    @endif
                    @if (! $done && $totals['rows_in'] === 0)
                        <p class="text-sm text-ink-muted">{{ __('No row can come in yet. Fix the rows left out and upload the file again.') }}</p>
                    @elseif (! $done && ! $canImport)
                        <p class="text-sm text-ink-muted">{{ __('You can check the file, but importing needs the Edit permission on Student attendance.') }}</p>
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
                        <li class="border-l-[3px] border-l-copper pl-4">{{ __('1. Download the sample file. It shows the columns, a few example rows and the list of your students.') }}</li>
                        <li class="border-l-[3px] border-l-line-strong pl-4">{{ __('2. On the "Student Attendance" sheet, type one row for each student on each day: Admission No, Student Name, Class, Section, Date (DD-MM-YYYY), Status and a Remark if needed.') }}</li>
                        <li class="border-l-[3px] border-l-line-strong pl-4">{{ __('3. Upload it and press Check. Nothing is saved until you press Import.') }}</li>
                    </ul>
                    <div class="flex flex-col gap-2" data-codes>
                        <p class="t-label text-ink-muted">{{ __('Status') }}</p>
                        <ul class="flex flex-wrap gap-2">
                            @foreach ($codes as $c)
                                <li class="border border-line px-2 py-1 text-sm text-ink-soft"><span class="font-mono font-medium text-ink">{{ $c['code'] }}</span> = {{ $c['label'] }}</li>
                            @endforeach
                        </ul>
                    </div>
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

                        <x-form.checkbox name="replace" wire:model="replace"
                            :label="__('Replace days already marked')"
                            :helper="__('Off: a student\'s day that is already marked in the ERP is left as it is.')" />

                        <div class="w-fit">
                            {{-- Never disabled from the server: Livewire restores the
                                 attribute it saw when a request began, so a button
                                 disabled before the upload stayed disabled after it.
                                 check() itself asks for a file when there is none. --}}
                            <x-button type="submit" wire:loading.attr="disabled" wire:target="check,file" dusk="check-sheet">
                                <span wire:loading.remove wire:target="check">{{ __('Check') }}</span>
                                <span wire:loading wire:target="check">{{ __('Reading the Excel…') }}</span>
                            </x-button>
                        </div>
                    </form>
                </div>
            </div>
        </x-card>
    @endif

    @if ($confirmingImport && $totals)
        <x-confirm
            variant="primary"
            :title="__('Import this attendance?')"
            :body="trans_choice('{1}1 row comes in|[2,*]:count rows come in', $totals['rows_in'], ['count' => number_format($totals['rows_in'])]).', '.trans_choice('{1}for 1 student|[2,*]for :count students', $totals['students'], ['count' => number_format($totals['students'])]).'. '.($totals['replaced'] > 0 ? trans_choice('{1}1 day already marked is changed.|[2,*]:count days already marked are changed.', $totals['replaced'], ['count' => number_format($totals['replaced'])]) : __('Days already marked are not changed.')).' '.__('No message is sent to parents.')"
            :confirm="__('Import')"
            action="import"
            cancel="$set('confirmingImport', false)"
        />
    @endif
</div>

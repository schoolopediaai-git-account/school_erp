{{-- Exam attendance: the days each student attended, out of the days
     counted, for an exam. Worked out from Student attendance; a figure typed
     here is a correction and wins over the register's. --}}
<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header
        :title="__('Exam attendance')"
        :subtitle="__('Days attended out of days counted, for the report card. It comes from Student attendance — correct a student’s figure here when the register is wrong.')"
    />

    @if ($exams->isEmpty())
        <div class="flex flex-col items-start gap-3 border border-dashed border-line bg-surface-raised px-5 py-10">
            <p class="text-body text-ink-muted">{{ __('There is no exam this session yet.') }}</p>
            @can('exams.setup')
                <x-button size="sm" :href="route('exams.index')" wire:navigate>{{ __('Go to Exams') }}</x-button>
            @endcan
        </div>
    @else
        {{-- ======================================================== criteria --}}
        <x-card :title="__('Select criteria')" tone="raised" :lift="false">
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3 sm:gap-5">
                <div wire:key="att-exam-{{ $examId }}">
                    <x-form.select name="attendanceExam" :label="__('Exam')" keyed required wire:model.live="examId"
                        :options="$exams->mapWithKeys(fn ($e) => [$e->id => $e->name])->all()" />
                </div>
                <div wire:key="att-class-{{ $examId }}">
                    <x-form.select name="attendanceClass" :label="__('Class')" keyed :placeholder="__('Pick a class')" wire:model.live="classId"
                        :disabled="$classOptions === []" :options="$classOptions" />
                </div>
                <div wire:key="att-section-{{ $examId }}-{{ $classId }}">
                    <x-form.select name="attendanceSection" :label="__('Section')" keyed
                        :placeholder="$classId ? __('Pick a section') : __('Pick a class first')" wire:model.live="sectionId"
                        :disabled="! $classId || $sectionOptions === []" :options="$sectionOptions" />
                </div>
            </div>
        </x-card>

        {{-- ================================================== days counted --}}
        @if ($exam && $period)
            <x-card :title="__('Days counted for :exam', ['exam' => $exam->name])" tone="raised" :lift="false">
                <div class="flex flex-col gap-4">
                    <p class="text-body text-ink-soft">
                        {{ __('Student attendance is counted from :from to :to.', [
                            'from' => $period['from']?->format('d/m/Y') ?? '—',
                            'to' => $period['to']?->format('d/m/Y') ?? '—',
                        ]) }}
                        <span class="text-ink-muted">{{ __('Leave a date blank to count from the session’s first day, or up to today.') }}</span>
                    </p>
                    @if ($canEdit)
                        <div class="flex flex-col gap-4 sm:flex-row sm:items-end" wire:key="att-period-{{ $examId }}">
                            <div class="w-full sm:w-44">
                                <x-form.date name="from" :label="__('Count from')" :value="$from" range="any" wire:model="from" />
                            </div>
                            <div class="w-full sm:w-44">
                                <x-form.date name="to" :label="__('Count up to')" :value="$to" range="any" wire:model="to" />
                            </div>
                            <x-button variant="ghost" wire:click="savePeriod">{{ __('Save days counted') }}</x-button>
                        </div>
                    @endif
                </div>
            </x-card>
        @endif

        {{-- ========================================================= the list --}}
        @if ($classOptions === [] && $exam)
            <div class="border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-5">
                <p class="text-body text-ink-soft">{{ __('No class of yours sits :exam.', ['exam' => $exam->name]) }}</p>
            </div>
        @elseif ($sheet === null)
            <div class="border border-dashed border-line bg-surface-raised px-5 py-8">
                <p class="text-body text-ink-muted">{{ __('Pick a class and its section. The list shows as soon as both are chosen.') }}</p>
            </div>
        @elseif ($sheet->isEmpty())
            <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-4 text-body text-ink-soft">{{ __('Nobody is on this list.') }}</p>
        @else
            <x-card tone="raised" :lift="false" accent="copper">
                <div class="flex flex-col gap-4">
                    <p class="text-sm text-ink-muted">
                        {{ __('“From the register” is what Student attendance says. Type a different figure to correct it; empty both boxes, or use “Use register”, to go back.') }}
                    </p>

                    <div class="overflow-x-auto md:-mx-6 md:border-t md:border-line">
                        <table class="w-full border-collapse text-body" data-stack>
                            <thead>
                                <tr class="bg-surface-sunk text-left">
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted md:pl-6">{{ __('Roll · Name') }}</th>
                                    <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Adm no') }}</th>
                                    <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('From the register') }}</th>
                                    <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Days attended') }}</th>
                                    <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Out of') }}</th>
                                    <th class="t-overline px-3 py-3 font-medium text-ink-muted md:pr-6"><span class="sr-only">{{ __('Correction') }}</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($sheet as $row)
                                    @php
                                        $student = $row['enrollment']->student;
                                        $sid = $student->id;
                                        $problem = $problems[$sid] ?? null;
                                    @endphp
                                    <tr wire:key="att-row-{{ $sid }}" @class(['u-row border-b border-line-soft', 'bg-error-fill' => $problem])>
                                        <td class="px-4 py-3 md:pl-6" data-cell="identity">
                                            <span class="t-num mr-2 text-sm text-ink-muted">{{ $row['enrollment']->roll_no ?? '·' }}</span>
                                            <span class="font-medium text-ink">{{ $student->fullName() }}</span>
                                            @if ($problem)
                                                <span class="block text-sm text-error" role="alert">{{ $problem }}</span>
                                            @endif
                                        </td>
                                        <td class="t-num px-3 py-3 text-ink-soft" data-label="{{ __('Adm no') }}">{{ $student->admission_no ?: '—' }}</td>
                                        <td class="t-num px-3 py-3 text-ink-soft" data-label="{{ __('From the register') }}">
                                            {{ $row['auto'] ? \App\Services\MarkEntryService::number($row['auto']['attended']).'/'.$row['auto']['marked'] : __('Not marked') }}
                                        </td>
                                        <td class="px-3 py-3" data-label="{{ __('Days attended') }}">
                                            <input type="text" inputmode="decimal" maxlength="5" autocomplete="off"
                                                wire:model="rows.{{ $sid }}.attended" aria-label="{{ __('Days attended by :name', ['name' => $student->fullName()]) }}"
                                                @class(['u-input t-num w-24 py-1.5', 'border-error' => $problem]) @disabled(! $canEdit) />
                                        </td>
                                        <td class="px-3 py-3" data-label="{{ __('Out of') }}">
                                            <input type="text" inputmode="numeric" maxlength="3" autocomplete="off"
                                                wire:model="rows.{{ $sid }}.out_of" aria-label="{{ __('Days counted for :name', ['name' => $student->fullName()]) }}"
                                                @class(['u-input t-num w-24 py-1.5', 'border-error' => $problem]) @disabled(! $canEdit) />
                                        </td>
                                        <td class="px-3 py-3 md:pr-6">
                                            @if ($row['corrected'])
                                                <span class="flex flex-wrap items-center gap-2">
                                                    <span class="t-label bg-warning-fill px-2 py-1 text-sm text-ink">{{ __('Corrected') }}</span>
                                                    @if ($canEdit)
                                                        <x-button variant="ghost" size="sm" wire:click="useRegister({{ $sid }})">{{ __('Use register') }}</x-button>
                                                    @endif
                                                </span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </x-card>

            @if ($canEdit)
                <div class="sticky bottom-0 z-20 flex flex-wrap items-center justify-between gap-3 border border-line bg-surface-raised px-3 py-2 sm:px-5 sm:py-3">
                    <p class="text-body text-ink-soft">
                        {{ trans_choice('{1}1 student|[2,*]:count students', $sheet->count(), ['count' => $sheet->count()]) }}
                        · {{ trans_choice('{0}none corrected|{1}1 corrected|[2,*]:count corrected', $sheet->where('corrected', true)->count(), ['count' => $sheet->where('corrected', true)->count()]) }}
                    </p>
                    <x-button wire:click="save" wire:loading.attr="disabled">{{ __('Save') }}</x-button>
                </div>
            @endif
        @endif
    @endif
</div>

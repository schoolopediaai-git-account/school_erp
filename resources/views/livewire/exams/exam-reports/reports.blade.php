@php
    $fileLabel = fn (string $file) => match ($file) {
        'pdf' => __('Print'),
        'xlsx' => __('Excel'),
        default => __('Print · Excel'),
    };
    $options = $meta['options'] ?? [];
    $isCard = ($meta['group'] ?? null) === 'cards';
    $examKey = implode('-', $examIds);
@endphp

{{-- The report is the page's (the sidebar picks it); only the toolsheets
     page chooses between its three here. --}}
<div class="flex flex-col gap-6">
    @if (count($choices) > 1)
        <div class="flex flex-wrap border border-line self-start" role="group" aria-label="{{ __('Which toolsheet') }}">
            @foreach ($choices as $key => $title)
                <button type="button" wire:click="pick('{{ $key }}')" aria-pressed="{{ $report === $key ? 'true' : 'false' }}"
                    @class([
                        't-label px-4 py-2 transition-colors',
                        'bg-copper text-ink-invert' => $report === $key,
                        'bg-surface-raised text-ink-soft hover:text-ink' => $report !== $key,
                    ])>{{ ucfirst(\Illuminate\Support\Str::after($title, '— ')) }}</button>
            @endforeach
        </div>
    @endif

    <div class="flex min-w-0 flex-col gap-6">
        @if (! $meta)
            <div class="flex flex-col items-start gap-2 border border-dashed border-line bg-surface-raised px-5 py-10">
                <p class="text-body text-ink-soft">{{ __('Pick a report. Each one asks only for what it needs — the exam, the class and section, and its own choices.') }}</p>
                <p class="text-sm text-ink-muted">{{ __('Every figure is worked out from the marks as they are when you open it, by the rules on Report rules.') }}</p>
            </div>
        @elseif (! $anyExam)
            <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-warning bg-warning-fill px-5 py-5">
                <p class="text-body text-ink">{{ __('No exam this session has a marks distribution yet, so there is nothing to report on.') }}</p>
                @can('exams.marks')
                    <x-button size="sm" variant="ghost" :href="route('exams.marks')" wire:navigate>{{ __('Set a marks distribution') }}</x-button>
                @else
                    <p class="text-sm text-ink-muted">{{ __('The office sets it on Examination → Marks distribution.') }}</p>
                @endcan
            </div>
        @else
            {{-- The page header already names the report; only the toolsheets
                 page, which switches between three, says which one here. --}}
            <x-card :title="$page === 'toolsheets' ? $meta['title'] : null" tone="raised" :lift="false" wire:key="criteria-{{ $report }}">
                <div class="flex flex-col gap-6">
                    @if ($page === 'toolsheets')
                        <p class="-mt-2 text-body text-ink-soft">{{ $meta['what'] }}</p>
                    @endif

                    {{-- ============================================== who --}}
                    {{-- Class, section and stream (when the class has streams) first;
                         the exam lists only the class's exams (owner, 2026-12-09). --}}
                    @php $cols = 2 + ($streamOptions !== [] ? 1 : 0) + ($meta['exams'] === 'one' ? 1 : 0); @endphp
                    @php $span = match ($cols) { 4 => 'sm:col-span-6 lg:col-span-3', 3 => 'sm:col-span-6 lg:col-span-4', default => 'sm:col-span-6' }; @endphp
                    <div class="grid grid-cols-1 gap-5 sm:grid-cols-12">
                        <div class="{{ $span }}" wire:key="rep-class-{{ $report }}-{{ $classId }}">
                            <x-form.select name="classId" :label="__('Class')" keyed required wire:model.live="classId"
                                :placeholder="__('Pick a class')" :disabled="$classOptions === []"
                                :options="$classOptions" />
                        </div>
                        <div class="{{ $span }}" wire:key="rep-section-{{ $classId }}-{{ $sectionId }}">
                            <x-form.select name="sectionId" :label="__('Section')" keyed required wire:model.live="sectionId"
                                :placeholder="$class ? __('Pick a section') : __('Pick a class first')" :disabled="! $class"
                                :options="$sectionOptions" />
                        </div>
                        @if ($streamOptions !== [])
                            <div class="{{ $span }}" wire:key="rep-stream-{{ $classId }}-{{ $sectionId }}-{{ $streamId }}">
                                <x-form.select name="streamId" :label="__('Stream')" keyed wire:model.live="streamId" :placeholder="__('All streams')"
                                    :options="$streamOptions" />
                            </div>
                        @endif
                        @if ($meta['exams'] === 'one')
                            <div class="{{ $span }}" wire:key="rep-exam-{{ $report }}-{{ $classId }}-{{ $examKey }}">
                                <x-form.select name="reportExam" :label="__('Exam')" keyed required :selected="$examIds[0] ?? null"
                                    :placeholder="$class ? __('Pick an exam') : __('Pick a class first')" :disabled="$examOptions === []"
                                    x-on:change="$wire.pickExam($event.target.value)"
                                    :options="$examOptions" />
                            </div>
                        @endif
                    </div>

                    @if ($classOptions === [])
                        <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-4 py-3 text-body text-ink-soft">
                            @if ($meta['classes'] === 'split')
                                {{ __('No class has an exam with a part besides the written paper, so there is no internal assessment to put beside it.') }}
                            @elseif ($meta['classes'] === 'carried')
                                {{ __('No class has an exam with a part brought in from earlier tests (like PT from PT-1, PT-2, PT-3).') }}
                            @else
                                {{ __('No class sits an exam with a marks distribution yet.') }}
                            @endif
                        </p>
                    @elseif ($class && $examOptions === [])
                        <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-4 py-3 text-body text-ink-soft">
                            @if ($meta['classes'] === 'split')
                                {{ __(':class has no exam with a part besides the written paper, so there is no internal assessment to put beside it.', ['class' => $class->name]) }}
                            @elseif ($meta['classes'] === 'carried')
                                {{ __(':class has no exam with a part brought in from earlier tests (like PT from PT-1, PT-2, PT-3).', ['class' => $class->name]) }}
                            @else
                                {{ __(':class has no exam with a marks distribution yet.', ['class' => $class->name]) }}
                            @endif
                        </p>
                    @endif

                    {{-- ============================================== exams --}}
                    {{-- After the class: one exam is a dropdown in the row above;
                         several are ticked here, from the class's exams only. --}}
                    @if (! $class || $examOptions === [])
                        {{-- Nothing to pick until the class is chosen. --}}
                    @elseif ($meta['exams'] === 'slots')
                        {{-- Report cards: the order matters - the layout's "Exam 1"
                             values print the first exam picked, and so on. --}}
                        <fieldset class="flex flex-col gap-3">
                            <legend class="t-overline mb-1 text-ink-muted">{{ __('Exams, in the layout’s order') }}</legend>
                            <div class="grid grid-cols-1 gap-5 sm:grid-cols-3">
                                @foreach ([0, 1, 2] as $slot)
                                    @php
                                        $slotOpen = $slot <= count($examIds);
                                        $slotTaken = array_values(array_diff($examIds, [$examIds[$slot] ?? null]));
                                    @endphp
                                    <div wire:key="rep-slot-{{ $slot }}-{{ $classId }}-{{ $examKey }}">
                                        <x-form.select name="examSlot{{ $slot }}" :label="__('Exam :n', ['n' => $slot + 1])" keyed :required="$slot === 0"
                                            :selected="$examIds[$slot] ?? null" :disabled="! $slotOpen"
                                            :placeholder="$slotOpen ? ($slot === 0 ? __('Pick an exam') : __('None')) : __('Pick Exam :n first', ['n' => $slot])"
                                            x-on:change="$wire.setSlot({{ $slot }}, $event.target.value)"
                                            :options="array_diff_key($examOptions, array_flip($slotTaken))" />
                                    </div>
                                @endforeach
                            </div>
                            <p class="font-mono text-sm leading-4 tracking-[0.06em] text-ink-muted">
                                {{ __('The layout’s Exam 1 values print the first exam picked, its Exam 2 values the second, its Exam 3 values the third. Pick one for a term card, two or three for a year card.') }}
                            </p>
                        </fieldset>
                    @elseif ($meta['exams'] !== 'one')
                        <fieldset class="flex flex-col gap-3">
                            <legend class="t-overline mb-1 text-ink-muted">{{ $meta['exams'] === 'two' ? __('Exams — up to two') : __('Exams') }} <span class="text-error" aria-hidden="true">*</span></legend>
                            <div class="grid grid-cols-1 gap-2 sm:grid-cols-2 xl:grid-cols-3">
                                @foreach ($examOptions as $id => $label)
                                    @php
                                        $on = in_array($id, $examIds, true);
                                        $full = $meta['exams'] === 'two' && count($examIds) >= 2 && ! $on;
                                    @endphp
                                    <label wire:key="rep-x-{{ $id }}" @class([
                                        'flex items-center gap-3 border px-3 py-2.5',
                                        'border-copper bg-surface-tint' => $on,
                                        'border-line' => ! $on,
                                        'cursor-not-allowed opacity-50' => $full,
                                        'cursor-pointer' => ! $full,
                                    ])>
                                        <input type="checkbox" class="h-4 w-4 shrink-0 accent-copper" @checked($on) @disabled($full)
                                            wire:click="toggleExam({{ $id }})" wire:loading.attr="disabled" wire:target="toggleExam" />
                                        <span class="text-body text-ink">{{ $label }}</span>
                                        @if ($on && count($examIds) > 1)
                                            <span class="t-num ml-auto text-sm text-ink-muted" title="{{ __('Prints in this place') }}">{{ array_search($id, $examIds, true) + 1 }}</span>
                                        @endif
                                    </label>
                                @endforeach
                            </div>
                            <p class="font-mono text-sm leading-4 tracking-[0.06em] text-ink-muted">
                                {{ $meta['exams'] === 'two' ? __('The terms, in the order the session holds them.') : __('They print in the order the session holds them.') }}
                            </p>
                        </fieldset>
                    @endif

                    {{-- ============================================= options --}}
                    @php
                        $hasOptions = array_intersect($options, ['per_page', 'part', 'blank', 'background', 'dates', 'subject', 'subjects', 'kind', 'filled']) !== [];
                    @endphp
                    {{-- Who is on the report, then what else it asks for - a
                         wrapping line, each field at its own width. --}}
                    {{-- On the 12-column grid: a choice a third of the row, a list of ticks the whole row. --}}
                    <div class="grid grid-cols-1 gap-5 border-t border-line-soft pt-5 sm:grid-cols-12 sm:items-start sm:gap-x-10">
                            <div class="sm:col-span-6 lg:col-span-4">
                                <x-form.radio-group name="students" :label="__('Students')" wire:model.live="students" :options="$studentOptions" />
                            </div>

                            @if (in_array('per_page', $options, true))
                                <div class="sm:col-span-6 lg:col-span-4">
                                    <x-form.field name="perPage" wire:model.live.debounce.400ms="perPage" inputmode="numeric" maxlength="2" :label="__('Students a page')"
                                        :helper="__('1 to 10 (old sheet: 2)')" />
                                </div>
                            @endif

                            @if (in_array('part', $options, true))
                                <div class="sm:col-span-6 lg:col-span-4" wire:key="rep-part-{{ $examKey }}-{{ $classId }}-{{ $partId }}">
                                    <x-form.select name="partId" :label="__('Marks of')" keyed required wire:model.live="partId"
                                        :placeholder="$class ? __('Pick which marks') : __('Pick a class first')" :disabled="$partOptions === []"
                                        :options="$partOptions" />
                                </div>
                            @endif

                            @if (in_array('blank', $options, true))
                                <div class="sm:col-span-6 lg:col-span-4 sm:pt-6">
                                    <x-form.checkbox name="blank" wire:model.live="blank" :label="__('Blank — for writing marks by hand')" :helper="__('The names and columns, no marks.')" />
                                </div>
                            @endif

                            @if (in_array('subject', $options, true))
                                <div class="sm:col-span-6 lg:col-span-4" wire:key="rep-subject-{{ $examKey }}-{{ $classId }}-{{ $subjectId }}">
                                    <x-form.select name="subjectId" :label="__('Subject')" keyed wire:model.live="subjectId"
                                        :placeholder="__('Every subject — a sheet each')" :disabled="$subjectOptions === []"
                                        :options="$subjectOptions" />
                                </div>
                            @endif

                            @if (in_array('subjects', $options, true))
                                {{-- Toolsheet — theory and practical: the subjects to print, none ticked is all. --}}
                                <fieldset class="flex flex-col gap-2 sm:col-span-12" wire:key="rep-subjects-{{ $examKey }}-{{ $classId }}">
                                    <legend class="t-overline mb-1 text-ink-muted">{{ __('Subjects') }}</legend>
                                    @if ($subjectOptions === [])
                                        <p class="text-sm text-ink-muted">{{ $class ? __('The class has no marked subject in the first exam ticked.') : __('Pick a class first') }}</p>
                                    @else
                                        <div class="grid grid-cols-1 gap-2 sm:grid-cols-2 xl:grid-cols-4">
                                            @foreach ($subjectOptions as $id => $label)
                                                @php $on = in_array($id, $subjectIds, true); @endphp
                                                <label wire:key="rep-subj-{{ $id }}" @class(['flex cursor-pointer items-center gap-3 border px-3 py-2', 'border-copper bg-surface-tint' => $on, 'border-line' => ! $on])>
                                                    <input type="checkbox" class="h-4 w-4 shrink-0 accent-copper" @checked($on) wire:click="toggleSubject({{ $id }})" />
                                                    <span class="text-body text-ink">{{ $label }}</span>
                                                </label>
                                            @endforeach
                                        </div>
                                        <p class="font-mono text-sm leading-4 tracking-[0.06em] text-ink-muted">{{ __('None ticked: every subject, a page each.') }}</p>
                                    @endif
                                </fieldset>
                            @endif

                            @if (in_array('kind', $options, true))
                                <div class="sm:col-span-6 lg:col-span-4" wire:key="rep-kind-{{ $examKey }}-{{ $classId }}-{{ $kindId }}">
                                    <x-form.select name="kindId" :label="__('Category')" keyed required wire:model.live="kindId"
                                        :placeholder="$class ? ($kindOptions === [] ? __('No graded subjects') : __('Pick a category')) : __('Pick a class first')" :disabled="$kindOptions === []"
                                        :options="$kindOptions" />
                                </div>
                            @endif

                            @if (in_array('filled', $options, true))
                                <div class="sm:col-span-6 lg:col-span-4 sm:pt-6">
                                    <x-form.checkbox name="filled" wire:model.live="filled" :label="__('With the marks already in')" :helper="__('Unticked: blank, for teachers to fill.')" />
                                </div>
                            @endif

                            @if (in_array('background', $options, true))
                                <div class="sm:col-span-6 lg:col-span-4 sm:pt-6">
                                    <x-form.checkbox name="background" wire:model.live="background" :label="__('Print on plain paper (with the layout picture)')"
                                        :helper="__('Unticked: only the values, onto the school’s printed cards.')" />
                                </div>
                            @endif

                            {{-- Only for a layout that keeps a space at the top for the letterhead. --}}
                            @if (in_array('background', $options, true) && $cardLayout && $cardLayout->letterheadRoomMm() > 0)
                                <div class="sm:col-span-6 lg:col-span-4 sm:pt-6" data-letterhead-option>
                                    @if ($hasLetterhead)
                                        <x-form.checkbox name="letterhead" wire:model.live="letterhead" :label="__('Print the school letterhead at the top')"
                                            :helper="__('Untick if your paper already has the letterhead printed on it.')" />
                                    @else
                                        <p class="text-sm text-ink-muted">{{ __('The card has space for the school letterhead, but none is uploaded yet. Upload it on Settings → School details (Print header).') }}</p>
                                    @endif
                                </div>
                            @endif

                            @if (in_array('dates', $options, true))
                                {{-- The two dates travel together when the line wraps. --}}
                                <div class="grid grid-cols-1 gap-5 sm:col-span-12 sm:grid-cols-12 sm:gap-x-10">
                                    <div class="sm:col-span-6 lg:col-span-4">
                                        <x-form.date name="resultDate" :value="$resultDate" :label="__('Result date')" range="session" wire:model.live="resultDate" />
                                    </div>
                                    <div class="sm:col-span-6 lg:col-span-4">
                                        <x-form.date name="reopenDate" :value="$reopenDate" :label="__('School reopens')" range="session" wire:model.live="reopenDate" :helper="__('Optional')" />
                                    </div>
                                </div>
                            @endif

                    </div>

                    {{-- ============================================ notices --}}
                    @if ($report === 'cards' && $class)
                        @if ($tooMany)
                            <p class="border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 text-body text-ink" data-too-many-note>
                                {{ __('That is :count cards — more than :max print at once. Pick a section (or a stream) and print section by section; each student’s own Print still works.', ['count' => count($cardList['students']), 'max' => $maxCards]) }}
                            </p>
                        @endif
                        @if ($cardLayout && (array) $cardLayout->pages === [])
                            <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-warning bg-warning-fill px-4 py-4" data-no-pages>
                                <p class="text-body text-ink">{{ __('The layout “:layout” has no pages yet, so the cards print on the standard card. Upload the card on Report layouts to print on it.', ['layout' => $cardLayout->name]) }}</p>
                                @can('exams.reports:edit')
                                    <x-button size="sm" variant="ghost" :href="route('exams.report.layouts', ['layout' => $cardLayout->id])" wire:navigate>{{ __('Open the layout') }}</x-button>
                                @endcan
                            </div>
                        @elseif ($cardLayout)
                            <p class="border-l-[3px] border-l-copper bg-surface-sunk px-4 py-3 text-body text-ink-soft" data-card-layout>
                                {{ __(':class prints from the layout “:layout”.', ['class' => $class->name, 'layout' => $cardLayout->name]) }}
                                @can('exams.reports:edit')
                                    <a href="{{ route('exams.report.layouts', ['layout' => $cardLayout->id]) }}" wire:navigate class="t-label ml-1 text-sm text-copper-text hover:text-copper">{{ __('Open the layout') }} ›</a>
                                @endcan
                            </p>
                        @else
                            <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-warning bg-warning-fill px-4 py-4" data-no-layout>
                                <p class="text-body text-ink">{{ __(':class has no report layout of its own, so its cards print on the standard card. To print on the school’s own card, upload it and give it this class on Report layouts.', ['class' => $class->name]) }}</p>
                                @can('exams.reports:edit')
                                    <x-button size="sm" variant="ghost" :href="route('exams.report.layouts')" wire:navigate>{{ __('Report layouts') }}</x-button>
                                @else
                                    <p class="text-sm text-ink-muted">{{ __('Somebody with Edit on Exam reports sets it on Exam reports → Report layouts.') }}</p>
                                @endcan
                            </div>
                        @endif
                    @endif

                    @if ($class && $undistributed !== [])
                        <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-warning bg-warning-fill px-4 py-4">
                            <p class="text-body text-ink">{{ __(':class has no marks distribution in :exams, so there are no parts to report.', ['class' => $class->name, 'exams' => implode(', ', $undistributed)]) }}</p>
                            @can('exams.marks')
                                <x-button size="sm" variant="ghost" :href="route('exams.marks', ['exam' => $examIds[0] ?? null])" wire:navigate>{{ __('Set the marks distribution') }}</x-button>
                            @else
                                <p class="text-sm text-ink-muted">{{ __('The office sets it on Examination → Marks distribution.') }}</p>
                            @endcan
                        </div>
                    @elseif ($class && $unmarked !== [])
                        <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-4 py-3 text-body text-ink-soft">
                            {{ __('No marks are entered for :class in :exams yet — the report will show empty boxes there.', ['class' => $class->name, 'exams' => implode(', ', $unmarked)]) }}
                            @can('exam.marks.register')
                                <a href="{{ route('exams.register', ['exam' => $examIds[0] ?? null]) }}" wire:navigate class="t-label ml-1 text-sm text-copper-text hover:text-copper">{{ __('Marks register') }} ›</a>
                            @endcan
                        </p>
                    @endif

                    {{-- =============================================== open --}}
                    <div class="flex flex-col gap-3 border-t border-line-soft pt-5 sm:flex-row sm:items-center sm:justify-between">
                        @if ($missing !== [])
                            <p class="text-body text-ink-soft" role="status">{{ __('Still to pick: :what.', ['what' => implode(', ', $missing)]) }}</p>
                            <x-button disabled>{{ $isCard ? __('Print all cards') : __('Open') }}</x-button>
                        @else
                            {{-- Every report opens as a printable view first; Print, PDF and Excel are on its bar. --}}
                            <p class="text-sm text-ink-muted">
                                {{ __('Opens in a new tab to look over: pick the paper, then Print, Download PDF or Download Excel.') }}
                                {{ __('Figures are worked out as it opens; nothing is stored.') }}
                            </p>
                            @if ($isCard && $tooMany)
                                {{-- One PDF of more cards than this is past what a page request can build. --}}
                                <x-button disabled data-too-many>{{ __('Print all cards') }}</x-button>
                            @else
                                <x-button :href="$open" target="_blank" rel="noopener" data-open-report>{{ $isCard ? __('Print all cards') : __('Open print view') }} ↗</x-button>
                            @endif
                        @endif
                    </div>
                </div>
            </x-card>

            {{-- ===================================== the card's student list --}}
            @if ($isCard && $refusal)
                <p class="border-l-[3px] border-l-warning bg-warning-fill px-5 py-4 text-body text-ink">{{ $refusal }}</p>
            @elseif ($isCard && $cardList)
                @php
                    $pct = fn ($v) => $v === null ? null : number_format((float) $v, 1);
                    $rows = $cardList['students'];
                @endphp
                <x-card :title="__('Students')" tone="raised" :lift="false" wire:key="card-list-{{ $report }}-{{ $examKey }}-{{ $classId }}-{{ $sectionId }}-{{ $streamId }}-{{ $students }}">
                    <x-slot:action>
                        <span class="t-num text-sm text-ink-muted">{{ trans_choice('{0}nobody|{1}1 student|[2,*]:count students', count($rows), ['count' => count($rows)]) }}</span>
                    </x-slot:action>

                    @if ($rows === [])
                        <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-4 text-body text-ink-soft">
                            {{ $students === 'left' ? __('Nobody in this section has left with a TC this session.') : __('Nobody is on this list. Check the section and the Students choice.') }}
                        </p>
                    @else
                        <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                            <table class="w-full border-collapse text-body md:min-w-[52rem]" data-stack data-pin="1">
                                <thead>
                                    <tr class="bg-surface-sunk text-left">
                                        <th class="t-overline px-4 py-3 font-medium text-ink-muted md:pl-6">{{ __('Roll · Name') }}</th>
                                        <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Adm no') }}</th>
                                        <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Attendance') }}</th>
                                        <th class="t-overline px-3 py-3 text-right font-medium text-ink-muted">{{ __('Total') }}</th>
                                        <th class="t-overline px-3 py-3 text-right font-medium text-ink-muted">%</th>
                                        <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Division') }}</th>
                                        <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Rank') }}</th>
                                        <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Promoted to') }}</th>
                                        <th class="px-4 py-3 md:pr-6"><span class="sr-only">{{ __('Print') }}</span></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($rows as $s)
                                        @php
                                            // Why there is no percentage - said, never only a dash.
                                            $why = $s['percent'] !== null ? null : ($s['absent'] ? __('Absent') : ($s['failed'] ? __('Below pass mark') : ($s['incomplete'] ? __('Marks missing') : null)));
                                        @endphp
                                        <tr wire:key="cl-{{ $s['student']->id }}" class="u-row border-b border-line-soft align-top">
                                            <td class="px-4 py-3 md:pl-6" data-cell="identity">
                                                <span class="flex items-baseline gap-3">
                                                    <span class="t-num w-6 shrink-0 text-sm text-ink-muted">{{ $s['roll'] ?? '·' }}</span>
                                                    <span class="min-w-0">
                                                        <span class="block font-medium text-ink">{{ $s['name'] }} <x-rte-badge :student="$s['student']" class="ml-1" /></span>
                                                        <span class="block text-sm text-ink-muted">
                                                            {{ collect([$sectionId ? null : ($s['section']?->name ? __('Section :s', ['s' => $s['section']->name]) : null), $s['stream'], $s['left'] ? __('Left, TC') : null])->filter()->join(' · ') }}
                                                        </span>
                                                    </span>
                                                </span>
                                            </td>
                                            <td class="t-num px-3 py-3 text-ink-soft" data-label="{{ __('Adm no') }}">{{ $s['admission_no'] ?: '—' }}</td>
                                            <td class="t-num px-3 py-3 text-ink-soft" data-label="{{ __('Attendance') }}">{{ $s['attendance']['text'] ?? '—' }}</td>
                                            <td class="t-num px-3 py-3 text-right" data-label="{{ __('Total') }}">
                                                <span>{{ \App\Services\ExamSheetService::number((float) $s['grand']) }}<span class="text-ink-muted">/{{ $s['max'] }}</span></span>
                                            </td>
                                            <td class="t-num px-3 py-3 text-right font-medium" data-label="%">
                                                @if ($s['percent'] !== null)
                                                    {{ $pct($s['percent']) }}
                                                @else
                                                    <span class="t-label whitespace-nowrap px-2 py-0.5 {{ $s['failed'] || $s['absent'] ? 'bg-error-fill text-error' : 'bg-warning-fill text-warning' }}">{{ $why ?? '—' }}</span>
                                                @endif
                                            </td>
                                            <td class="px-3 py-3" data-label="{{ __('Division') }}">{{ $s['division'] ?? '—' }}</td>
                                            <td class="t-num px-3 py-3" data-label="{{ __('Rank') }}">{{ $s['rank_label'] ?? '—' }}</td>
                                            <td class="px-3 py-3 text-ink-soft" data-label="{{ __('Promoted to') }}">{{ $s['note']['promoted_to'] ?? '—' }}</td>
                                            <td class="px-4 py-3 text-right md:pr-6" data-cell="actions">
                                                <x-button variant="ghost" size="sm" :href="$linkFor(['student' => $s['student']->id])" target="_blank" rel="noopener">{{ __('Print') }} ↗</x-button>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif

                    @if ($rows !== [])
                        <p class="mt-8 text-sm text-ink-muted md:mt-10">
                            {{ __('Promoted to and the remark come from Report notes.') }}
                            <a href="{{ route('exams.report.notes') }}" wire:navigate class="t-label text-copper-text hover:text-copper">{{ __('Report notes') }} ›</a>
                        </p>
                    @endif
                </x-card>
            @endif
        @endif
    </div>
</div>

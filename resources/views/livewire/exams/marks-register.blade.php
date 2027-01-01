{{-- A criteria change reaches the server only after the grid has stored
     what was typed (register-grid.js flush): a select here never binds with
     wire:model, it asks pick(). --}}
<div class="flex flex-col gap-5 sm:gap-8"
    x-data="{
        async pick(prop, value, el) {
            const node = document.querySelector('[data-register-grid]');
            const grid = node ? Alpine.$data(node) : null;

            if (grid && ! (await grid.flush())) {
                // Stayed: put the dropdown back to what is open.
                const was = this.$wire[prop];
                el.value = was === null || was === undefined ? '' : String(was);
                Alpine.$data(el).value = el.value;
                return;
            }

            this.$wire.set(prop, value === '' ? null : value);
        },
    }">
    <x-page-header
        :title="__('Marks register')"
        :subtitle="__('A whole section’s marks in every subject, one part of the exam at a time. Type across or down; every change saves by itself.')"
    />

    <x-exams.register-tabs tab="register" :query="['exam' => $examId]" />

    @if ($exams->isEmpty())
        <div class="flex flex-col items-start gap-3 border border-dashed border-line bg-surface-raised px-5 py-10">
            <p class="text-body text-ink-muted">{{ __('Marks are entered once an exam’s date sheet is out, and no exam this session has one yet.') }}</p>
            @can('exams.setup')
                <x-button size="sm" :href="route('exams.index')" wire:navigate>{{ __('Go to Exams') }}</x-button>
            @endcan
        </div>
    @else
        {{-- ======================================================== criteria --}}
        {{-- Each dropdown is keyed on what it shows, so one the server resets
             is drawn afresh rather than keeping the browser's old choice. --}}
        {{-- Class first (owner, 2026-12-09): Class → Section → Stream → Exam →
             Marks of. Five in a row on a wide screen; Stream only for a
             class that has streams. --}}
        @php
            $hasStreams = $streamOptions !== [];
            $examLabel = collect([$class?->name, $sectionId ? ($sectionOptions[$sectionId] ?? null) : null, $streamId ? ($streamOptions[$streamId] ?? null) : null])->filter()->join(' · ');
        @endphp
        <x-card :title="__('Select criteria')" tone="raised" :lift="false" aria-label="{{ __('Select criteria') }}">
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 sm:gap-5 lg:grid-cols-12">
                <div class="lg:col-span-2" wire:key="pick-class-{{ $classId }}">
                    <x-form.select name="registerClass" :label="__('Class')" keyed :selected="$classId" :placeholder="__('Select class')"
                        :disabled="$classes->isEmpty()"
                        x-on:change="pick('classId', $event.target.value, $event.target)"
                        :options="$classes->mapWithKeys(fn ($row) => [$row['class']->id => $row['class']->name])->all()" />
                </div>

                <div class="lg:col-span-2" wire:key="pick-section-{{ $classId }}-{{ $sectionId }}">
                    <x-form.select name="registerSection" :label="__('Section')" keyed :selected="$sectionId"
                        :placeholder="$class ? __('Select section') : __('Select section')" :disabled="! $class"
                        x-on:change="pick('sectionId', $event.target.value, $event.target)"
                        :options="$sectionOptions" />
                </div>

                @if ($hasStreams)
                    <div class="lg:col-span-2" wire:key="pick-stream-{{ $classId }}-{{ $sectionId }}-{{ $streamId }}">
                        <x-form.select name="registerStream" :label="__('Stream')" keyed :selected="$streamId" :placeholder="__('All streams')"
                            x-on:change="pick('streamId', $event.target.value, $event.target)"
                            :options="$streamOptions" />
                    </div>
                @endif

                <div class="{{ $hasStreams ? 'lg:col-span-3' : 'lg:col-span-4' }}" wire:key="pick-exam-{{ $classId }}-{{ $sectionId }}-{{ $streamId }}-{{ $examId }}">
                    <x-form.select name="registerExam" :label="__('Exam')" keyed :selected="$exam?->id"
                        :placeholder="$class ? __('Select exam') : __('Select exam')" :disabled="! $class || $examOptions === []"
                        x-on:change="pick('examId', $event.target.value, $event.target)"
                        :options="$examOptions" />
                </div>

                <div class="{{ $hasStreams ? 'lg:col-span-3' : 'lg:col-span-4' }}" wire:key="pick-part-{{ $classId }}-{{ $examId }}-{{ $partId }}">
                    <x-form.select name="registerPart" :label="__('Marks of')" keyed :selected="$partId"
                        :placeholder="$exam ? __('Select marks') : ($class ? __('Select marks') : __('Select marks'))" :disabled="! $exam || $partOptions === []"
                        x-on:change="pick('partId', $event.target.value, $event.target)"
                        :options="$partOptions" />
                </div>

                @if ($grid && $grid['statuses'] !== [])
                    <div class="lg:col-span-3" wire:key="pick-status-{{ $classId }}-{{ $sectionId }}-{{ $statusId }}">
                        <x-form.select name="registerStatus" :label="__('Students')" keyed :selected="$statusId" :placeholder="__('Active students')"
                            x-on:change="pick('statusId', $event.target.value, $event.target)"
                            :options="$grid['statuses']" />
                    </div>
                @endif
            </div>
        </x-card>

        {{-- A new choice takes a moment: say so over what is open, and let
             nobody type in a list that is about to be replaced. --}}
        @php $picks = 'classId,sectionId,streamId,examId,partId,statusId'; @endphp
        <div class="relative">
            <div wire:loading.flex wire:target="{{ $picks }}" class="absolute inset-x-0 top-4 z-30 justify-center px-4" data-register-loading>
                <p role="status" class="flex items-center gap-3 border border-line-strong border-t-[3px] border-t-copper bg-surface-raised px-5 py-3 text-body text-ink">
                    <svg viewBox="0 0 24 24" class="h-5 w-5 shrink-0 animate-spin text-copper motion-reduce:animate-none" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path d="M12 3a9 9 0 1 0 9 9" /></svg>
                    {{ __('Loading the marks…') }}
                </p>
            </div>
            <div wire:loading.attr="inert" wire:loading.class="opacity-40" wire:target="{{ $picks }}">
        {{-- ==================================================== empty states --}}
        @if ($classes->isEmpty())
            <div class="flex flex-col items-start gap-2 border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-5">
                <p class="text-body text-ink-soft">{{ __('No class of yours has marks to enter yet.') }}</p>
                <p class="text-sm text-ink-muted">{{ __('Marks are entered by the teacher who takes the subject — the office names them on Timetable setup → Subject teachers.') }}</p>
            </div>
        @elseif ($class && $examOptions === [])
            <div class="flex flex-col items-start gap-2 border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-5">
                <p class="text-body text-ink-soft">{{ __('No exam has marks for :class yet.', ['class' => $examLabel]) }}</p>
                <p class="text-sm text-ink-muted">{{ match (true) {
                    $streamId !== null => __('Try another section or stream.'),
                    $sectionId !== null => __('Try another section.'),
                    default => __('An exam shows here once its date sheet has a paper for this class.'),
                } }}</p>
            </div>
        @elseif ($class && $exam && $partOptions === [])
            <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-warning bg-warning-fill px-5 py-5">
                <p class="text-body text-ink">{{ __(':class has no marks to enter in :exam yet — its marks distribution is not set.', ['class' => $class->name, 'exam' => $exam->name]) }}</p>
                @can('exams.marks')
                    <x-button size="sm" variant="ghost" :href="route('exams.marks', ['exam' => $exam->id])" wire:navigate>{{ __('Set the marks distribution') }}</x-button>
                @else
                    <p class="text-sm text-ink-muted">{{ __('The office sets it on Exams → Marks distribution.') }}</p>
                @endcan
            </div>
        @elseif ($refusal)
            <div class="border-l-[3px] border-l-warning bg-warning-fill px-5 py-5">
                <p class="text-body text-ink">{{ $refusal }}</p>
            </div>
        @elseif (! $grid)
            <div class="border border-dashed border-line bg-surface-raised px-5 py-8">
                <p class="text-body text-ink-muted">{{ __('Pick a class, its section, the exam and which marks to open. The register shows as soon as all are chosen.') }}</p>
            </div>

        {{-- ========================================================= the grid --}}
        @else
            @php
                $columns = $sheet['columns'];
                $kinds = $grid['kinds'];
                $locked = collect($columns)->filter(fn ($c) => $c['locked'] !== null);
                $typable = ! $readOnly;
                // A part brought in from earlier tests: each subject heads its own columns.
                $grouped = collect($columns)->contains(fn ($c) => $c['group'] !== null);
                // A subject column's least width; the grid's (gridMin) counts only the columns shown.
                $columnWidth = $grouped ? 5.5 : 7.5;
            @endphp

            <section
                wire:key="register-{{ $examId }}-{{ $classId }}-{{ $sectionId }}-{{ $partId }}-{{ $streamId }}-{{ $statusId }}-{{ $readOnly ? 'shut' : 'open' }}"
                data-register-grid
                x-data="registerGrid({
                    students: @js($sheet['students']),
                    values: @js($sheet['values']),
                    columns: @js($columns),
                    readOnly: @js((bool) $readOnly),
                    messages: @js([
                        'format' => __('Type marks like 32 or 32.5, or A for absent.'),
                        'tooMany' => __('This box is out of :max.'),
                        'grade' => __('Type one of :grades, or AB for absent.'),
                        'either' => __('Type marks, a grade (:grades) or a percentage (62%). AB for absent.'),
                        'eitherNoPercent' => __('Type marks or a grade (:grades). AB for absent.'),
                        // A Grade subject's box (typed-box.js), worded as MarkEntryService::readTyped().
                        'typed' => [
                            'noPercent' => __('This scale has no percentages. Type marks or a grade.'),
                            'overHundred' => __('A percentage is at most 100%.'),
                            'noGrade' => __('This percentage reaches no grade on this scale.'),
                        ],
                    ]),
                    labels: @js([
                        'roll' => __('Roll no'), 'adm' => __('Adm no'), 'cls' => __('Class / Section'), 'name' => __('Name'),
                        'attendance' => __('Attendance'), 'grade' => __('Grade'),
                        'title' => $exam->name.' - '.$grid['part']['title'].' - '.$grid['label'],
                        'school' => (string) ($schoolName ?? ''),
                    ]),
                })"
                data-leave-warning="{{ __('Some marks are not saved yet. Leave anyway?') }}"
                class="flex flex-col gap-5"
                aria-label="{{ __('Marks register for :class', ['class' => $grid['label']]) }}"
            >
                <x-card :lift="false" tone="raised" accent="copper">
                <div class="flex flex-col gap-5">
                    <div class="flex flex-wrap items-start justify-between gap-4">
                        <div class="min-w-0">
                            <h2 class="text-heading-lg leading-7 font-medium text-ink">{{ $grid['label'] }}</h2>
                            <p class="text-body text-ink-soft">{{ $exam->name }} · {{ $grid['part']['title'] }}</p>
                        </div>
                        @if ($grid['part']['id'] !== \App\Services\MarkRegisterService::GRADES)
                            <p class="text-right text-body text-ink-soft">
                                {{ __('Out of') }} <span class="t-num text-figure-sm leading-8 text-ink">{{ $grid['part']['marks'] }}</span>
                                @if ($grid['part']['grades'])
                                    <span class="block text-sm text-ink-muted">{{ __('graded subjects too') }}</span>
                                @endif
                            </p>
                        @endif
                    </div>

                    {{-- What stops typing, and what is missing - each with where to go. --}}
                    @if ($readOnly)
                        <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-4 py-3 text-body text-ink-soft">{{ $readOnly }}</p>
                    @endif

                    @if ($grid['skipped'] !== [])
                        <div class="flex flex-col items-start gap-1 border-l-[3px] border-l-warning bg-warning-fill px-4 py-3">
                            <p class="text-body text-ink">
                                {{ trans_choice('{1}:subjects is not shown: it is graded and no grade scale covers it in this class.|[2,*]:subjects are not shown: they are graded and no grade scale covers them in this class.', count($grid['skipped']), ['subjects' => implode(', ', $grid['skipped'])]) }}
                            </p>
                            @can('exams.grades')
                                <a href="{{ route('exams.grades') }}" wire:navigate class="t-label text-sm text-copper-text hover:text-copper">{{ __('Set one up on Examination → Grade scales') }} ›</a>
                            @else
                                <p class="text-sm text-ink-muted">{{ __('The admin sets one up on Examination → Grade scales.') }}</p>
                            @endcan
                        </div>
                    @endif

                    @if ($locked->isNotEmpty())
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1 border-l-[3px] border-l-success bg-success-fill px-4 py-3">
                            <p class="text-body text-ink">
                                <svg viewBox="0 0 12 14" fill="none" stroke="currentColor" stroke-width="1.5" class="mr-1 inline-block h-3.5 w-3.5 align-[-2px]" aria-hidden="true"><rect x="1" y="6" width="10" height="7" /><path d="M3.5 6V4a2.5 2.5 0 0 1 5 0v2" /></svg>
                                {{ __('Locked subjects were submitted on Marks entry; reopen them there.') }}
                                <span class="text-ink-soft">({{ $locked->pluck('name')->join(', ') }})</span>
                            </p>
                            @can('exam.marks.enter')
                                <a href="{{ route('exams.entry', ['exam' => $examId]) }}" wire:navigate class="t-label text-sm text-copper-text hover:text-copper">{{ __('Marks entry') }} ›</a>
                            @endcan
                        </div>
                    @endif

                    @if ($columns === [])
                        <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-4 text-body text-ink-soft">
                            {{ __('No subject of yours is marked in :part for this class.', ['part' => $grid['part']['title']]) }}
                        </p>
                    @elseif ($grid['rows']->isEmpty())
                        <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-4 text-body text-ink-soft">
                            {{ $streamId ? __('Nobody in this stream is on the list.') : __('Nobody is on this list.') }}
                        </p>
                    @else
                        @if ($typable)
                            <p class="text-sm text-ink-muted">
                                <span class="hidden sm:inline">{{ __('Enter goes down the subject; Tab goes across. Type A for absent. Paste a block from Excel into the first box.') }}</span>
                                <span class="sm:hidden">{{ __('Type each mark, A for absent. Every change saves by itself.') }}</span>
                            </p>
                            @if (collect($columns)->contains(fn ($c) => $c['either'] ?? false))
                                <p class="text-sm text-ink-muted">{{ __('Grade subjects take marks, a grade (A), or a percentage (62%) for each student — whichever is typed replaces the other. AB is absent there.') }}</p>
                            @endif
                        @endif

                        {{-- Views: which columns show. The browser's alone - no round
                             trip, and a hidden column keeps what was typed in it. --}}
                        @php
                            $views = ['all' => __('All'), 'attendance' => __('Attendance')]
                                + (collect($columns)->contains(fn ($c) => ! $c['graded']) ? ['number' => __('Number marks')] : [])
                                + (collect($columns)->contains(fn ($c) => $c['graded']) ? ['grade' => __('Grade marks')] : [])
                                + (count($kinds) > 1 ? $kinds : []);
                        @endphp
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-12 lg:items-end">
                            <div class="min-w-0 sm:col-span-2 lg:col-span-8">
                                <div class="flex max-w-full overflow-x-auto border border-line lg:w-fit" role="group" aria-label="{{ __('Which columns') }}">
                                    @foreach ($views as $kind => $text)
                                        <button type="button" x-on:click="setTab(@js((string) $kind))"
                                            :aria-pressed="tab === @js((string) $kind) && subject === '' ? 'true' : 'false'"
                                            class="t-label shrink-0 px-4 py-2 whitespace-nowrap transition-colors"
                                            :class="tab === @js((string) $kind) && subject === '' ? 'bg-copper text-ink-invert' : 'bg-surface-raised text-ink-soft hover:text-ink'">{{ $text }}</button>
                                    @endforeach
                                </div>
                            </div>

                            {{-- What is on the screen, taken away. A PDF is Print's own "Save as PDF". --}}
                            <div class="flex flex-wrap gap-2 sm:col-span-2 lg:col-span-4 lg:justify-end">
                                <x-button type="button" variant="ghost" size="sm" x-on:click="copyTable()"><span x-text="copied ? @js(__('Copied')) : @js(__('Copy'))">{{ __('Copy') }}</span></x-button>
                                <x-button type="button" variant="ghost" size="sm" x-on:click="downloadExcel()">{{ __('Excel') }}</x-button>
                                <x-button type="button" variant="ghost" size="sm" x-on:click="downloadCsv()">{{ __('CSV') }}</x-button>
                                <x-button type="button" variant="ghost" size="sm" x-on:click="printTable()">{{ __('Print / PDF') }}</x-button>
                            </div>

                            @if (collect($columns)->pluck('subject')->unique()->count() > 1)
                                <div class="lg:col-span-4">
                                    <x-form.select name="registerSubject" :label="__('Subject')" keyed :placeholder="__('All subjects')"
                                        x-model="subject" x-on:change="subjectPicked()"
                                        :options="collect($columns)->mapWithKeys(fn ($c) => [$c['subject'] => $c['group'] ?? $c['name']])->all()" />
                                </div>
                            @endif
                            <div class="lg:col-span-4">
                                <input type="search" x-model="find" placeholder="{{ __('Find a student — name, roll or adm no') }}"
                                    aria-label="{{ __('Find a student') }}" class="u-input w-full" />
                            </div>
                            <label class="flex cursor-pointer items-center gap-2 text-body text-ink-soft lg:col-span-4 lg:self-center">
                                <input type="checkbox" x-model="onlyEmpty" class="h-4 w-4 accent-copper" />
                                {{ __('Only students with a box empty') }}
                            </label>
                        </div>

                        {{-- Below 768 each student is a card (data-stack); above, the
                             table scrolls inside its own box with the student pinned. --}}
                        <div class="u-sheet-wrap overflow-x-auto md:-mx-6">
                            <table class="u-marks u-sheet u-register w-full border-collapse text-body md:min-w-[var(--grid-min)]" :class="narrowed && 'md:w-auto'" :style="'--grid-min: ' + gridMin(@js($columnWidth)) + 'rem'" data-stack data-pin="1">
                                <thead>
                                    <tr class="bg-surface-sunk text-left">
                                        <th @if ($grouped) rowspan="2" @endif class="t-overline min-w-[14rem] px-4 py-3 align-bottom font-medium text-ink-muted md:pl-6">{{ __('Roll · Name') }}</th>
                                        <th @if ($grouped) rowspan="2" @endif class="t-overline px-3 py-3 align-bottom font-medium text-ink-muted">{{ __('Adm no') }}</th>
                                        <th @if ($grouped) rowspan="2" @endif class="t-overline px-3 py-3 align-bottom font-medium text-ink-muted">{{ __('Class / Section') }}</th>
                                        <th id="rg-hatt" @if ($grouped) rowspan="2" @endif x-show="showsAttendance" class="px-3 py-3 align-bottom font-medium text-ink-muted">
                                            <span class="t-overline block">{{ __('Attendance') }}</span>
                                            <span class="block text-sm">{{ __('from the daily register') }}</span>
                                        </th>
                                        @if ($grouped)
                                            {{-- The subject over its tests, their scaled marks, the best N and the part. --}}
                                            @foreach (collect($columns)->groupBy('subject', true) as $set)
                                                <th colspan="{{ $set->count() }}" x-show="shows({{ $set->keys()->first() }})" class="t-overline border-b border-line px-3 pt-3 pb-1 text-center font-medium text-ink-muted">{{ $set->first()['group'] }} ({{ $set->last()['max'] }})</th>
                                            @endforeach
                                        @else
                                        @foreach ($columns as $c => $col)
                                            <th id="rg-h{{ $col['id'] }}" x-show="shows({{ $c }})" class="px-3 py-3 text-center align-bottom font-medium text-ink-muted"
                                                @if ($col['locked']) title="{{ $col['locked'] }}" @endif>
                                                <span class="t-overline flex items-center justify-center gap-1.5">
                                                    {{ $col['name'] }}
                                                    @if ($col['locked'])
                                                        <svg viewBox="0 0 12 14" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3 w-3 shrink-0" aria-hidden="true" data-lock><rect x="1" y="6" width="10" height="7" /><path d="M3.5 6V4a2.5 2.5 0 0 1 5 0v2" /></svg>
                                                        <span class="sr-only">{{ __('Locked') }}: {{ $col['locked'] }}</span>
                                                    @endif
                                                </span>
                                                <span class="t-num block text-sm">
                                                    @if ($col['graded'])
                                                        {{ __('Grade') }}
                                                    @elseif ($col['either'] ?? false)
                                                        {{ __('out of :n · or a grade', ['n' => $col['max']]) }}
                                                    @elseif ($col['carried'])
                                                        {{ __('out of :n · worked out', ['n' => $col['max']]) }}
                                                    @else
                                                        {{ __('out of :n', ['n' => $col['max']]) }}
                                                    @endif
                                                </span>
                                            </th>
                                        @endforeach
                                        @endif
                                    </tr>
                                    @if ($grouped)
                                        <tr class="bg-surface-sunk text-left">
                                            @foreach ($columns as $c => $col)
                                                <th id="rg-h{{ $col['id'] }}" x-show="shows({{ $c }})" class="px-2 pt-1 pb-3 text-center align-bottom font-medium text-ink-muted"
                                                    @if ($col['locked']) title="{{ $col['locked'] }}" @endif>
                                                    <span @class(['flex items-center justify-center gap-1.5 text-sm', 'text-ink' => $col['role'] === 'value'])>
                                                        {{ $col['label'] }}
                                                        @if ($col['locked'])
                                                            <svg viewBox="0 0 12 14" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3 w-3 shrink-0" aria-hidden="true" data-lock><rect x="1" y="6" width="10" height="7" /><path d="M3.5 6V4a2.5 2.5 0 0 1 5 0v2" /></svg>
                                                            <span class="sr-only">{{ __('Locked') }}: {{ $col['locked'] }}</span>
                                                        @endif
                                                    </span>
                                                    <span class="t-num block text-sm">{{ __('out of :n', ['n' => $col['max']]) }}</span>
                                                </th>
                                            @endforeach
                                        </tr>
                                    @endif
                                </thead>
                                {{-- The rows are drawn in the browser from `students`, not sent
                                     as HTML; the row below is written once (R-9). wire:ignore -
                                     Alpine owns what is inside. Every box's typing, keys and
                                     paste are heard here, once (register-grid.js cellAt). --}}
                                <tbody wire:ignore x-on:input="onInput($event)" x-on:keydown="onKey($event)" x-on:paste="onPaste($event)" x-on:focusin="onFocus($event)">
                                    <template x-for="(s, r) in students" :key="s.id">
                                        <tr x-show="visible(s)" class="u-row" :class="rowError(s.id) ? 'bg-error-fill' : ''">
                                            <td data-cell="identity">
                                                <span class="m-who">
                                                    <span class="m-roll t-num text-sm" x-text="s.roll"></span>
                                                    <span>
                                                        <span :id="'rg-s' + s.id" class="m-name" x-text="s.name"></span>
                                                        <span x-show="s.stream" x-cloak class="block text-sm text-ink-muted" x-text="s.stream"></span>
                                                        <span class="block text-sm text-error" x-show="rowError(s.id)" x-text="rowError(s.id)" x-cloak role="alert"></span>
                                                    </span>
                                                </span>
                                            </td>
                                            <td class="t-num text-ink-soft md:whitespace-nowrap" data-label="{{ __('Adm no') }}" x-text="s.adm || '—'"></td>
                                            <td class="text-ink-soft md:whitespace-nowrap" data-label="{{ __('Class / Section') }}" x-text="s.cls"></td>
                                            <td class="t-num text-ink-soft" data-label="{{ __('Attendance') }}" x-show="showsAttendance" x-text="s.att"></td>
                                            @foreach ($columns as $c => $col)
                                                <td data-label="{{ $col['name'] }}" x-show="shows({{ $c }})" @class(['md:text-center', 't-num text-ink-soft' => $col['carried'] && $col['role'] !== 'value', 't-num font-medium text-ink' => $col['role'] === 'value'])
                                                    @if ($col['carried']) x-text="cellText(s.id, @js($col['id']))" @endif>
                                                    @unless ($col['carried'])
                                                        <template x-if="values[s.id][@js($col['id'])] !== null">
                                                            <input autocomplete="off" :data-grid="r + '-{{ $c }}'"
                                                                @if ($col['graded'] || ($col['either'] ?? false)) maxlength="10" @else inputmode="decimal" maxlength="6" @endif
                                                                x-model="values[s.id][@js($col['id'])]" :class="cellClass(s.id, @js($col['id']))"
                                                                :aria-invalid="errors[s.id]?.[@js($col['id'])] ? 'true' : 'false'"
                                                                :aria-labelledby="'rg-h{{ $col['id'] }} rg-s' + s.id"
                                                                @class(['u-input m-box text-body-lg !text-center', 't-num' => ! $col['graded'], 'font-medium' => $col['graded']])
                                                                @disabled($readOnly || $col['locked']) />
                                                        </template>
                                                        <span x-show="values[s.id][@js($col['id'])] === null" class="text-ink-muted" title="{{ __('Does not take this subject') }}">—</span>
                                                    @endunless
                                                </td>
                                            @endforeach
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>

                        <p class="text-sm text-ink-muted" x-show="find !== '' || onlyEmpty || subject !== '' || tab !== 'all'" x-cloak>{{ __('Filtered — the hidden rows and columns keep their marks.') }}</p>
                    @endif
                </div>
                </x-card>

                @if ($columns !== [] && $grid['rows']->isNotEmpty())
                    {{-- Where it stands. Pinned to the bottom so it is in sight while typing. --}}
                    <div class="sticky bottom-0 z-20 flex flex-wrap items-center justify-between gap-x-4 gap-y-2 border border-line bg-surface-raised px-3 py-2 sm:px-5 sm:py-3" style="padding-bottom: max(0.5rem, env(safe-area-inset-bottom));">
                        <p class="text-body text-ink-soft" x-show="progress.all > 0">
                            <span class="t-num text-lead-lg text-ink" x-text="progress.filled"></span><span class="t-num">/<span x-text="progress.all"></span></span>
                            {{ __('boxes filled') }}
                        </p>
                        <p class="text-body text-ink-soft" x-show="progress.all === 0" x-cloak>{{ trans_choice('{1}1 student|[2,*]:count students', $grid['rows']->count(), ['count' => $grid['rows']->count()]) }}</p>

                        @if ($typable)
                            <div class="flex flex-wrap items-center gap-3" aria-live="polite">
                                <span x-show="status === 'pending'" x-cloak class="flex items-center gap-2 text-sm text-ink-muted"><span class="h-2 w-2 bg-warning" aria-hidden="true"></span>{{ __('Waiting…') }}</span>
                                <span x-show="status === 'saving'" x-cloak class="text-sm text-ink-muted">{{ __('Saving…') }}</span>
                                <span x-show="status === 'saved'" x-cloak class="t-label bg-success-fill px-2.5 py-1.5 text-success">{{ __('Saved') }} <span class="t-num" x-text="savedAt"></span></span>
                                <span x-show="status === 'invalid'" x-cloak class="text-sm text-error">{{ __('Fix the red boxes — they are not saved') }}</span>
                                <span x-show="status === 'error'" x-cloak class="flex items-center gap-2">
                                    <span class="text-sm text-error">{{ __('Could not save — your marks are kept here.') }}</span>
                                    <x-button variant="ghost-danger" size="sm" x-on:click="save()">{{ __('Retry') }}</x-button>
                                </span>
                            </div>
                        @endif
                    </div>
                @endif
            </section>
        @endif
            </div>
        </div>
    @endif
</div>

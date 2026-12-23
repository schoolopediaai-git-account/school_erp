@php
    $statuses = [
        'NOT_STARTED' => [__('Not started'), 'bg-surface-sunk text-ink-muted', 'border-l-line-strong'],
        'STARTED' => [__('In progress'), 'bg-warning-fill text-warning', 'border-l-warning'],
        'COMPLETE' => [__('Ready to submit'), 'bg-surface-tint text-copper-text', 'border-l-copper'],
        'SUBMITTED' => [__('Submitted'), 'bg-success-fill text-success', 'border-l-success'],
    ];
@endphp

<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header
        :title="__('Marks entry')"
        :subtitle="__('Pick a subject, type each student’s marks and press Enter to go to the next. Every row saves by itself.')"
    />

    @if ($exams->isEmpty())
        <div class="flex flex-col items-start gap-3 border border-dashed border-line bg-surface-raised px-5 py-10">
            <p class="text-body text-ink-muted">{{ __('Marks are entered once an exam’s date sheet is out, and no exam this session has one yet.') }}</p>
            @can('exams.setup')
                <x-button size="sm" :href="route('exams.index')" wire:navigate>{{ __('Go to Exams') }}</x-button>
            @endcan
        </div>

    {{-- ============================================================ lists --}}
    @elseif (! $sheet && ! $refusal)
        @php
            $submitted = $sheets->where('status', 'SUBMITTED')->count();
            $classesInList = $sheets->pluck('class')->unique('id')->sortBy('sequence');
        @endphp

        <section class="u-hover-shadow flex flex-col gap-4 border border-line border-t-[3px] border-t-copper bg-surface-raised p-4 sm:flex-row sm:items-end sm:gap-6 sm:p-5"
            aria-label="{{ __('Which exam') }}">
            <div class="sm:max-w-md sm:flex-1" wire:key="exam-pick-{{ $examId }}">
                <x-form.select name="examId" :label="__('Exam')" keyed wire:model.live="examId"
                    :options="$exams->mapWithKeys(fn ($e) => [$e->id => $e->name.' — '.$e->dateLabel()])->all()" />
            </div>

            @if ($sheets->isNotEmpty())
                <div class="flex flex-col gap-2 sm:min-w-[15rem] sm:pb-1">
                    <p class="text-body text-ink">
                        <span class="t-num text-heading">{{ $submitted }}</span><span class="t-num text-ink-muted">/{{ $sheets->count() }}</span>
                        {{ __('subject lists submitted') }}
                    </p>
                    <div class="h-1.5 w-full bg-line-soft" role="img" aria-label="{{ __(':done of :total submitted', ['done' => $submitted, 'total' => $sheets->count()]) }}">
                        <div class="u-grow-x h-full bg-copper" style="width: {{ (int) round($submitted / $sheets->count() * 100) }}%"></div>
                    </div>
                </div>
            @endif
        </section>

        {{-- Closing the whole exam: the principal's, once every list is in. --}}
        @if ($exam?->marksClosed())
            <div class="flex flex-col gap-3 border-l-[3px] border-l-success bg-success-fill px-5 py-4 sm:flex-row sm:items-start sm:justify-between">
                <p class="text-body text-ink">
                    {{ __('Marks entry for :exam was closed by :name on :date. Nothing in it can change.', [
                        'exam' => $exam->name,
                        'name' => $exam->marksClosedBy?->name ?? __('someone'),
                        'date' => $exam->marks_closed_at->format('d/m/Y'),
                    ]) }}
                </p>
                @if ($canReopen)
                    <div class="flex flex-col gap-2 sm:flex-row sm:items-start">
                        <div class="sm:w-64">
                            <x-form.field name="openReason" :label="__('Why open it again?')" :helper="__('Goes in the change log')" wire:model="openReason" />
                        </div>
                        <x-button size="sm" variant="ghost" wire:click="openExam" class="sm:mt-6"
                            wire:confirm="{{ __('Open marks entry for this exam again?') }}">{{ __('Open again') }}</x-button>
                    </div>
                @endif
            </div>
        @elseif ($canReopen && $sheets->isNotEmpty())
            <div class="flex flex-wrap items-center justify-between gap-3 border border-line-soft bg-surface-raised px-5 py-3">
                <p class="text-sm text-ink-muted">
                    {{ $submitted === $sheets->count()
                        ? __('Every list is submitted. Close marks entry to lock the whole exam.')
                        : __('Once every list is submitted, marks entry for the whole exam can be closed.') }}
                </p>
                <x-button size="sm" variant="ghost" wire:click="closeExam" :disabled="$submitted !== $sheets->count()"
                    wire:confirm="{{ __('Close marks entry for this exam? No list can be changed or reopened until it is opened again.') }}">
                    {{ __('Close marks entry') }}
                </x-button>
            </div>
        @endif

        @if ($sheets->isEmpty())
            <div class="flex flex-col items-start gap-2 border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-5">
                <p class="text-body text-ink-soft">{{ __('No subject list of yours is in :exam.', ['exam' => $exam?->name]) }}</p>
                <p class="text-sm text-ink-muted">{{ __('Marks are entered by the teacher who takes the subject — the office names them on Timetable setup → Subject teachers.') }}</p>
            </div>
        @else
            <div class="u-hover-shadow flex flex-col gap-3 border border-line-soft bg-surface-raised px-4 py-4 sm:flex-row sm:items-end sm:justify-between sm:px-5">
                {{-- Class, then section: the two a teacher thinks in. The
                     section list follows the class; with no class it filters
                     one section across all of them. --}}
                <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:gap-5">
                    @if ($classesInList->count() > 1)
                        <div class="sm:w-56" wire:key="class-filter-{{ $examId }}">
                            <x-form.select name="classFilter" :label="__('Class')" keyed wire:model.live="classFilter" :placeholder="__('All classes')"
                                :options="$classesInList->mapWithKeys(fn ($c) => [$c->id => $c->name])->all()" />
                        </div>
                    @endif

                    @if (count($sectionOptions) > 1 || $sectionFilter !== '')
                        <div class="sm:w-56" wire:key="section-filter-{{ $examId }}-{{ $classFilter }}">
                            <x-form.select name="sectionFilter" :label="__('Section')" keyed wire:model.live="sectionFilter" :placeholder="__('All sections')"
                                :options="$sectionOptions" />
                        </div>
                    @endif

                    @if ($classFilter !== '' || $sectionFilter !== '')
                        <button type="button" wire:click="clearFilters"
                            class="t-label self-start pb-2 text-sm text-ink-muted transition-colors hover:text-copper sm:self-end">{{ __('Clear') }}</button>
                    @endif
                </div>

                <div class="flex border border-line" role="group" aria-label="{{ __('Which lists') }}">
                    @foreach (['todo' => __('To do'), 'all' => __('All lists')] as $value => $text)
                        <button type="button" wire:click="$set('show', '{{ $value }}')" aria-pressed="{{ $show === $value ? 'true' : 'false' }}"
                            @class([
                                't-label px-4 py-2 transition-colors',
                                'bg-copper text-ink-invert' => $show === $value,
                                'bg-surface-raised text-ink-soft hover:text-ink' => $show !== $value,
                            ])>{{ $text }}</button>
                    @endforeach
                </div>
            </div>

            @if ($visible->isEmpty())
                <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-success bg-success-fill px-5 py-5">
                    <p class="text-body text-ink">{{ ($classFilter !== '' || $sectionFilter !== '') && $show !== 'todo'
                        ? __('No subject list for this class and section.')
                        : __('Every list here is submitted.') }}</p>
                    <button type="button" wire:click="$set('show', 'all')" class="t-label text-copper-text">{{ __('Show all lists') }}</button>
                </div>
            @else
                @foreach ($visible->groupBy(fn ($s) => $s['class']->id) as $group)
                    {{-- Each class is a white card of its subject lists. --}}
                    <x-card :title="$group->first()['class']->name" tone="raised" :accent="$loop->even ? 'amber' : 'copper'" aria-label="{{ $group->first()['class']->name }}">
                        <x-slot:action>
                            <span class="t-overline text-ink-muted">{{ trans_choice('{1}1 list|[2,*]:count lists', $group->count(), ['count' => $group->count()]) }}</span>
                        </x-slot:action>
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
                            @foreach ($group as $s)
                                @php [$statusText, $chip, $edge] = $statuses[$s['status']]; @endphp
                                <button type="button" wire:key="sheet-{{ $s['key'] }}"
                                    wire:click="open({{ $s['class']->id }}, {{ $s['section']?->id ?? 0 }}, {{ $s['subject']->id }})"
                                    class="u-lift flex flex-col gap-3 border border-l-[3px] border-line {{ $edge }} bg-surface-raised p-4 text-left transition-colors hover:border-copper">
                                    <span class="flex items-start justify-between gap-3">
                                        <span class="min-w-0">
                                            <span class="block truncate font-medium text-ink">{{ $s['subject']->name }}</span>
                                            <x-subject-tag :subject="$s['subject']" />
                                            <span class="block text-sm text-ink-muted">
                                                {{ $s['section'] ? __('Section :s', ['s' => $s['section']->name]) : __('Whole class') }}
                                                · {{ trans_choice('{1}1 student|[2,*]:count students', $s['students'], ['count' => $s['students']]) }}
                                            </span>
                                        </span>
                                        <span class="t-label shrink-0 px-2 py-0.5 {{ $chip }}">{{ $statusText }}</span>
                                    </span>
                                    <span class="flex items-center gap-3">
                                        <span class="h-1.5 flex-1 bg-line-soft">
                                            <span class="u-grow-x block h-full {{ $s['status'] === 'SUBMITTED' ? 'bg-success' : 'bg-copper' }}" style="width: {{ (int) round($s['done'] / $s['students'] * 100) }}%"></span>
                                        </span>
                                        <span class="t-num text-sm text-ink-soft">{{ $s['done'] }}/{{ $s['students'] }}</span>
                                    </span>
                                </button>
                            @endforeach
                        </div>
                    </x-card>
                @endforeach
            @endif
        @endif

    {{-- ======================================================= refused --}}
    @elseif ($refusal)
        <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-warning bg-warning-fill px-5 py-5">
            <p class="text-body text-ink">{{ $refusal }}</p>
            <x-button size="sm" variant="ghost" wire:click="close">‹ {{ __('All subject lists') }}</x-button>
        </div>

    {{-- ========================================================== the grid --}}
    @else
        @php
            $submittedList = (bool) $sheet['record']?->isSubmitted();
            // Without Edit the list is shown, never typed into (marks-grid.js honours readOnly).
            $readOnly = $submittedList || Gate::denies('exam.marks.enter:edit');
            $graded = $sheet['graded'];
            $entry = $sheet['entry'];
            $carriedParts = $sheet['carried'];
            $markCols = $graded ? [] : $entry->pluck('id')->all();
            $bandList = $sheet['bands']->map(fn ($b) => [
                'grade' => $b->grade,
                'min' => $b->min_percent === null ? null : (float) $b->min_percent,
                'remark' => $b->remark,
                'fail' => (bool) $b->is_fail,
            ])->values()->all();
            $showsGrade = $bandList !== [];
            // Marks or grade (marks-or-grade-plan.md 2b): each student gets the
            // marks boxes or a grade picked from the scale - never both. With no
            // scale in force the list is marks only, as before.
            $either = ($sheet['either'] ?? false) && ! $graded && $showsGrade;
            // A Grade subject of one part: ONE box a student reads marks, a
            // grade, a percentage or AB (simple-grades-plan.md rule 5). With
            // several parts the part boxes take marks and the Grade box a
            // grade or a percentage.
            $single = $either && count($markCols) === 1;
            $percent = (bool) ($sheet['percent'] ?? false);
            $gradeList = collect($bandList)->pluck('grade')->join(', ');
            // A graded subject has one box a row, keyed "grade"; a marks-or-grade
            // list has its marks boxes and then the grade, last.
            // A part brought in from earlier tests with its tests typed here
            // (tests-typed-in-part-plan.md): a box per test, saved into that
            // test, then the worked-out part. A test with more than one part
            // for the subject has no single box - its total is only shown.
            $typedTests = $sheet['tests'] ?? [];
            $testBoxes = collect($typedTests)->flatten(1);
            $testKeys = $testBoxes->whereNotNull('entry')->pluck('key')->all();
            $shownKeys = $testBoxes->whereNull('entry')->pluck('key')->all();
            $cols = [...($graded ? ['grade'] : ($either && ! $single ? [...$markCols, 'grade'] : $markCols)), ...$testKeys];
            // A row graded directly shows its grade and empty marks boxes -
            // or, with one box, the grade in it.
            $values = $sheet['rows']->mapWithKeys(fn ($r) => [$r['student']->id => (object) (($either
                ? ($single
                    ? [$markCols[0] => (string) ($r['value'] ?? '')]
                    : (($r['direct'] ?? false)
                        ? array_merge($r['cells'], array_fill_keys($markCols, ''))
                        : $r['cells'] + ['grade' => '']))
                : $r['cells']) + array_intersect_key($r['tests'] ?? [], array_flip($testKeys)))])->all();
            $shown = $shownKeys === [] ? [] : $sheet['rows']->mapWithKeys(fn ($r) => [$r['student']->id => (object) array_intersect_key($r['tests'] ?? [], array_flip($shownKeys))])->all();
            $carried = $sheet['rows']->mapWithKeys(fn ($r) => [$r['student']->id => (object) $r['carried']])->all();
            // A test box is out of that test's own marks.
            $testMax = $testBoxes->mapWithKeys(fn ($box) => [$box['key'] => $box['out_of']])->all();
            $maxes = collect($cols)->mapWithKeys(fn ($id) => [$id => $testMax[$id] ?? $sheet['max'][$id] ?? 0])->all();
            $order = $sheet['rows']->map(fn ($r) => $r['student']->id)->values()->all();
            // A row's name, roll number, whether it missed the paper, and what
            // the search box matches - in the order the rows are drawn.
            $students = $sheet['rows']->map(fn ($r) => [
                'id' => $r['student']->id,
                'roll' => $r['enrollment']->roll_no ?? '·',
                'name' => $r['student']->fullName(),
                // The RTE badge beside the name (owner, 2026-10-15).
                'rte' => $r['student']->isRte(),
                'missed' => in_array($r['student']->id, $sheet['missed'], true),
                'find' => mb_strtolower($r['student']->fullName().' '.$r['enrollment']->roll_no.' '.$r['student']->admission_no),
            ])->values()->all();
            $columns = ($graded ? 1 : count($markCols)) + $testBoxes->count() + $carriedParts->count() + ($showsGrade && ! $graded ? 1 : 0);
            $labels = $entry->concat($carriedParts)
                ->mapWithKeys(fn ($part) => [$part->id => $part->title.' · '.__('out of :n', ['n' => $sheet['max'][$part->id]])])
                ->union($testBoxes->mapWithKeys(fn ($box) => [$box['key'] => $box['exam']->name.' · '.__('out of :n', ['n' => $box['out_of']])]))
                ->put('total', __('Total').' · '.__('out of :n', ['n' => $sheet['total']]))
                // The one box of a Grade subject takes a grade too.
                ->when($single, fn ($l) => $l->put($markCols[0], $entry->first()->title.' · '.__('out of :n, or a grade', ['n' => $sheet['max'][$markCols[0]]])))
                ->all();
            $partHint = fn ($part) => $part->best_of && count($typedTests[$part->id] ?? []) > 1
                ? __('out of :n · best :b', ['n' => $sheet['max'][$part->id], 'b' => $part->best_of])
                : __('out of :n · worked out', ['n' => $sheet['max'][$part->id]]);
        @endphp

        <section
            wire:key="sheet-{{ $examId }}-{{ $classId }}-{{ $sectionId }}-{{ $subjectId }}-{{ $readOnly ? 'locked' : 'open' }}"
            x-data="@if ($either)@include('livewire.exams.partials.marks-either-grid')(@endif marksGrid({
                values: @js((object) $values),
                carried: @js((object) $carried),
                cols: @js($cols),
                max: @js((object) $maxes),
                pass: @js($sheet['pass']),
                order: @js($order),
                students: @js($students),
                readOnly: @js($readOnly),
                messages: @js([
                    'format' => __('Type marks like 32 or 32.5, or A for absent.'),
                    'tooMany' => __('This box is out of :max.'),
                    'grade' => __('Type one of :grades, or AB for absent.', ['grades' => $gradeList]),
                    // A Grade subject's box (typed-box.js), worded as MarkEntryService::readTyped().
                    'typed' => [
                        'either' => $percent
                            ? __('Type marks, a grade (:grades) or a percentage (62%). AB for absent.', ['grades' => $gradeList])
                            : __('Type marks or a grade (:grades). AB for absent.', ['grades' => $gradeList]),
                        'noPercent' => __('This scale has no percentages. Type marks or a grade.'),
                        'overHundred' => __('A percentage is at most 100%.'),
                        'noGrade' => __('This percentage reaches no grade on this scale.'),
                        'marksInParts' => __('Type the marks in each part’s box. This box takes a grade or a percentage.'),
                        'tooMany' => __('This box is out of :max.'),
                    ],
                ]),
                graded: @js($graded),
                bands: @js($bandList),
                outOf: @js($sheet['total']),
                missed: @js(array_values(array_intersect($sheet['missed'], $order))),
                sat: @js(array_values($sheet['sat'])),
                tests: @js($testKeys),
                needs: @js(array_keys($typedTests)),
                shown: @js((object) $shown),
            })@if ($either), @js(['marks' => $markCols, 'single' => $single, 'converts' => $percent, 'fromMarks' => __('From marks: :grade'), 'fromPercent' => __(':percent% is :grade')]))@endif"
            data-leave-warning="{{ __('Some marks are not saved yet. Leave anyway?') }}"
            class="flex flex-col gap-5"
            aria-label="{{ __('Marks for :subject, :class', ['subject' => $subject->name, 'class' => $sheet['label']]) }}"
        >
            {{-- The sheet is a white card like every section; the progress bar
                 stays outside it so it can pin to the bottom of the screen. --}}
            <x-card :lift="false" tone="raised" accent="copper">
            <div class="flex flex-col gap-5">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div class="flex min-w-0 items-start gap-3">
                    <x-button variant="ghost" size="sm" x-on:click="leave(() => $wire.close())" aria-label="{{ __('Back to all subject lists') }}">‹ <span class="hidden sm:inline">{{ __('All lists') }}</span></x-button>
                    <div class="min-w-0">
                        <h2 class="text-heading-lg leading-7 font-medium text-ink">{{ $subject->name }} <x-subject-tag :subject="$subject" /></h2>
                        <p class="text-body text-ink-soft">{{ $sheet['label'] }} · {{ $exam->name }}</p>
                    </div>
                </div>
                @if ($graded)
                    <p class="text-right text-body text-ink-soft">
                        {{ __('Graded') }}
                        <span class="block text-sm text-ink-muted">{{ __('scale from :date', ['date' => $sheet['scale']->effective_from->format('d/m/Y')]) }}</span>
                    </p>
                @else
                    <p class="text-right text-body text-ink-soft">
                        {{ __('Out of') }} <span class="t-num text-figure-sm leading-8 text-ink">{{ $sheet['total'] }}</span>
                        @if ($sheet['pass'] !== null)
                            <span class="block text-sm text-ink-muted">{{ __('pass mark :n', ['n' => $sheet['pass']]) }}</span>
                        @endif
                    </p>
                @endif
            </div>

            {{-- What each column is - or, graded, what each grade means. --}}
            <div class="flex flex-wrap gap-2">
                @if ($showsGrade)
                    @foreach ($sheet['bands'] as $band)
                        <span @class(['border px-2.5 py-1 text-sm', 'border-error text-error' => $band->is_fail, 'border-line bg-surface-sunk text-ink-soft' => ! $band->is_fail])>
                            <span class="font-medium text-ink">{{ $band->grade }}</span>
                            @if ($band->min_percent !== null) <span class="t-num">{{ rtrim(rtrim((string) $band->min_percent, '0'), '.') }}%+</span> @endif
                            @if ($band->remark) · {{ $band->remark }} @endif
                        </span>
                    @endforeach
                @endif
                @foreach ($entry as $part)
                    <span class="border border-line bg-surface-raised px-2.5 py-1 text-sm text-ink-soft">
                        {{ $part->title }} <span class="t-num text-ink">{{ $sheet['max'][$part->id] }}</span>
                    </span>
                @endforeach
                @foreach ($carriedParts as $part)
                    <span class="border border-dashed border-line-strong px-2.5 py-1 text-sm text-ink-muted">
                        {{ $part->title }} <span class="t-num">{{ $sheet['max'][$part->id] }}</span>
                        · {{ isset($typedTests[$part->id])
                            ? ($part->best_of
                                ? __('best :b of :tests, typed here', ['b' => $part->best_of, 'tests' => $sheet['sources'][$part->id] ?: __('earlier tests')])
                                : __('from :tests, typed here', ['tests' => $sheet['sources'][$part->id] ?: __('earlier tests')]))
                            : __('worked out from :tests', ['tests' => $sheet['sources'][$part->id] ?: __('earlier tests')]) }}
                    </span>
                @endforeach
            </div>

            @if ($submittedList)
                <div class="flex flex-wrap items-center justify-between gap-3 border-l-[3px] border-l-success bg-success-fill px-4 py-3">
                    <p class="text-body text-ink">
                        {{ __('Submitted by :name on :date. These marks are locked.', [
                            'name' => $sheet['record']->submittedBy?->name ?? __('someone'),
                            'date' => $sheet['record']->submitted_at?->format('d/m/Y') ?? '',
                        ]) }}
                    </p>
                    @if ($canReopen && ! $exam->marksClosed())
                        {{-- A reason, always: it goes in the change log. --}}
                        <div class="flex w-full flex-col gap-2 sm:w-auto sm:flex-row sm:items-start">
                            <div class="sm:w-72">
                                <x-form.field name="reopenReason" :label="__('Why reopen?')" :helper="__('Goes in the change log')" wire:model="reopenReason" />
                            </div>
                            <x-button size="sm" variant="ghost" wire:click="reopen" class="sm:mt-6"
                                wire:confirm="{{ __('Open these marks for changes again? The teacher will need to submit them again.') }}">
                                {{ __('Reopen') }}
                            </x-button>
                        </div>
                    @endif
                </div>
            @elseif ($readOnly)
                <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-4 py-3 text-body text-ink-soft">{{ __('You can see these marks but not change them.') }}</p>
            @else
                <p class="text-sm text-ink-muted">
                    @if ($single)
                        {{ $percent
                            ? __('Type marks, a grade (:grade), or a percentage (62%). AB for absent.', ['grade' => $bandList[0]['grade'] ?? 'A'])
                            : __('Type marks or a grade (:grade). AB for absent.', ['grade' => $bandList[0]['grade'] ?? 'A']) }}
                    @elseif ($either)
                        {{ $percent
                            ? __('Type marks in the part boxes, or a grade (:grade) or a percentage (62%) in the Grade box. AB for absent. One clears the other.', ['grade' => $bandList[0]['grade'] ?? 'A'])
                            : __('Type marks in the part boxes, or a grade (:grade) in the Grade box. AB for absent. One clears the other.', ['grade' => $bandList[0]['grade'] ?? 'A']) }}
                    @elseif ($graded)
                        <span class="hidden sm:inline">{{ __('Type the grade and press Enter to go to the next student. Type AB for absent. You can paste a whole column from Excel.') }}</span>
                        <span class="sm:hidden">{{ __('Type each student’s grade, AB for absent. Every row saves by itself.') }}</span>
                    @else
                        <span class="hidden sm:inline">{{ __('Type marks and press Enter to go to the next student. Type A for absent. You can paste a whole column from Excel.') }}</span>
                        <span class="sm:hidden">{{ __('Type each student’s marks, A for absent. Every row saves by itself.') }}</span>
                    @endif
                </p>
            @endif

            @if ($sheet['rows']->isEmpty())
                <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-4 text-body text-ink-soft">{{ __('Nobody is on this list.') }}</p>
            @else
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <input type="search" x-model="query" placeholder="{{ __('Find a student — name or roll no.') }}"
                        aria-label="{{ __('Find a student') }}" class="u-input sm:max-w-xs" />
                    @php $missedHere = count(array_intersect($sheet['missed'], $order)); @endphp
                    @if ($missedHere && ! $readOnly && $sheet['sat'] !== [])
                        <button type="button" x-on:click="fillMissed()"
                            class="t-label border border-line-strong px-3 py-2 text-sm text-ink transition-colors hover:border-copper hover:text-copper-text">
                            {{ trans_choice('{1}Put AB for the 1 student absent from the exam|[2,*]Put AB for the :count students absent from the exam', $missedHere, ['count' => $missedHere]) }}
                        </button>
                    @endif
                    <label class="flex cursor-pointer items-center gap-2 text-body text-ink-soft">
                        <input type="checkbox" x-model="onlyMissing" class="h-4 w-4 accent-copper" />
                        {{ $graded ? __('Only students with no grade') : ($either ? __('Only students with nothing entered') : __('Only students with marks missing')) }}
                    </label>
                </div>

                {{-- The grid runs to the card's edges; phone rows are their own cards. --}}
                <div class="u-sheet-wrap overflow-x-auto md:-mx-6">
                    {{-- The width is for columns; below 768px rows are cards and need none. --}}
                    <table class="u-marks u-sheet w-full border-collapse text-body md:min-w-[var(--grid-min)]" style="--grid-min: {{ 24 + $columns * 8 }}rem" data-stack data-pin="1">
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="t-overline px-4 py-3 align-bottom font-medium text-ink-muted md:pl-6">{{ __('Student') }}</th>
                                @if ($graded)
                                    <th id="mk-hg" class="px-3 py-3 align-bottom font-medium text-ink-muted"><span class="t-overline block">{{ __('Grade') }}</span></th>
                                @endif
                                @foreach ($entry as $part)
                                    <th id="mk-h{{ $part->id }}" class="px-3 py-3 align-bottom font-medium text-ink-muted">
                                        <span class="t-overline block">{{ $part->title }}</span>
                                        <span class="t-num block text-sm">{{ $single ? __('out of :n, or a grade', ['n' => $sheet['max'][$part->id]]) : __('out of :n', ['n' => $sheet['max'][$part->id]]) }}</span>
                                    </th>
                                @endforeach
                                @foreach ($carriedParts as $part)
                                    @foreach ($typedTests[$part->id] ?? [] as $box)
                                        <th id="mk-h{{ $box['key'] }}" class="px-3 py-3 align-bottom font-medium text-ink-muted">
                                            <span class="t-overline block">{{ $box['exam']->name }}</span>
                                            <span class="t-num block text-sm">{{ $box['entry'] === null ? __('out of :n · total', ['n' => $box['out_of']]) : __('out of :n', ['n' => $box['out_of']]) }}</span>
                                        </th>
                                    @endforeach
                                    <th class="px-3 py-3 align-bottom font-medium text-ink-muted">
                                        <span class="t-overline block">{{ $part->title }}</span>
                                        <span class="t-num block text-sm whitespace-nowrap">{{ isset($typedTests[$part->id]) ? $partHint($part) : __('out of :n · auto', ['n' => $sheet['max'][$part->id]]) }}</span>
                                    </th>
                                @endforeach
                                @if ($graded)
                                    <th class="px-3 py-3 align-bottom font-medium text-ink-muted md:pr-6"><span class="t-overline block">{{ __('Remark') }}</span></th>
                                @else
                                    <th class="px-3 py-3 align-bottom font-medium text-ink-muted @unless ($showsGrade) md:pr-6 @endunless">
                                        <span class="t-overline block">{{ __('Total') }}</span>
                                        <span class="t-num block text-sm">{{ __('out of :n', ['n' => $sheet['total']]) }}</span>
                                    </th>
                                    @if ($showsGrade)
                                        <th class="px-3 py-3 align-bottom font-medium text-ink-muted md:pr-6">
                                            <span @if ($either) id="mk-hge" @endif class="t-overline block">{{ __('Grade') }}</span>
                                            <span class="block text-sm">{{ $single ? __('typed, or from the marks') : ($either ? ($percent ? __('from the total, or type one') : __('or type one instead of marks')) : __('from the total')) }}</span>
                                        </th>
                                    @endif
                                @endif
                            </tr>

                            @unless ($readOnly)
                                {{-- One number into every empty box of a column. --}}
                                {{-- data-plain: inputs, not headings - it keeps its own light row. --}}
                                <tr data-plain class="border-b border-line bg-surface-tint">
                                    <td class="px-4 py-2 text-sm text-ink-soft md:pl-6">{{ __('Fill empty boxes with') }}</td>
                                    @if ($graded)
                                        <td class="px-3 py-2">
                                            <span class="flex items-center gap-2">
                                                <input type="text" maxlength="10" x-model="fill['grade']"
                                                    x-on:keydown.enter.prevent="fillEmpty('grade')"
                                                    aria-label="{{ __('Put this grade in every empty box') }}"
                                                    class="u-input w-16 py-1 text-center text-body" />
                                                <button type="button" x-on:click="fillEmpty('grade')" class="t-label text-copper-text hover:text-copper">{{ __('Fill') }}</button>
                                            </span>
                                        </td>
                                    @endif
                                    @foreach ($entry as $part)
                                        <td class="px-3 py-2">
                                            <span class="flex items-center gap-2">
                                                <input type="text" @unless ($single) inputmode="decimal" @endunless maxlength="{{ $single ? 10 : 6 }}" x-model="fill[{{ $part->id }}]"
                                                    x-on:keydown.enter.prevent="fillEmpty({{ $part->id }})"
                                                    aria-label="{{ __('Put this in every empty :part box', ['part' => $part->title]) }}"
                                                    class="u-input t-num w-16 py-1 text-center text-body" />
                                                <button type="button" x-on:click="fillEmpty({{ $part->id }})" class="t-label text-copper-text hover:text-copper">{{ __('Fill') }}</button>
                                            </span>
                                        </td>
                                    @endforeach
                                    @foreach ($carriedParts as $part)
                                        @foreach ($typedTests[$part->id] ?? [] as $box)
                                            <td class="px-3 py-2">
                                                @if ($box['entry'] !== null)
                                                    <span class="flex items-center gap-2">
                                                        <input type="text" inputmode="decimal" maxlength="6" x-model="fill['{{ $box['key'] }}']"
                                                            x-on:keydown.enter.prevent="fillEmpty('{{ $box['key'] }}')"
                                                            aria-label="{{ __('Put this in every empty :part box', ['part' => $box['exam']->name]) }}"
                                                            class="u-input t-num w-16 py-1 text-center text-body" />
                                                        <button type="button" x-on:click="fillEmpty('{{ $box['key'] }}')" class="t-label text-copper-text hover:text-copper">{{ __('Fill') }}</button>
                                                    </span>
                                                @endif
                                            </td>
                                        @endforeach
                                        {{-- The last part's own column joins the hint beside it. --}}
                                        @unless ($loop->last)
                                            <td></td>
                                        @endunless
                                    @endforeach
                                    <td colspan="{{ ($carriedParts->isNotEmpty() ? 1 : 0) + 1 + ($showsGrade && ! $graded ? 1 : 0) }}" class="px-3 py-2 text-sm text-ink-muted md:pr-6">{{ $graded ? __('Handy when most of the class has the same grade') : __('Handy for notebook or oral marks') }}</td>
                                </tr>
                            @endunless
                        </thead>
                        {{-- Every box's typing, keys and paste are heard here, once (marks-grid.js cellAt). --}}
                        {{-- The rows are drawn in the browser from `students`, not sent as
                             HTML: forty rows of boxes were over 100 KB a response, and grew
                             with every part and every student (R-9, M11-10). The row below
                             is written once. wire:ignore - Alpine owns what is inside, and a
                             Livewire morph would take away rows it did not send.
                             Every box's typing, keys and paste are heard here (cellAt). --}}
                        <tbody wire:ignore x-on:input="onInput($event)" x-on:keydown="onKey($event)" x-on:paste="onPaste($event)" x-on:focusin="onFocus($event)">
                            <template x-for="(s, r) in students" :key="s.id">
                                <tr x-show="visible(s.id, s.find)" class="u-row" :class="rowClass(s.id)">
                                    <td data-cell="identity">
                                        <span class="m-who">
                                            <span class="m-roll t-num text-sm" x-text="s.roll"></span>
                                            <span>
                                                <span class="flex min-w-0 items-center"><span :id="'mk-s' + s.id" class="m-name" x-text="s.name"></span><x-rte-badge :rte="true" class="ml-1 shrink-0" x-show="s.rte" x-cloak /></span>
                                                <span x-show="s.missed" x-cloak class="t-overline mt-0.5 inline-block bg-warning-fill px-1.5 py-0.5 text-sm text-warning">{{ __('Absent in exam') }}</span>
                                                <span class="block text-sm text-error" x-show="rowError(s.id)" x-text="rowError(s.id)" x-cloak role="alert"></span>
                                            </span>
                                        </span>
                                    </td>

                                    @if ($graded)
                                        <td data-label="{{ __('Grade') }}">
                                            <input autocomplete="off" maxlength="10" :data-grid="r + '-0'"
                                                x-model="values[s.id]['grade']" :class="cellClass(s.id, 'grade')"
                                                :aria-labelledby="'mk-hg mk-s' + s.id"
                                                class="u-input m-box text-body-lg font-medium" @disabled($readOnly) />
                                        </td>
                                        <td data-label="{{ __('Remark') }}">
                                            <span :class="below(s.id) ? 'text-error' : 'text-ink-soft'" x-text="remarkText(s.id)"></span>
                                            <span class="block text-sm text-ink-muted" x-show="isAbsent(s.id)" x-cloak>{{ __('absent') }}</span>
                                        </td>
                                    @endif

                                    @foreach ($entry as $c => $part)
                                        <td data-label="{{ $labels[$part->id] }}">
                                            <input @unless ($single) inputmode="decimal" @endunless autocomplete="off" maxlength="{{ $single ? 10 : 6 }}" :data-grid="r + '-{{ $c }}'"
                                                x-model="values[s.id][{{ $part->id }}]" :class="cellClass(s.id, {{ $part->id }})"
                                                :aria-labelledby="'mk-h{{ $part->id }} mk-s' + s.id"
                                                class="u-input m-box t-num text-body-lg" @disabled($readOnly) />
                                        </td>
                                    @endforeach

                                    @foreach ($carriedParts as $part)
                                        @foreach ($typedTests[$part->id] ?? [] as $box)
                                            @if ($box['entry'] !== null)
                                                <td data-label="{{ $labels[$box['key']] }}">
                                                    <input inputmode="decimal" autocomplete="off" maxlength="6" :data-grid="r + '-{{ array_search($box['key'], $cols, true) }}'"
                                                        x-model="values[s.id]['{{ $box['key'] }}']" :class="cellClass(s.id, '{{ $box['key'] }}')"
                                                        :aria-labelledby="'mk-h{{ $box['key'] }} mk-s' + s.id"
                                                        class="u-input m-box t-num text-body-lg" @disabled($readOnly) />
                                                </td>
                                            @else
                                                <td class="t-num text-ink-soft" data-label="{{ $labels[$box['key']] }}"><span x-text="shownText(s.id, '{{ $box['key'] }}')"></span></td>
                                            @endif
                                        @endforeach
                                        <td class="t-num {{ isset($typedTests[$part->id]) ? 'font-medium text-ink' : 'text-ink-soft' }}" data-label="{{ $labels[$part->id] }}"><span x-text="carriedText(s.id, {{ $part->id }})"></span></td>
                                    @endforeach

                                    @unless ($graded)
                                        <td class="t-num" data-label="{{ $labels['total'] }}">
                                            <span class="text-lead" :class="below(s.id) ? 'text-error' : 'text-ink'" x-text="totalText(s.id)"></span>
                                            <span class="block text-sm text-error" x-show="below(s.id)" x-cloak>{{ __('below pass') }}</span>
                                            <span class="block text-sm text-ink-muted" x-show="isAbsent(s.id)" x-cloak>{{ __('absent') }}</span>
                                        </td>
                                        @if ($single)
                                            {{-- The grade typed in the box, or the one the marks reach. --}}
                                            <td data-label="{{ __('Grade') }}">
                                                <span class="text-lead font-medium" :class="below(s.id) ? 'text-error' : 'text-ink'" x-text="gradeText(s.id)"></span>
                                                <span class="block text-sm text-ink-muted" x-show="eitherNote(s.id)" x-text="eitherNote(s.id)" x-cloak></span>
                                            </td>
                                        @elseif ($either)
                                            {{-- Typed, as every box: a grade of the scale, a percentage, or AB. --}}
                                            <td data-label="{{ __('Grade') }}">
                                                <input autocomplete="off" maxlength="10" :data-grid="r + '-{{ count($markCols) }}'"
                                                    x-model="values[s.id]['grade']" :class="cellClass(s.id, 'grade')"
                                                    :aria-labelledby="'mk-hge mk-s' + s.id"
                                                    class="u-input m-box text-body-lg font-medium" @disabled($readOnly) />
                                                <span class="block px-2 text-sm text-ink-muted" x-show="eitherNote(s.id)" x-text="eitherNote(s.id)" x-cloak></span>
                                            </td>
                                        @elseif ($showsGrade)
                                            <td data-label="{{ __('Grade') }}">
                                                <span class="text-lead font-medium text-ink" x-text="gradeText(s.id)"></span>
                                                <span class="block text-sm text-ink-muted" x-text="remarkText(s.id)"></span>
                                            </td>
                                        @endif
                                    @endunless
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>

                <p class="text-sm text-ink-muted" x-show="query !== '' || onlyMissing" x-cloak>{{ __('Filtered — the hidden rows keep their marks.') }}</p>
            @endif
            </div>
            </x-card>

            {{-- Every change after a value was there, and every submit and reopen. --}}
            @if ($changes->isNotEmpty())
                <x-card :lift="false" tone="raised" accent="stone" :title="__('Changes')" wire:key="changes-{{ $changes->count() }}">
                    <x-slot:action>
                        <span class="t-overline text-ink-muted">{{ trans_choice('{1}1 entry|[2,*]:count entries', $changes->count(), ['count' => $changes->count()]) }}</span>
                    </x-slot:action>
                    <ol class="-mt-2 flex max-h-80 flex-col divide-y divide-line-soft overflow-y-auto">
                        @foreach ($changes as $change)
                            <li class="flex flex-col gap-1 py-2.5 sm:flex-row sm:items-baseline sm:justify-between sm:gap-6" wire:key="change-{{ $change->id }}">
                                <span class="min-w-0 text-body text-ink">
                                    @if ($change->student)
                                        <span class="font-medium">{{ $change->student->fullName() }}</span> ·
                                    @endif
                                    <span @class(['font-medium text-copper-text' => in_array($change->action, ['SUBMITTED', 'REOPENED', 'CLOSED', 'OPENED'], true)])>{{ $change->description() }}</span>
                                    @if ($change->note)
                                        <span class="block text-sm text-ink-soft">“{{ $change->note }}”</span>
                                    @endif
                                </span>
                                <span class="t-num shrink-0 text-sm text-ink-muted">
                                    {{ $change->user?->name ?? __('someone') }} · {{ $change->created_at->format('d/m/Y H:i') }}
                                </span>
                            </li>
                        @endforeach
                    </ol>
                </x-card>
            @endif

            @unless ($sheet['rows']->isEmpty())
                {{-- Where it stands, and handing it in. --}}
                <div class="sticky bottom-0 z-20 flex flex-wrap items-center justify-between gap-x-4 gap-y-2 border border-line bg-surface-raised px-3 py-2 sm:px-5 sm:py-3" style="padding-bottom: max(0.5rem, env(safe-area-inset-bottom));">
                    <p class="text-body text-ink-soft">
                        <span class="t-num text-lead-lg text-ink" x-text="doneCount">{{ $sheet['done'] }}</span><span class="t-num">/{{ count($order) }}</span>
                        {{ __('done') }}
                        <span x-show="absentCount" x-cloak class="text-sm text-ink-muted">· <span class="t-num" x-text="absentCount"></span> {{ __('absent') }}</span>
                    </p>

                    <div class="flex flex-wrap items-center gap-3" aria-live="polite">
                        @unless ($readOnly)
                            <span x-show="status === 'pending'" x-cloak class="flex items-center gap-2 text-sm text-ink-muted"><span class="h-2 w-2 bg-warning" aria-hidden="true"></span>{{ __('Waiting…') }}</span>
                            <span x-show="status === 'saving'" x-cloak class="text-sm text-ink-muted">{{ __('Saving…') }}</span>
                            <span x-show="status === 'saved'" x-cloak class="t-label bg-success-fill px-2.5 py-1.5 text-success">{{ __('Saved') }} <span class="t-num" x-text="savedAt"></span></span>
                            <span x-show="status === 'invalid'" x-cloak class="text-sm text-error">{{ __('Fix the red boxes — they are not saved') }}</span>
                            <span x-show="status === 'error'" x-cloak class="flex items-center gap-2">
                                <span class="text-sm text-error">{{ __('Could not save — your marks are kept here.') }}</span>
                                <x-button variant="ghost-danger" size="sm" x-on:click="save()">{{ __('Retry') }}</x-button>
                            </span>

                            <x-button size="sm" x-on:click="submit()" x-bind:disabled="doneCount < order.length || hasErrors">
                                {{ $graded ? __('Submit grades') : __('Submit marks') }}
                            </x-button>
                        @endunless

                        @if ($next)
                            <x-button size="sm" variant="ghost"
                                x-on:click="leave(() => $wire.open({{ $next['class']->id }}, {{ $next['section']?->id ?? 0 }}, {{ $next['subject']->id }}))">
                                {{ __('Next: :subject · :class', ['subject' => $next['subject']->fullLabel(), 'class' => $next['class']->code.($next['section'] ? ' '.$next['section']->name : '')]) }} ›
                            </x-button>
                        @endif
                    </div>
                </div>
            @endunless
        </section>
    @endif
</div>

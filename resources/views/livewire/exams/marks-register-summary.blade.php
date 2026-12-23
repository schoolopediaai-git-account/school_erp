{{--
 | Marks register -> Summary: who is behind.
 |
 | One card a class. In it a line a part of the result, and on each line a
 | chip a section: "A · 3 left" in the warning colour opens the students
 | still missing a box; "B · done" goes straight to that page of the register.
 | Everything is one MarkRegisterService::summary() call; the side panel is
 | the only thing that asks for more.
--}}
<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header
        :title="__('Marks register')"
        :subtitle="__('Which sections still have marks to enter, part by part. Press a section to see who is left and in which subjects.')"
    />
    <x-exams.register-tabs tab="summary" :query="['exam' => $examId]" />

    @if ($exams->isEmpty())
        <div class="flex flex-col items-start gap-3 border border-dashed border-line bg-surface-raised px-5 py-10">
            <p class="text-body text-ink-muted">{{ __('Marks are entered once an exam has its subjects, and no exam this session is open for marks yet.') }}</p>
            @can('exams.setup')
                <x-button size="sm" :href="route('exams.index')" wire:navigate>{{ __('Go to Exams') }}</x-button>
            @endcan
        </div>
    @else
        <section class="u-hover-shadow flex flex-col gap-4 border border-line border-t-[3px] border-t-copper bg-surface-raised p-4 sm:flex-row sm:items-end sm:gap-6 sm:p-5"
            aria-label="{{ __('Which exam') }}">
            <div class="sm:max-w-md sm:flex-1" wire:key="exam-pick-{{ $examId }}">
                <x-form.select name="examId" :label="__('Exam')" keyed wire:model.live="examId"
                    :options="$exams->mapWithKeys(fn ($e) => [$e->id => $e->name.' — '.$e->dateLabel()])->all()" />
            </div>

            @if ($sectionsInAll > 0)
                <div class="flex flex-col gap-2 sm:min-w-[15rem] sm:pb-1">
                    <p class="text-body text-ink">
                        <span class="t-num text-heading">{{ $complete }}</span><span class="t-num text-ink-muted">/{{ $sectionsInAll }}</span>
                        {{ __('sections complete') }}
                    </p>
                    <div class="h-1.5 w-full bg-line-soft" role="img" aria-label="{{ __(':done of :total sections complete', ['done' => $complete, 'total' => $sectionsInAll]) }}">
                        <div class="u-grow-x h-full bg-copper" style="width: {{ (int) round($complete / $sectionsInAll * 100) }}%"></div>
                    </div>
                </div>
            @endif
        </section>

        @if ($rows->isEmpty())
            <div class="flex flex-col items-start gap-2 border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-5">
                <p class="text-body text-ink-soft">{{ __('No subject list of yours is in :exam.', ['exam' => $exam?->name]) }}</p>
                <p class="text-sm text-ink-muted">{{ __('Marks are entered by the teacher who takes the subject — the office names them on Timetable setup → Subject teachers.') }}</p>
            </div>
        @else
            @if ($rows->count() > 1)
                <div class="u-hover-shadow flex flex-col gap-3 border border-line-soft bg-surface-raised px-4 py-4 sm:flex-row sm:items-end sm:gap-5 sm:px-5">
                    <div class="sm:w-56" wire:key="class-filter-{{ $examId }}">
                        <x-form.select name="classFilter" :label="__('Class')" keyed wire:model.live="classFilter" :placeholder="__('All classes')"
                            :options="$rows->mapWithKeys(fn ($r) => [$r['class']->id => $r['class']->name])->all()" />
                    </div>
                    @if ($classFilter)
                        <button type="button" wire:click="$set('classFilter', null)"
                            class="t-label self-start pb-2 text-sm text-ink-muted transition-colors hover:text-copper sm:self-end">{{ __('Clear') }}</button>
                    @endif
                </div>
            @endif

            @foreach ($visible as $row)
                @php $class = $row['class']; @endphp
                <x-card :title="$class->name" tone="raised" :accent="$loop->even ? 'amber' : 'copper'" :lift="false"
                    wire:key="class-{{ $class->id }}" aria-label="{{ $class->name }}">
                    <x-slot:action>
                        <span class="t-overline text-ink-muted">{{ __('Total marks') }} <span class="t-num text-ink">{{ $row['total'] }}</span></span>
                    </x-slot:action>

                    <ul class="-mt-2 flex flex-col divide-y divide-line-soft">
                        @foreach ($row['parts'] as $part)
                            <li class="flex flex-col gap-3 py-3 sm:flex-row sm:items-start sm:justify-between sm:gap-6" wire:key="part-{{ $class->id }}-{{ $part['id'] }}">
                                <div class="min-w-0 sm:w-64 sm:shrink-0">
                                    <p class="font-medium text-ink">{{ $part['title'] }}</p>
                                    <p class="text-sm text-ink-muted">
                                        @if ($part['id'] === \App\Services\MarkRegisterService::GRADES)
                                            {{ __('Graded subjects') }}
                                        @else
                                            {{ __('out of :n', ['n' => $part['marks']]) }}@if ($part['grades']) · {{ __('with grades') }}@endif
                                        @endif
                                        · {{ trans_choice('{1}1 student|[2,*]:count students', $part['students'], ['count' => $part['students']]) }}
                                    </p>
                                </div>

                                <div class="flex flex-wrap gap-2">
                                    @foreach ($part['sections'] as $cell)
                                        @php
                                            $sectionId = $cell['section']?->id ?? 0;
                                            $name = $cell['section'] ? $cell['section']->name : __('Whole class');
                                        @endphp
                                        @if ($cell['missing'] > 0)
                                            <button type="button" wire:key="chip-{{ $class->id }}-{{ $part['id'] }}-{{ $sectionId }}"
                                                wire:click="open({{ $class->id }}, {{ $sectionId }}, {{ $part['id'] }})"
                                                aria-label="{{ __(':section: :n of :total students left — see who', ['section' => $name, 'n' => $cell['missing'], 'total' => $cell['students']]) }}"
                                                class="t-label flex items-center gap-2 border border-warning bg-warning-fill px-3 py-1.5 text-warning transition-colors hover:border-copper">
                                                <span>{{ $name }}</span>
                                                <span aria-hidden="true">·</span>
                                                <span class="t-num">{{ __(':n left', ['n' => $cell['missing']]) }}</span>
                                            </button>
                                        @else
                                            <a href="{{ route('exams.register', ['exam' => $examId, 'class' => $class->id, 'section' => $sectionId, 'part' => $part['id']]) }}" wire:navigate
                                                wire:key="chip-{{ $class->id }}-{{ $part['id'] }}-{{ $sectionId }}"
                                                aria-label="{{ __(':section: every student done — open in the register', ['section' => $name]) }}"
                                                class="t-label flex items-center gap-2 border border-success bg-success-fill px-3 py-1.5 text-success transition-colors hover:border-copper">
                                                <span>{{ $name }}</span>
                                                <span aria-hidden="true">·</span>
                                                <span>{{ __('done') }}</span>
                                            </a>
                                        @endif
                                    @endforeach
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </x-card>
            @endforeach
        @endif
    @endif

    {{-- ===================================================== who is left --}}
    @if ($panel)
        @php
            $sectionName = $panel['section'] ? __('Section :s', ['s' => $panel['section']->name]) : __('Whole class');
        @endphp
        <x-drawer wire:key="missing-drawer" close="close" :label="__('Students left in :class', ['class' => $panel['class']->name])">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ $panel['part']['title'] }} · {{ $exam->name }}</p>
                <h2 class="truncate pt-1 text-xl leading-7 font-medium text-ink">{{ $panel['class']->name }} · {{ $sectionName }}</h2>
                @unless ($panel['refusal'])
                    <p class="pt-2 text-sm text-ink-soft">
                        {{ trans_choice('{0}Every student is done.|{1}1 student still has a box empty.|[2,*]:count students still have a box empty.', $panel['students']->count(), ['count' => $panel['students']->count()]) }}
                    </p>
                @endunless
            </x-slot:header>

            @if ($panel['refusal'])
                <p class="border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 text-body text-ink">{{ $panel['refusal'] }}</p>
            @elseif ($panel['students']->isEmpty())
                <p class="border-l-[3px] border-l-success bg-success-fill px-4 py-3 text-body text-ink">{{ __('Nothing is left here now.') }}</p>
            @else
                <ul class="flex flex-col divide-y divide-line-soft border-y border-line-soft">
                    @foreach ($panel['students'] as $left)
                        <li class="flex items-start gap-4 py-3" wire:key="left-{{ $left['student']->id }}">
                            <span class="t-num w-8 shrink-0 text-sm text-ink-muted">{{ $left['enrollment']->roll_no ?? '·' }}</span>
                            <span class="min-w-0 flex-1">
                                <span class="block font-medium text-ink"><x-student-link :student="$left['student']" /> <x-rte-badge :student="$left['student']" class="ml-1" /></span>
                                <span class="t-num block text-sm text-ink-muted">{{ __('Adm. no') }} {{ $left['student']->admission_no }}</span>
                                <span class="mt-2 flex flex-wrap gap-1.5">
                                    @foreach ($left['subjects'] as $i => $subjectName)
                                        <span class="border border-line bg-surface-sunk px-2 py-0.5 text-sm text-ink-soft">{{ $subjectName }}<span class="block font-mono text-sm tracking-[0.06em] text-ink-muted">{{ $left['tags'][$i] }}</span></span>
                                    @endforeach
                                </span>
                            </span>
                        </li>
                    @endforeach
                </ul>
            @endif

            <x-slot:footer>
                <x-button :href="route('exams.register', ['exam' => $examId, 'class' => $panel['class']->id, 'section' => $panel['section']?->id ?? 0, 'part' => $panel['part']['id']])" wire:navigate>
                    {{ __('Open in register') }}
                </x-button>
            </x-slot:footer>
        </x-drawer>
    @endif
</div>

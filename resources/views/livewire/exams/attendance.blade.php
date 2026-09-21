@php use Illuminate\Support\Str; @endphp
<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header
        :title="__('Exam attendance')"
        :subtitle="__('Who sat each paper, section by section, on the day. Anyone ticked absent is flagged on Marks entry.')"
    />

    @if ($exams->isEmpty())
        <div class="flex flex-col items-start gap-3 border border-dashed border-line bg-surface-raised px-5 py-10">
            <p class="text-body text-ink-muted">{{ __('Attendance is taken once an exam’s date sheet is out, and no exam this session has one yet.') }}</p>
        </div>

    {{-- ============================================================ lists --}}
    @elseif (! $sheet)
        <section class="u-hover-shadow flex flex-col gap-4 border border-line border-t-[3px] border-t-copper bg-surface-raised p-4 sm:flex-row sm:items-end sm:gap-6 sm:p-5"
            aria-label="{{ __('Which exam and day') }}">
            <div class="sm:max-w-md sm:flex-1" wire:key="exam-pick-{{ $examId }}">
                <x-form.select name="examId" :label="__('Exam')" keyed wire:model.live="examId"
                    :options="$exams->mapWithKeys(fn ($e) => [$e->id => $e->name.' — '.$e->dateLabel()])->all()" />
            </div>
            @if ($days->isNotEmpty())
                <div class="sm:w-64" wire:key="day-pick-{{ $examId }}">
                    <x-form.select name="day" :label="__('Day')" keyed wire:model.live="day"
                        :options="$days->mapWithKeys(fn ($d) => [$d => \Illuminate\Support\Carbon::parse($d)->translatedFormat('D, j M').($d === today()->toDateString() ? ' · '.__('today') : '')])->all()" />
                </div>
            @endif
        </section>

        @if ($days->isEmpty())
            <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-4 text-body text-ink-soft">{{ __('No paper in :exam has a date yet.', ['exam' => $exam?->name]) }}</p>
        @elseif ($sheets->isEmpty())
            <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-4 text-body text-ink-soft">{{ __('Nobody sits a paper that day.') }}</p>
        @else
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
                @foreach ($sheets as $s)
                    <button type="button" wire:key="att-{{ $s['key'] }}"
                        wire:click="open({{ $s['paper']->id }}, {{ $s['section']?->id ?? 0 }})"
                        @class([
                            'u-lift flex flex-col gap-2 border border-l-[3px] border-line bg-surface-raised p-4 text-left transition-colors hover:border-copper',
                            'border-l-success' => $s['taken'],
                            'border-l-line-strong' => ! $s['taken'],
                        ])>
                        <span class="flex items-start justify-between gap-3">
                            <span class="min-w-0">
                                <span class="block truncate font-medium text-ink">{{ $s['paper']->subject->name }}</span>
                                <span class="block text-sm text-ink-muted">
                                    {{ $s['class']->name }}{{ $s['section'] ? ' · '.__('Section :s', ['s' => $s['section']->name]) : '' }}
                                    · {{ trans_choice('{1}1 student|[2,*]:count students', $s['students'], ['count' => $s['students']]) }}
                                </span>
                            </span>
                            <span @class([
                                't-label shrink-0 px-2 py-0.5',
                                'bg-success-fill text-success' => $s['taken'],
                                'bg-surface-sunk text-ink-muted' => ! $s['taken'],
                            ])>{{ $s['taken'] ? __('Taken') : __('Not taken') }}</span>
                        </span>
                        @if ($s['taken'])
                            <span class="t-num text-sm {{ $s['absent'] ? 'text-warning' : 'text-ink-soft' }}">
                                {{ trans_choice('{0}Everybody present|{1}1 absent|[2,*]:count absent', $s['absent'], ['count' => $s['absent']]) }}
                            </span>
                        @endif
                    </button>
                @endforeach
            </div>
        @endif

    {{-- ========================================================== the list --}}
    @else
        <x-card :lift="false" tone="raised" accent="copper" wire:key="att-sheet-{{ $paperId }}-{{ $sectionId }}">
            {{-- The filter is Alpine's alone: hiding rows is not a fact about
                 the sheet, and a round trip for every letter typed would throw
                 away the ticks that have not been saved yet. --}}
            <div class="flex flex-col gap-5" x-data="{ find: '' }">
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div class="flex min-w-0 items-start gap-3">
                        <x-button variant="ghost" size="sm" wire:click="close" aria-label="{{ __('Back to the papers') }}">‹ <span class="hidden sm:inline">{{ __('Papers') }}</span></x-button>
                        <div class="min-w-0">
                            <h2 class="text-heading-lg leading-7 font-medium text-ink">{{ $sheet['paper']->subject->name }}</h2>
                            <p class="text-body text-ink-soft">{{ $sheet['label'] }} · {{ $sheet['paper']->exam->name }} · {{ $sheet['paper']->exam_on?->translatedFormat('D, j M') }}</p>
                        </div>
                    </div>
                    <p class="text-right text-body text-ink-soft">
                        <span class="t-num text-figure-sm leading-8 text-ink">{{ count(array_filter($absent)) }}</span> {{ __('absent') }}
                        <span class="block text-sm text-ink-muted">{{ trans_choice('{1}of 1 student|[2,*]of :count students', $sheet['rows']->count(), ['count' => $sheet['rows']->count()]) }}</span>
                    </p>
                </div>

                @if ($future)
                    <p class="border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 text-body text-warning">{{ __('This paper is sat on :date. Attendance is taken on the day.', ['date' => $sheet['paper']->exam_on->format('d/m/Y')]) }}</p>
                @elseif ($sheet['taken'])
                    <p class="text-sm text-ink-muted">{{ __('Last saved by :name on :date.', ['name' => $sheet['by'] ?? __('someone'), 'date' => $sheet['at']?->format('d/m/Y H:i')]) }}</p>
                @else
                    <p class="text-sm text-ink-muted">{{ __('Everybody is present until you tick them absent.') }}</p>
                @endif

                @if ($sheet['rows']->count() > 15)
                    <label class="flex items-center gap-3">
                        <span class="sr-only">{{ __('Find a student') }}</span>
                        <input type="search" x-model="find" class="u-input w-full sm:max-w-xs"
                            placeholder="{{ __('Find a student by name or roll number') }}" />
                        <button type="button" x-show="find !== ''" x-cloak x-on:click="find = ''"
                            class="t-label shrink-0 text-sm text-ink-muted transition-colors hover:text-copper-text">{{ __('Clear') }}</button>
                    </label>
                @endif

                <ul class="flex flex-col divide-y divide-line-soft border-y border-line-soft">
                    @foreach ($sheet['rows'] as $row)
                        @php $sid = $row['student']->id; @endphp
                        <li wire:key="att-row-{{ $sid }}"
                            x-show="find === '' || $el.dataset.find.includes(find.toLowerCase().trim())" x-cloak
                            data-find="{{ Str::lower($row['student']->fullName().' '.($row['enrollment']->roll_no ?? '')) }}"
                            @class(['flex flex-col gap-2 py-3 sm:flex-row sm:items-center sm:gap-4', 'bg-warning-fill' => $absent[$sid] ?? false])>
                            <label class="flex min-w-0 flex-1 cursor-pointer items-center gap-3 px-1">
                                <input type="checkbox" wire:model.live="absent.{{ $sid }}" class="h-5 w-5 shrink-0 accent-copper" @disabled($future)
                                    aria-label="{{ __(':name was absent', ['name' => $row['student']->fullName()]) }}" />
                                <span class="t-num w-7 shrink-0 text-sm text-ink-muted">{{ $row['enrollment']->roll_no ?? '·' }}</span>
                                <span class="min-w-0 truncate font-medium text-ink">{{ $row['student']->fullName() }}</span>
                                <span @class(['t-label ml-auto shrink-0 px-2 py-0.5 text-sm', 'bg-warning text-ink-invert' => $absent[$sid] ?? false, 'text-ink-muted' => ! ($absent[$sid] ?? false)])>
                                    {{ ($absent[$sid] ?? false) ? __('Absent') : __('Present') }}
                                </span>
                            </label>
                            @if ($absent[$sid] ?? false)
                                <input type="text" wire:model="remarks.{{ $sid }}" maxlength="120" placeholder="{{ __('Reason, if known') }}"
                                    aria-label="{{ __('Reason :name was absent', ['name' => $row['student']->fullName()]) }}"
                                    class="u-input sm:w-64" />
                            @endif
                        </li>
                    @endforeach
                </ul>

                {{-- Pinned while the list scrolls: on a hall of forty the Save
                     button was three screens below the first tick. --}}
                <div class="sticky bottom-0 z-20 -mx-1 flex flex-wrap items-center justify-between gap-x-4 gap-y-2 border border-line bg-surface-raised px-3 py-2 sm:mx-0 sm:px-5 sm:py-3"
                    style="padding-bottom: max(0.5rem, env(safe-area-inset-bottom));">
                    <p class="t-num text-sm text-ink-soft">
                        <span class="font-medium {{ count(array_filter($absent)) ? 'text-warning' : 'text-success' }}">{{ count(array_filter($absent)) }}</span>
                        {{ __('absent') }}
                        <span class="text-ink-muted">· {{ trans_choice('{1}1 on the list|[2,*]:count on the list', $sheet['rows']->count(), ['count' => $sheet['rows']->count()]) }}</span>
                    </p>
                    <span class="flex flex-wrap items-center gap-2">
                        <x-button variant="ghost" size="sm" wire:click="close">{{ __('Cancel') }}</x-button>
                        <x-button size="sm" wire:click="save" wire:loading.attr="disabled" wire:target="save" :disabled="$future">{{ __('Save attendance') }}</x-button>
                    </span>
                </div>
            </div>
        </x-card>
    @endif
</div>

{{--
 | Marks register -> Log: who typed what.
 |
 | Filters first (exam; class, then its section, part and subject), then one
 | of two tables: Entries - every box that holds a value, who entered it and
 | when - or Changes, the change log across the lists. Nothing here changes
 | data. The name leads each row (pinned on a tablet, the card's heading on a
 | phone), so the roll and admission numbers follow it.
--}}
@php
    $isChanges = $view === 'changes';
    $listActions = [
        \App\Models\ExamMarkChange::SUBMITTED,
        \App\Models\ExamMarkChange::REOPENED,
        \App\Models\ExamMarkChange::CLOSED,
        \App\Models\ExamMarkChange::OPENED,
    ];
@endphp

<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header
        :title="__('Marks register')"
        :subtitle="__('Every mark and grade entered for an exam — who typed it and when — and every change made after.')"
    />
    <x-exams.register-tabs tab="log" :query="['exam' => $examId]" />

    @if ($exams->isEmpty())
        <div class="flex flex-col items-start gap-3 border border-dashed border-line bg-surface-raised px-5 py-10">
            <p class="text-body text-ink-muted">{{ __('Marks are entered once an exam has its subjects, and no exam this session is open for marks yet.') }}</p>
            @can('exams.setup')
                <x-button size="sm" :href="route('exams.index')" wire:navigate>{{ __('Go to Exams') }}</x-button>
            @endcan
        </div>
    @else
        {{-- ------------------------------------------------------ filters --}}
        <section class="u-hover-shadow flex flex-col gap-4 border border-line border-t-[3px] border-t-copper bg-surface-raised p-4 sm:p-5"
            aria-label="{{ __('Filters') }}">
            {{-- One row at 1024+: the exam, then the four that narrow it. --}}
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-6 lg:items-end">
                <div class="sm:col-span-2" wire:key="exam-pick-{{ $examId }}">
                    <x-form.select name="examId" :label="__('Exam')" keyed wire:model.live="examId"
                        :options="$exams->mapWithKeys(fn ($e) => [$e->id => $e->name.' — '.$e->dateLabel()])->all()" />
                </div>
                <div wire:key="class-filter-{{ $examId }}">
                    <x-form.select name="classId" :label="__('Class')" keyed wire:model.live="classId" :placeholder="__('All classes')"
                        :options="$classOptions" />
                </div>
                <div wire:key="section-filter-{{ $examId }}-{{ $classId }}">
                    <x-form.select name="sectionId" :label="__('Section')" keyed wire:model.live="sectionId"
                        :placeholder="$classId ? __('All sections') : __('Pick a class first')" :disabled="! $classId"
                        :options="$sectionOptions" />
                </div>
                <div wire:key="part-filter-{{ $examId }}-{{ $classId }}">
                    <x-form.select name="partId" :label="__('Part')" keyed wire:model.live="partId"
                        :placeholder="$classId ? __('All parts') : __('Pick a class first')" :disabled="! $classId"
                        :options="$partOptions" />
                </div>
                <div wire:key="subject-filter-{{ $examId }}-{{ $classId }}">
                    <x-form.select name="subjectId" :label="__('Subject')" keyed wire:model.live="subjectId"
                        :placeholder="$classId ? __('All subjects') : __('Pick a class first')" :disabled="! $classId"
                        :options="$subjectOptions" />
                </div>
            </div>

            <div class="flex flex-col gap-3 border-t border-line-soft pt-4 sm:flex-row sm:items-center sm:justify-between">
                <div class="flex border border-line self-start" role="group" aria-label="{{ __('What to show') }}">
                    @foreach (['entries' => __('Entries'), 'changes' => __('Changes')] as $value => $text)
                        <button type="button" wire:click="$set('view', '{{ $value }}')" aria-pressed="{{ $view === $value ? 'true' : 'false' }}"
                            @class([
                                't-label px-4 py-2 transition-colors',
                                'bg-copper text-ink-invert' => $view === $value,
                                'bg-surface-raised text-ink-soft hover:text-ink' => $view !== $value,
                            ])>{{ $text }}</button>
                    @endforeach
                </div>

                <div class="flex items-center gap-4">
                    @if ($page)
                        <p class="t-overline text-ink-muted" wire:loading.remove wire:target="examId,classId,sectionId,partId,subjectId,view,clearFilters">
                            @if ($isChanges)
                                {{ trans_choice('{0}No changes|{1}1 change|[2,*]:count changes', $page->total(), ['count' => number_format($page->total())]) }}
                            @else
                                {{ trans_choice('{0}No entries|{1}1 entry|[2,*]:count entries', $page->total(), ['count' => number_format($page->total())]) }}
                            @endif
                        </p>
                        <p class="t-overline text-ink-muted" wire:loading wire:target="examId,classId,sectionId,partId,subjectId,view,clearFilters">{{ __('Searching…') }}</p>
                    @endif
                    @if ($filtered)
                        <button type="button" wire:click="clearFilters"
                            class="t-label text-sm text-ink-muted transition-colors hover:text-copper">{{ __('Clear') }}</button>
                    @endif
                </div>
            </div>
        </section>

        {{-- -------------------------------------------------------- the log --}}
        @if (! $page || $page->isEmpty())
            <div class="flex flex-col items-start gap-2 border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-5">
                @if ($filtered)
                    <p class="text-body text-ink-soft">{{ __('Nothing matches these filters.') }}</p>
                    <button type="button" wire:click="clearFilters" class="t-label text-copper-text">{{ __('Clear the filters') }}</button>
                @elseif ($isChanges)
                    <p class="text-body text-ink-soft">{{ __('No mark in :exam has been changed yet.', ['exam' => $exam?->name]) }}</p>
                    <p class="text-sm text-ink-muted">{{ __('A mark changed or cleared after it was first typed shows here, and so does every list submitted or reopened.') }}</p>
                @else
                    <p class="text-body text-ink-soft">{{ __('Nothing has been entered for :exam yet.', ['exam' => $exam?->name]) }}</p>
                    <p class="text-sm text-ink-muted">{{ __('Marks typed on Marks entry or in the register show here, newest first.') }}</p>
                @endif
            </div>
        @else
            <x-card tone="raised" accent="copper" :lift="false" wire:key="log-{{ $view }}">
                <div @class(['overflow-x-auto md:-mx-6 md:-mt-6', 'md:-mb-6' => ! $page->hasPages()])>
                    @if ($isChanges)
                        <table class="w-full min-w-[48rem] border-collapse text-body" data-stack data-pin="1">
                            <thead>
                                <tr class="bg-surface-sunk text-left">
                                    <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('When') }}</th>
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Who') }}</th>
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Class / Section') }}</th>
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Subject') }}</th>
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Student') }}</th>
                                    <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('What') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($page as $change)
                                    @php $isList = in_array($change->action, $listActions, true); @endphp
                                    <tr wire:key="change-{{ $change->id }}" class="u-row border-b border-line-soft last:border-0">
                                        <td class="t-num px-6 py-3 whitespace-nowrap text-ink-soft" data-label="{{ __('When') }}">{{ $change->created_at?->format('d/m/Y H:i') }}</td>
                                        <td class="px-4 py-3 text-ink" data-label="{{ __('Who') }}">{{ $change->user?->name ?? __('someone') }}</td>
                                        <td class="px-4 py-3 whitespace-nowrap text-ink" data-label="{{ __('Class / Section') }}">{{ $change->class_label }}</td>
                                        <td class="px-4 py-3 text-ink" data-label="{{ __('Subject') }}">{{ $change->subject_name }}<span class="block font-mono text-sm tracking-[0.06em] text-ink-muted">{{ $change->subject_tag }}</span></td>
                                        <td class="px-4 py-3 text-ink" data-label="{{ __('Student') }}">{{ $change->student?->fullName() }}</td>
                                        <td class="px-6 py-3" data-cell="identity">
                                            <span @class(['text-ink', 'font-medium text-copper-text' => $isList])>{{ $change->description() }}</span>
                                            @if ($change->note)
                                                <span class="block text-sm text-ink-soft">“{{ $change->note }}”</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @else
                        <table class="w-full min-w-[48rem] border-collapse text-body" data-stack data-pin="1">
                            <thead>
                                <tr class="bg-surface-sunk text-left">
                                    <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Name') }}</th>
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Roll no') }}</th>
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Adm no') }}</th>
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Class / Section') }}</th>
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Subject') }}</th>
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Part') }}</th>
                                    <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Marks') }}</th>
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Last typed by') }}</th>
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Entered at') }}</th>
                                    <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Last changed') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($page as $i => $entry)
                                    <tr wire:key="entry-{{ $page->currentPage() }}-{{ $i }}" class="u-row border-b border-line-soft last:border-0">
                                        <td class="px-6 py-3 font-medium text-ink" data-cell="identity">{{ $entry['student']?->fullName() ?? '—' }} <x-rte-badge :student="$entry['student']" class="ml-1" /></td>
                                        <td class="t-num px-4 py-3 text-ink-soft" data-label="{{ __('Roll no') }}">{{ $entry['roll'] }}</td>
                                        <td class="t-num px-4 py-3 whitespace-nowrap text-ink-soft" data-label="{{ __('Adm no') }}">{{ $entry['student']?->admission_no }}</td>
                                        <td class="px-4 py-3 whitespace-nowrap text-ink" data-label="{{ __('Class / Section') }}">{{ $entry['class'] }}</td>
                                        <td class="px-4 py-3 text-ink" data-label="{{ __('Subject') }}">{{ $entry['subject'] }}<span class="block font-mono text-sm tracking-[0.06em] text-ink-muted">{{ $entry['subject_tag'] }}</span></td>
                                        <td class="px-4 py-3 text-ink-soft" data-label="{{ __('Part') }}">{{ $entry['part'] }}</td>
                                        <td class="t-num px-4 py-3 text-right font-medium text-ink" data-label="{{ __('Marks') }}">{{ $entry['value'] }}</td>
                                        <td class="px-4 py-3 text-ink-soft" data-label="{{ __('Last typed by') }}">{{ $entry['by'] ?? '—' }}</td>
                                        <td class="t-num px-4 py-3 whitespace-nowrap text-ink-soft" data-label="{{ __('Entered at') }}">{{ $entry['entered_at']?->format('d/m/Y H:i') }}</td>
                                        <td class="t-num px-6 py-3 whitespace-nowrap text-ink-soft" data-label="{{ __('Last changed') }}">{{ $entry['changed_at']?->format('d/m/Y H:i') }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                </div>

                @if ($page->hasPages())
                    <div class="mt-6 border-t border-line-soft pt-5">{{ $page->links() }}</div>
                @endif
            </x-card>
        @endif
    @endif
</div>

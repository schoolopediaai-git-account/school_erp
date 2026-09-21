<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header
        :title="__('Exam subjects')"
        :subtitle="__('Pick an exam and a class, then set each paper: whether the subject is in the exam, any marks of its own, and when it is sat. Only subjects ticked for Exams on Subjects are listed. Each row saves itself.')"
    >
        <x-slot:actions>
            @can('exams.marks')
                <x-button variant="ghost" :href="route('exams.marks', ['exam' => $examId])" wire:navigate>{{ __('Marks distribution') }}</x-button>
            @endcan
            <x-button variant="ghost" :href="route('exams.index')" wire:navigate>{{ __('Exams') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    @if ($exams->isEmpty())
        <div class="flex flex-col items-start gap-3 border border-dashed border-line bg-surface-raised px-5 py-10">
            <p class="text-body text-ink-muted">{{ __('No exams this session yet. Add one on Exams, then set its papers here.') }}</p>
            <x-button size="sm" :href="route('exams.index')" wire:navigate>{{ __('Go to Exams') }}</x-button>
        </div>
    @else
        {{-- Which exam, which class. Each class carries how far along it is. --}}
        <section class="u-hover-shadow flex flex-col gap-4 border border-line border-t-[3px] border-t-copper bg-surface-raised p-4 sm:flex-row sm:items-end sm:gap-5 sm:p-5"
            aria-label="{{ __('Which exam and class') }}">
            <div class="sm:max-w-sm sm:flex-1" wire:key="exam-pick-{{ $examId }}">
                <x-form.select name="examId" :label="__('Exam')" keyed wire:model.live="examId"
                    :options="$exams->mapWithKeys(fn ($e) => [$e->id => $e->name.' — '.$e->dateLabel().($e->isPublished() ? ' · '.__('date sheet out') : '')])->all()" />
            </div>

            <div class="sm:max-w-sm sm:flex-1" wire:key="class-pick-{{ $examId }}-{{ $classId }}">
                <x-form.select name="classId" :label="__('Class')" keyed wire:model.live="classId"
                    :options="$overview->mapWithKeys(fn ($o) => [$o['class']->id => $o['class']->name.' — '.__(':papers of :subjects set · :dated dated', ['papers' => $o['papers'], 'subjects' => $o['subjects'], 'dated' => $o['dated']])])->all()" />
            </div>

            @if ($exam)
                <p class="flex flex-wrap items-center gap-2 sm:pb-3">
                    <span @class([
                        't-overline px-1.5 py-0.5',
                        'bg-success-fill text-success' => $exam->isPublished(),
                        'bg-warning-fill text-warning' => ! $exam->isPublished(),
                    ])>{{ $exam->statusLabel() }}</span>
                    <span class="t-num text-sm text-ink-muted">{{ $exam->dateLabel() }}</span>
                </p>
            @endif
        </section>

        @if ($exam?->isPublished())
            <p class="border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 text-body text-ink-soft">
                {{ __('This date sheet is out. Teachers see a change the moment its row saves.') }}
            </p>
        @endif

        @if ($class && $rows->isEmpty())
            <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-6">
                <p class="text-body text-ink-soft">
                    {{ __('No subject in :class is ticked for Exams. Tick “Exams and marks entry” on a subject, and make sure the class runs it.', ['class' => $class->name]) }}
                </p>
                <a href="{{ route('settings.subjects') }}" wire:navigate class="t-label text-copper-text underline underline-offset-4">{{ __('Go to Subjects') }}</a>
            </div>
        @elseif ($class)
            {{-- Every section is a white card with a coloured top rule (x-card
                 tone="raised"): the explanation, the copy row and the papers
                 table are one card, the table running to its edges. --}}
            <x-card :lift="false" :title="$class->name" tone="raised" accent="copper">
            @if ($parts->isEmpty())
                <div class="mb-4 flex flex-col items-start gap-3 border-l-[3px] border-l-warning bg-warning-fill px-5 py-4">
                    <p class="text-body text-ink-soft">
                        {{ __(':class has no marks distribution for :exam yet, so there are no marks to set here. Subjects and dates can still go in.', ['class' => $class->name, 'exam' => $exam->name]) }}
                    </p>
                    @can('exams.marks')
                        <a href="{{ route('exams.marks', ['exam' => $exam->id]) }}" wire:navigate class="t-label text-copper-text underline underline-offset-4">{{ __('Set the marks distribution') }}</a>
                    @endcan
                </div>
            @else
                <p class="-mt-2 mb-3 text-sm leading-6 text-ink-muted">
                    {{ __(':class is marked out of :total — :parts. Leave a box blank to mark a subject the same way; type a number where it differs, 0 where it has no such part.', [
                        'class' => $class->name,
                        'total' => $parts->sum('marks'),
                        'parts' => $parts->map(fn ($p) => $p->title.' '.$p->marks)->join(' + '),
                    ]) }}
                </p>
            @endif

            <div class="mb-6 flex flex-col gap-3">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <p class="text-sm text-ink-muted">
                        {{ trans_choice('{0}None of the :total subjects of :class is in this exam yet — tick the ones that are.|{1}1 of :total subjects is in the exam for :class.|[2,*]:count of :total subjects are in the exam for :class.', count($papers), ['count' => count($papers), 'total' => $rows->count(), 'class' => $class->name]) }}
                    </p>
                    @if (count($papers) && $overview->count() > 1)
                        <x-button size="sm" variant="ghost" wire:click="$toggle('copyOpen')" :active="$copyOpen">{{ __('Copy to other classes') }}</x-button>
                    @endif
                </div>

                @if ($copyOpen)
                    <div class="flex flex-col gap-4 border-l-[3px] border-l-copper bg-surface-sunk p-4 sm:p-5">
                        <p class="t-overline text-ink">{{ __('Copy :class’s papers to', ['class' => $class->name]) }}</p>
                        <div class="grid grid-cols-2 gap-x-4 gap-y-2 sm:grid-cols-4 xl:grid-cols-6">
                            @foreach ($overview->reject(fn ($o) => $o['class']->id === $class->id) as $o)
                                <label class="flex cursor-pointer items-center gap-2 text-body text-ink">
                                    <input type="checkbox" value="{{ $o['class']->id }}" wire:model="copyTo" class="h-4 w-4 shrink-0 accent-copper" />
                                    {{ $o['class']->name }}
                                </label>
                            @endforeach
                        </div>
                        <x-form.checkbox name="copySchedule" wire:model="copySchedule" :label="__('Dates and times too')"
                            :helper="__('Otherwise only the subjects and their own marks go across. A date that clashes in a class is left for that class to set.')" />
                        <div class="flex flex-wrap gap-3">
                            <x-button size="sm" wire:click="copy" wire:loading.attr="disabled">{{ __('Copy') }}</x-button>
                            <x-button size="sm" variant="ghost" wire:click="$set('copyOpen', false)">{{ __('Cancel') }}</x-button>
                        </div>
                    </div>
                @endif
            </div>

            @php
                $markColumns = max(1, $parts->count());
                $sat = $parts->contains(fn ($p) => $p->isSat());
            @endphp

            {{-- A row a paper. On a phone each row is a card (data-stack); on a
                 tablet the subject stays pinned while the boxes scroll. --}}
            <div class="-mx-6 -mb-6 overflow-x-auto" wire:key="papers-{{ $examId }}-{{ $classId }}-{{ $version }}">
                <table class="w-full border-collapse text-body md:min-w-[var(--grid-min)]" style="--grid-min: {{ 38 + $markColumns * 6 }}rem" data-stack data-pin="1">
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Subject') }}</th>
                            <th class="t-overline px-3 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('In exam') }}</th>
                            @forelse ($parts as $part)
                                <th class="px-3 py-3 align-bottom font-medium text-ink-muted">
                                    <span class="t-overline block">{{ $part->title }}</span>
                                    <span class="t-num block text-sm">{{ __('of :n', ['n' => $part->marks]) }}</span>
                                </th>
                            @empty
                                <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Marks') }}</th>
                            @endforelse
                            <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Total') }}</th>
                            <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Date') }}</th>
                            <th class="t-overline py-3 pr-6 pl-3 font-medium text-ink-muted">{{ __('Time') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            @php
                                $subject = $row['subject'];
                                $id = $subject->id;
                                $in = array_key_exists($id, $papers);
                                $box = $papers[$id] ?? [];
                                $total = $parts->sum(fn ($p) => ($box['marks'][$p->id] ?? '') !== '' ? (int) $box['marks'][$p->id] : $p->marks);
                                $pass = ($subject->passMark() !== null && $total > 0) ? (int) ceil($total * $subject->passMark() / 100) : null;
                                $problem = $errors->first("papers.{$id}.*");
                            @endphp

                            <tr wire:key="paper-{{ $id }}"
                                @class(['u-row border-b border-line-soft last:border-0', 'bg-surface-sunk/60' => ! $in])
                                @if ($in) x-on:input.debounce.800ms="$wire.savePaper({{ $id }})" @endif>
                                <td class="px-6 py-3 align-top" data-cell="identity">
                                    <span @class(['block font-medium', 'text-ink' => $in, 'text-ink-muted' => ! $in])>{{ $subject->name }}</span>
                                    <span class="block font-mono text-sm tracking-[0.06em] text-ink-muted">
                                        {{ $subject->code }} · {{ $subject->resultLabel() }}@if ($subject->pivot?->is_optional) · {{ __('Optional') }}@endif
                                    </span>
                                    @if ($problem)
                                        <span class="mt-1 block max-w-[16rem] text-sm leading-5 text-error" role="alert">{{ $problem }}</span>
                                    @elseif (isset($saved[$id]))
                                        <span class="mt-1 block text-sm text-success">{{ __('Saved :time', ['time' => $saved[$id]]) }}</span>
                                    @endif
                                </td>

                                <td class="px-3 py-3 align-top" data-label="{{ __('In exam') }}">
                                    {{-- Its own request, and kept from starting a row save. --}}
                                    <input type="checkbox" class="mt-1 h-5 w-5 accent-copper" @checked($in)
                                        wire:click="toggle({{ $id }})" x-on:input.stop
                                        aria-label="{{ __(':subject is in this exam', ['subject' => $subject->name]) }}" />
                                </td>

                                @if (! $in)
                                    <td colspan="{{ $markColumns + 3 }}" class="py-3 pr-6 pl-3 align-top text-sm text-ink-muted" data-label="{{ __('Paper') }}">{{ __('Not in this exam') }}</td>
                                @else
                                    @if ($subject->isGraded())
                                        <td colspan="{{ $markColumns + 1 }}" class="px-3 py-3 align-top text-sm text-ink-muted" data-label="{{ __('Marks') }}">{{ __('Graded — no marks') }}</td>
                                    @else
                                        @forelse ($parts as $part)
                                            <td class="px-3 py-3 align-top" data-label="{{ $part->title }}">
                                                <input type="number" min="0" max="999" inputmode="numeric"
                                                    wire:model="papers.{{ $id }}.marks.{{ $part->id }}"
                                                    placeholder="{{ $part->marks }}"
                                                    aria-label="{{ __(':part for :subject — blank for :marks', ['part' => $part->title, 'subject' => $subject->name, 'marks' => $part->marks]) }}"
                                                    @class([
                                                        'u-input w-20 py-1.5 text-body placeholder:text-line-strong',
                                                        'border-error' => $errors->has("papers.{$id}.marks.{$part->id}"),
                                                        'border-copper' => ($box['marks'][$part->id] ?? '') !== '',
                                                    ]) />
                                            </td>
                                        @empty
                                            <td class="px-3 py-3 align-top text-ink-muted" data-label="{{ __('Marks') }}">—</td>
                                        @endforelse

                                        <td class="t-num px-3 py-3 align-top text-sm whitespace-nowrap" data-label="{{ __('Total') }}">
                                            <span class="block text-ink">{{ $total ?: '—' }}</span>
                                            <span class="block text-ink-muted">{{ $pass !== null ? __('pass :n', ['n' => $pass]) : __('no pass mark') }}</span>
                                        </td>
                                    @endif

                                    <td class="px-3 py-3 align-top [&_label]:sr-only" data-label="{{ __('Date') }}">
                                        <div class="w-36">
                                            <x-form.date
                                                :name="'papers.'.$id.'.exam_on'"
                                                :label="__('Date of :subject', ['subject' => $subject->name])"
                                                :value="$box['exam_on'] ?? ''"
                                                :min="$exam->starts_on->toDateString()"
                                                :max="$exam->ends_on->toDateString()"
                                                :closed="$holidays"
                                                closed-sundays
                                                wire:model="papers.{{ $id }}.exam_on"
                                            />
                                        </div>
                                        @if ($parts->isNotEmpty() && ! $sat)
                                            <span class="mt-1 block text-sm text-ink-muted">{{ __('Optional — nothing is sat') }}</span>
                                        @endif
                                    </td>

                                    <td class="py-3 pr-6 pl-3 align-top" data-label="{{ __('Time') }}">
                                        <span class="flex items-center gap-1.5">
                                            <input type="time" wire:model="papers.{{ $id }}.starts_at"
                                                aria-label="{{ __(':subject starts at', ['subject' => $subject->name]) }}"
                                                @class(['u-input w-[6.5rem] py-1.5 text-body', 'border-error' => $errors->has("papers.{$id}.starts_at")]) />
                                            <span class="text-ink-muted" aria-hidden="true">–</span>
                                            <input type="time" wire:model="papers.{{ $id }}.ends_at"
                                                aria-label="{{ __(':subject ends at', ['subject' => $subject->name]) }}"
                                                @class(['u-input w-[6.5rem] py-1.5 text-body', 'border-error' => $errors->has("papers.{$id}.ends_at")]) />
                                        </span>
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            </x-card>
        @endif
    @endif
</div>

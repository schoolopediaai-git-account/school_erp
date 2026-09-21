@php use Illuminate\Support\Facades\Gate; @endphp
<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header
        :title="__('Exams')"
        :subtitle="__('The exams this session holds and the classes that sit each one. Set every paper’s marks and date on Exam subjects, then put the date sheet out.')"
    >
        <x-slot:actions>
            @can('exams.marks')
                <x-button variant="ghost" :href="route('exams.marks')" wire:navigate>{{ __('Marks distribution') }}</x-button>
            @endcan
            <x-button variant="ghost" :href="route('exams.subjects')" wire:navigate>{{ __('Exam subjects') }}</x-button>
            <x-button wire:click="compose" :active="$editingId === 0">{{ __('Add exam') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    <div class="grid grid-cols-1 gap-6 sm:grid-cols-2 xl:grid-cols-4">
        <x-stat
            class="u-lift u-art u-sheen u-sheen-bright" accent="copper" icon="exams" :index="0"
            :label="__('Exams this session')"
            :value="$summary['exams']"
            :meta="__('Unit tests, periodic tests, term exams')"
        />
        <x-stat
            class="u-lift u-art u-sheen u-sheen-bright" accent="amber" icon="check" :index="1"
            :label="__('Date sheets out')"
            :value="$summary['published']"
            :meta="$summary['exams'] - $summary['published']
                ? trans_choice('{1}1 still in draft|[2,*]:count still in draft', $summary['exams'] - $summary['published'], ['count' => $summary['exams'] - $summary['published']])
                : __('Nothing in draft')"
        />
        <x-stat
            class="u-lift u-art u-sheen u-sheen-bright" accent="stone" icon="sessions" :index="2"
            :label="__('Next exam')"
            :value="$summary['next']?->starts_on->translatedFormat('j M') ?? '—'"
            :meta="$summary['next']?->name ?? __('Nothing coming up')"
        />
        <x-stat
            class="u-lift u-art u-sheen u-sheen-bright" accent="ink" icon="attendance" :index="3"
            :label="__('Papers still to date')"
            :value="$summary['undated']"
            :meta="$summary['undated'] ? __('Needed before publishing') : __('Every paper has its day')"
            :status="$summary['undated'] ? 'warn' : null"
        />
    </div>

    @if ($editingId !== null)
        {{-- The form is its own amber card, like every side form. --}}
        <x-card :lift="false" wire:key="exam-form-{{ $editingId }}" :title="$editingId ? __('Change this exam') : __('Add an exam')" tone="raised" accent="amber">
            <div class="flex flex-col gap-5">

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                    <x-form.field name="form.name" wire:model="form.name" :label="__('Name')" :helper="__('Half Yearly, Periodic Test 1')" required />
                    <x-form.field name="form.code" wire:model="form.code" :label="__('Short code')" :helper="__('Optional — made from the name')" />
                    <x-form.select name="form.kind_code" wire:model="form.kind_code" :label="__('Kind')" keyed :options="$kinds" required />
                    <x-form.select name="form.term_code" wire:model="form.term_code" :label="__('Term')" keyed :placeholder="__('No term')"
                        :options="$terms" />
                    <x-form.date name="form.starts_on" wire:model="form.starts_on" :label="__('Starts on')" :value="$form['starts_on'] ?? ''" range="session" required />
                    <x-form.date name="form.ends_on" wire:model="form.ends_on" :label="__('Ends on')" :value="$form['ends_on'] ?? ''" range="session" :min="($form['starts_on'] ?? '') ?: null" required />
                    <div class="sm:col-span-2">
                        <x-form.field name="form.note" wire:model="form.note" :label="__('Note')" :helper="__('For the office — not printed anywhere')" />
                    </div>
                </div>

                <div class="flex flex-col gap-3 border-t border-line-soft pt-5" role="group" aria-labelledby="exam-classes-label">
                    <div class="flex flex-wrap items-baseline justify-between gap-3">
                        <p id="exam-classes-label" class="t-overline text-ink-muted">{{ __('Classes that sit it') }} <span class="text-error" aria-hidden="true">*</span></p>
                        <span class="flex gap-4">
                            <button type="button" wire:click="allClasses(true)" class="t-label text-copper-text transition-colors hover:text-copper">{{ __('All') }}</button>
                            <button type="button" wire:click="allClasses(false)" class="t-label text-ink-muted transition-colors hover:text-ink">{{ __('None') }}</button>
                        </span>
                    </div>
                    <div class="grid grid-cols-2 gap-x-4 gap-y-2 sm:grid-cols-4 xl:grid-cols-6">
                        @foreach ($classes as $schoolClass)
                            <label class="flex cursor-pointer items-center gap-2 text-body text-ink">
                                <input type="checkbox" value="{{ $schoolClass->id }}" wire:model="form.classes" class="h-4 w-4 shrink-0 accent-copper" />
                                {{ $schoolClass->name }}
                            </label>
                        @endforeach
                    </div>
                    @error('form.classes')
                        <p class="font-mono text-sm tracking-[0.06em] text-error">{{ $message }}</p>
                    @enderror
                </div>

                <div class="flex flex-wrap gap-3">
                    <x-button wire:click="save" wire:loading.attr="disabled">{{ $editingId ? __('Save') : __('Add exam') }}</x-button>
                    <x-button variant="ghost" wire:click="close">{{ __('Cancel') }}</x-button>
                </div>
            </div>
        </x-card>
    @endif

    {{-- One dashboard card an exam (x-card raised + u-lift, like the
         dashboard's panels): status up top, the three numbers, how far the
         dating has got, each class, then what can be done with it. Copper
         rule once the date sheet is out, amber while it is a draft. --}}
    {{-- items-start: each card is as tall as its own content, so the footer
         strip is always the card's bottom edge, never floating above white. --}}
    <div class="grid grid-cols-1 gap-6 xl:grid-cols-2 xl:items-start">
        @forelse ($exams as $exam)
            @php
                $rows = $progress[$exam->id];
                $papers = $rows->sum('papers');
                $dated = $rows->sum('dated');
                $percent = $papers ? (int) round($dated / $papers * 100) : 0;
            @endphp

            <x-card wire:key="exam-{{ $exam->id }}" :title="$exam->name" tone="raised"
                :accent="$exam->isPublished() ? 'copper' : 'amber'" class="u-lift">
                <x-slot:action>
                    <span @class([
                        't-label px-2 py-1',
                        'bg-success-fill text-success' => $exam->isPublished(),
                        'bg-warning-fill text-warning' => ! $exam->isPublished(),
                    ])>{{ $exam->statusLabel() }}</span>
                </x-slot:action>

                <div class="flex flex-col gap-5">
                    <div class="-mt-2 flex flex-wrap items-center gap-x-3 gap-y-2">
                        <p class="t-num text-body font-medium text-copper-text">{{ $exam->dateLabel() }}</p>
                        <span class="t-num text-sm text-ink-muted">{{ $exam->code }}</span>
                        <span class="flex flex-wrap gap-2 sm:ml-auto">
                            <span class="t-label bg-surface-sunk px-2 py-1 text-ink-soft">{{ $exam->kindLabel() }}</span>
                            @if ($exam->termLabel())
                                <span class="t-label bg-surface-sunk px-2 py-1 text-ink-soft">{{ $exam->termLabel() }}</span>
                            @endif
                        </span>
                    </div>

                    {{-- The three numbers, set out the way the dashboard sets out figures. --}}
                    <dl class="grid grid-cols-3 border-y border-line-soft py-4">
                        @foreach ([
                            [__('Papers set'), $papers],
                            [__('Classes'), $rows->count()],
                            [__('Dated'), $dated.'/'.$papers],
                        ] as [$figureLabel, $figure])
                            <div @class(['flex min-w-0 flex-col gap-2', 'border-l border-line-soft pl-4 sm:pl-6' => ! $loop->first])>
                                <dt class="t-overline truncate text-ink-muted">{{ $figureLabel }}</dt>
                                <dd class="t-num text-figure-sm leading-none font-medium text-ink">{{ $figure }}</dd>
                            </div>
                        @endforeach
                    </dl>

                    <div class="flex flex-col gap-2">
                        <div class="flex items-baseline justify-between gap-3">
                            <p class="text-sm text-ink-muted">
                                {{ trans_choice('{0}No papers set yet|{1}1 paper set|[2,*]:count papers set', $papers, ['count' => $papers]) }}
                                · {{ __(':dated dated', ['dated' => $dated]) }}
                            </p>
                            <p class="t-num text-sm font-medium text-ink">{{ $percent }}%</p>
                        </div>
                        <div class="h-2 w-full bg-surface-sunk" role="img"
                            aria-label="{{ __(':percent% of papers dated', ['percent' => $percent]) }}">
                            <div class="u-grow-x h-full bg-copper" style="width: {{ $percent }}%; --i: {{ $loop->index }}"></div>
                        </div>
                    </div>

                    {{-- Each class opens straight onto its papers. Green once every
                         paper it has is dated. --}}
                    <div class="flex flex-col gap-2">
                        <p class="t-overline text-ink-muted">{{ __('By class') }}</p>
                        <div class="flex flex-wrap gap-2">
                            @foreach ($rows as $row)
                                @php $ready = $row['papers'] > 0 && $row['dated'] === $row['papers']; @endphp
                                <a href="{{ route('exams.subjects', ['exam' => $exam->id, 'class' => $row['class']->id]) }}" wire:navigate
                                    @class([
                                        't-num border px-2.5 py-1 text-sm transition-colors hover:border-copper hover:text-copper-text',
                                        'border-success bg-success-fill text-success' => $ready,
                                        'border-line bg-surface-alt text-ink-soft' => ! $ready,
                                    ])
                                    title="{{ __(':class — :papers of :subjects subjects set, :dated dated', ['class' => $row['class']->name, 'papers' => $row['papers'], 'subjects' => $row['subjects'], 'dated' => $row['dated']]) }}">
                                    {{ $row['class']->code }} <span class="text-ink-muted">{{ $row['papers'] }}/{{ $row['subjects'] }}</span>
                                </a>
                            @endforeach
                        </div>
                    </div>

                    @if ($exam->note)
                        <p class="border-l-[3px] border-l-amber bg-surface-alt px-4 py-3 text-sm text-ink-soft">{{ $exam->note }}</p>
                    @endif
                </div>

                {{-- What can be done with it, on the card's footer strip: the
                     one step this exam is actually on, then everything else
                     behind a menu. Six wrapped buttons was three rows at 360. --}}
                <div class="-mx-6 mt-6 -mb-6 flex flex-wrap items-center gap-2 border-t border-line-soft bg-surface-alt px-6 py-4">
                    @if ($exam->isPublished())
                        @can('exam.marks.enter')
                            <x-button size="sm" :href="route('exams.entry', ['exam' => $exam->id])" wire:navigate>{{ __('Enter marks') }}</x-button>
                        @endcan
                        <x-button size="sm" variant="ghost" :href="route('exams.subjects', ['exam' => $exam->id])" wire:navigate>{{ __('Papers') }}</x-button>
                    @else
                        <x-button size="sm" :href="route('exams.subjects', ['exam' => $exam->id])" wire:navigate>{{ __('Set papers') }}</x-button>
                        <x-button size="sm" variant="ghost" wire:click="publish({{ $exam->id }})">{{ __('Put the date sheet out') }}</x-button>
                    @endif

                    <span class="ml-auto">
                        {{-- Everything the exam leads to, in the order the term
                             runs: the marks split, the hall, the day, the result. --}}
                        <x-row-actions :label="__('More')" :actions="[
                            Gate::allows('exams.marks') ? ['label' => __('Marks distribution'), 'href' => route('exams.marks', ['exam' => $exam->id])] : null,
                            Gate::allows('exams.seating') && $exam->isPublished() ? ['label' => __('Seat plan'), 'href' => route('exams.seating', ['exam' => $exam->id])] : null,
                            Gate::allows('exams.attendance') && $exam->isPublished() ? ['label' => __('Exam attendance'), 'href' => route('exams.attendance', ['exam' => $exam->id])] : null,
                            Gate::allows('exams.results') ? ['label' => __('Results'), 'href' => route('exams.results')] : null,
                            ['label' => __('Change'), 'click' => 'edit('.$exam->id.')', 'active' => $editingId === $exam->id],
                            $exam->isPublished()
                                ? ['label' => __('Back to draft'), 'click' => 'unpublish('.$exam->id.')',
                                   'confirm' => __('Take the date sheet back to draft? Teachers stop seeing it until it goes out again.')]
                                : ['label' => __('Remove'), 'click' => 'delete('.$exam->id.')', 'danger' => true,
                                   'confirm' => __('Remove :exam and every paper set for it?', ['exam' => $exam->name])],
                        ]" />
                    </span>
                </div>
            </x-card>
        @empty
            <div class="flex flex-col items-start gap-3 border border-dashed border-line bg-surface-raised px-5 py-10 xl:col-span-2">
                <p class="text-body text-ink-muted">{{ __('No exams this session yet. Add the first one — Periodic Test 1, say.') }}</p>
                <x-button size="sm" wire:click="compose">{{ __('Add exam') }}</x-button>
            </div>
        @endforelse
    </div>
</div>

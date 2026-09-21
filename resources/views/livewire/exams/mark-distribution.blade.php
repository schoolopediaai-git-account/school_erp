@php
    // Part colours in a fixed order - the part's name always sits beside its
    // colour, so nothing is told by colour alone.
    $swatches = ['bg-copper', 'bg-stone', 'bg-amber', 'bg-ink-soft', 'bg-copper-deep', 'bg-stone-deep'];
@endphp

<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header
        :title="__('Marks distribution')"
        :subtitle="__('Pick a class and split its total marks into parts — Theory 80 + Practical 20, or Periodic test 10 + Notebook 5 + Subject enrichment 5 + Term exam 80.')"
    >
        <x-slot:actions>
            <x-button variant="ghost" :href="route('exams.index')" wire:navigate>{{ __('Exams') }}</x-button>
            @can('exams.papers')
                <x-button variant="ghost" :href="route('exams.subjects', ['exam' => $examId, 'class' => $classId])" wire:navigate>{{ __('Exam subjects') }}</x-button>
            @endcan
        </x-slot:actions>
    </x-page-header>

    @if ($exams->isEmpty())
        <div class="flex flex-col items-start gap-3 border border-dashed border-line bg-surface-raised px-5 py-10">
            <p class="text-body text-ink-muted">{{ __('No exams this session yet. Add one on Exams, then set its marks here.') }}</p>
            <x-button size="sm" :href="route('exams.index')" wire:navigate>{{ __('Go to Exams') }}</x-button>
        </div>
    @else
        @php
            $done = $overview->filter(fn ($row) => $row['parts']->isNotEmpty())->count();
            $classCount = $overview->count();
            $locked = $exam?->isPublished();
        @endphp

        {{-- Which exam, and how far along it is. --}}
        <section class="u-hover-shadow flex flex-col gap-4 border border-line border-t-[3px] border-t-copper bg-surface-raised p-4 sm:flex-row sm:items-end sm:gap-6 sm:p-5"
            aria-label="{{ __('Which exam') }}">
            <div class="sm:max-w-md sm:flex-1" wire:key="exam-pick-{{ $examId }}">
                <x-form.select name="examId" :label="__('Exam')" keyed wire:model.live="examId"
                    :options="$exams->mapWithKeys(fn ($e) => [$e->id => $e->name.' — '.$e->dateLabel()])->all()" />
            </div>

            @if ($exam)
                <div class="flex flex-col gap-2 sm:min-w-[14rem] sm:pb-1">
                    <p class="flex flex-wrap items-baseline justify-between gap-2">
                        <span class="text-body text-ink">
                            <span class="t-num text-heading">{{ $done }}</span><span class="t-num text-ink-muted">/{{ $classCount }}</span>
                            {{ __('classes set') }}
                        </span>
                        <span @class([
                            't-overline px-1.5 py-0.5',
                            'bg-success-fill text-success' => $locked,
                            'bg-warning-fill text-warning' => ! $locked,
                        ])>{{ $exam->statusLabel() }}</span>
                    </p>
                    <div class="h-1.5 w-full bg-line-soft" role="img"
                        aria-label="{{ __(':done of :total classes set', ['done' => $done, 'total' => $classCount]) }}">
                        <div class="u-grow-x h-full bg-copper" style="width: {{ $classCount ? (int) round($done / $classCount * 100) : 0 }}%"></div>
                    </div>
                </div>
            @endif
        </section>

        @if ($locked)
            <p class="border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 text-body text-ink-soft">
                {{ __('This date sheet is out, so its marks are fixed. Take it back to draft on Exams to change them.') }}
            </p>
        @endif

        @if ($exam && $class)
            <div class="grid grid-cols-1 gap-5 lg:gap-x-(--gutter) lg:grid-cols-[15rem_minmax(0,1fr)] lg:items-start">

                {{-- ---------------------------------------------- classes --}}
                <nav class="u-hover-shadow hidden flex-col border border-line bg-surface-raised lg:flex" aria-label="{{ __('Classes') }}">
                    <p class="t-overline border-b border-line px-4 py-3 text-ink-muted">{{ __('Classes') }}</p>
                    @foreach ($overview as $row)
                        @php $current = $row['class']->id === $classId; @endphp
                        <button type="button" wire:click="pick({{ $row['class']->id }})" wire:key="class-{{ $row['class']->id }}"
                            @if ($current) aria-current="true" @endif
                            @class([
                                'flex items-center justify-between gap-3 border-b border-l-[3px] border-b-line-soft px-4 py-2.5 text-left text-body transition-colors last:border-b-0',
                                'border-l-copper bg-surface-tint font-medium text-ink' => $current,
                                'border-l-transparent text-ink-soft hover:bg-surface-sunk hover:text-ink' => ! $current,
                            ])>
                            <span class="truncate">{{ $row['class']->name }}</span>
                            @if ($row['parts']->isNotEmpty())
                                <span class="t-num flex shrink-0 items-center gap-1.5 text-sm text-success">
                                    <x-nav-icon name="check" class="h-4 w-4" />{{ $row['total'] }}
                                </span>
                            @else
                                <span class="t-label shrink-0 text-warning">{{ __('Not set') }}</span>
                            @endif
                        </button>
                    @endforeach
                </nav>

                <div class="flex min-w-0 flex-col gap-5">
                    {{-- Phones and tablets pick the class here. --}}
                    <div class="lg:hidden" wire:key="class-pick-{{ $examId }}-{{ $classId }}">
                        <x-form.select name="classId" :label="__('Class')" keyed wire:model.live="classId"
                            :options="$overview->mapWithKeys(fn ($row) => [$row['class']->id => $row['class']->name.' — '.($row['parts']->isNotEmpty() ? __('out of :n', ['n' => $row['total']]) : __('not set'))])->all()" />
                    </div>

                    {{-- ------------------------------------------ the class --}}
                    <section class="u-hover-shadow border border-line border-t-[3px] border-t-copper bg-surface-raised"
                        aria-label="{{ __('Marks for :class', ['class' => $class->name]) }}">
                        <header class="flex flex-wrap items-end justify-between gap-3 border-b border-line px-4 py-4 sm:px-6">
                            <div>
                                <h2 class="text-heading leading-7 font-medium text-ink">{{ $class->name }}</h2>
                                <p class="text-sm text-ink-muted">{{ $exam->name }}</p>
                            </div>
                            @if (count($rows))
                                <p class="text-right text-body text-ink-soft">
                                    {{ __('Out of') }}
                                    <span class="t-num text-figure-md leading-8 text-ink">{{ $total }}</span>
                                </p>
                            @endif
                        </header>

                        <div class="flex flex-col gap-5 p-4 sm:p-6">
                            @if ($locked)
                                {{-- Read only. --}}
                                @forelse ($saved as $i => $part)
                                    <p class="flex items-baseline gap-3 text-body">
                                        <span class="h-3 w-3 shrink-0 {{ $swatches[$i % count($swatches)] }}" aria-hidden="true"></span>
                                        <span class="flex-1 text-ink">{{ $part->title }} <span class="text-sm text-ink-muted">· {{ $part->sourceLabel() }}</span></span>
                                        <span class="t-num text-ink">{{ $part->marks }}</span>
                                    </p>
                                @empty
                                    <p class="text-body text-ink-muted">{{ __('No marks were set for this class.') }}</p>
                                @endforelse
                            @else
                                {{-- ------------------------------- patterns --}}
                                @if (! count($rows) || $choosing)
                                    <div class="flex flex-col gap-4">
                                        <p class="text-body text-ink">
                                            {{ count($rows) ? __('Start again from a pattern') : __('How is :class marked? Pick the closest one — you can change any number after.', ['class' => $class->name]) }}
                                        </p>

                                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                            @foreach ($patterns as $key => $pattern)
                                                <button type="button" wire:click="usePattern('{{ $key }}')" wire:key="pattern-{{ $key }}"
                                                    @class([
                                                        'u-lift flex flex-col gap-2 border bg-surface-raised p-4 text-left transition-colors hover:border-copper',
                                                        'border-copper' => $pattern['suggested'],
                                                        'border-line' => ! $pattern['suggested'],
                                                    ])>
                                                    <span class="flex flex-wrap items-center justify-between gap-2">
                                                        <span class="font-medium text-ink">{{ __($pattern['name']) }}</span>
                                                        @if ($pattern['suggested'])
                                                            <span class="t-label bg-surface-tint px-1.5 py-0.5 text-copper-text">{{ __('Suggested') }}</span>
                                                        @endif
                                                    </span>
                                                    {{-- The split, drawn. --}}
                                                    <span class="flex h-2 w-full gap-[2px]" aria-hidden="true">
                                                        @foreach ($pattern['components'] as $n => $part)
                                                            <span class="h-full {{ $swatches[$n % count($swatches)] }}" style="flex: {{ $part['marks'] }} 1 0%"></span>
                                                        @endforeach
                                                    </span>
                                                    <span class="text-sm leading-5 text-ink-soft">
                                                        {{ collect($pattern['components'])->map(fn ($p) => __($p['title']).' '.$p['marks'])->join(' + ') }}
                                                    </span>
                                                </button>
                                            @endforeach
                                        </div>

                                        <div class="flex flex-wrap items-center gap-x-5 gap-y-2">
                                            @if ($morePatterns && ! $allPatterns)
                                                <button type="button" wire:click="$set('allPatterns', true)" class="t-label text-copper-text hover:text-copper">
                                                    {{ trans_choice('{1}Show 1 more pattern|[2,*]Show :count more patterns', $morePatterns, ['count' => $morePatterns]) }}
                                                </button>
                                            @endif
                                            @if (count($rows))
                                                <button type="button" wire:click="$set('choosing', false)" class="t-label text-ink-muted hover:text-ink">{{ __('Keep what I have') }}</button>
                                            @else
                                                <button type="button" wire:click="startBlank" class="t-label text-ink-muted hover:text-ink">{{ __('Or start with a blank list') }}</button>
                                            @endif
                                        </div>

                                        <p class="text-sm text-ink-muted">{{ __('Patterns follow the usual board schemes. Check the numbers with your exam controller before saving.') }}</p>
                                    </div>
                                @endif

                                {{-- ---------------------------------- parts --}}
                                @if (count($rows))
                                    @if ($total > 0)
                                        <div class="flex h-3 w-full gap-[2px]" role="img"
                                            aria-label="{{ collect($rows)->map(fn ($r) => ($r['title'] ?: __('Part')).' '.($r['marks'] ?: 0))->join(', ') }}">
                                            @foreach ($rows as $i => $row)
                                                @if (ctype_digit((string) $row['marks']) && (int) $row['marks'] > 0)
                                                    <span class="u-grow-x h-full {{ $swatches[$i % count($swatches)] }}" style="flex: {{ (int) $row['marks'] }} 1 0%; --i: {{ $i }}"></span>
                                                @endif
                                            @endforeach
                                        </div>
                                    @endif

                                    <div class="flex flex-col">
                                        <div class="hidden gap-3 border-b border-line pb-2 sm:grid sm:grid-cols-[2.5rem_minmax(0,1fr)_6rem_13rem_2.75rem]" aria-hidden="true">
                                            <span></span>
                                            <span class="t-overline text-ink-muted">{{ __('Part') }}</span>
                                            <span class="t-overline text-ink-muted">{{ __('Marks') }}</span>
                                            <span class="t-overline text-ink-muted">{{ __('Counted as') }}</span>
                                            <span></span>
                                        </div>

                                        @foreach ($rows as $i => $row)
                                            <div wire:key="part-{{ $version }}-{{ $i }}" class="border-b border-line-soft py-3">
                                                <div class="grid grid-cols-[2rem_minmax(0,1fr)_2.75rem] items-start gap-x-3 gap-y-2 sm:grid-cols-[2.5rem_minmax(0,1fr)_6rem_13rem_2.75rem]">
                                                    <span class="flex items-center gap-2 pt-3">
                                                        <span class="h-3 w-3 shrink-0 {{ $swatches[$i % count($swatches)] }}" aria-hidden="true"></span>
                                                        <span class="t-num hidden text-sm text-ink-muted sm:inline">{{ $i + 1 }}</span>
                                                    </span>

                                                    <input type="text" maxlength="60" wire:model.blur="rows.{{ $i }}.title"
                                                        placeholder="{{ __('Name — Theory, Notebook…') }}"
                                                        aria-label="{{ __('Name of part :n', ['n' => $i + 1]) }}"
                                                        @class(['u-input py-2 text-body', 'border-error' => $errors->has("rows.$i.title")]) />

                                                    {{-- On a phone these two sit on their own line. --}}
                                                    <div class="col-start-2 flex items-start gap-3 sm:contents">
                                                        <input type="number" min="1" max="999" inputmode="numeric"
                                                            wire:model.live.debounce.400ms="rows.{{ $i }}.marks"
                                                            placeholder="{{ __('Marks') }}"
                                                            aria-label="{{ __('Marks for part :n', ['n' => $i + 1]) }}"
                                                            @class(['u-input w-24 shrink-0 py-2 text-body', 'border-error' => $errors->has("rows.$i.marks")]) />

                                                        <div class="min-w-0 flex-1" wire:key="part-source-{{ $version }}-{{ $i }}">
                                                            <x-form.select :name="'rows.'.$i.'.source'" wire:model.live="rows.{{ $i }}.source"
                                                                :label="__('Counted as')" hide-label keyed required
                                                                :options="$sources" search-threshold="99" />
                                                        </div>
                                                    </div>

                                                    <div class="col-start-3 row-start-1 sm:col-start-5">
                                                        @if (count($rows) > 1)
                                                            <x-button size="sm" variant="ghost-danger" wire:click="removeRow({{ $i }})" class="w-11 justify-center px-0"
                                                                aria-label="{{ __('Remove :part', ['part' => $row['title'] ?: __('part :n', ['n' => $i + 1])]) }}">✕</x-button>
                                                        @endif
                                                    </div>
                                                </div>

                                                <p class="mt-1.5 text-sm text-ink-muted sm:ml-[3.25rem]">{{ $hints[$row['source']] ?? '' }}</p>

                                                @if (($row['source'] ?? '') === 'CARRIED')
                                                    <div class="mt-3 flex flex-col gap-3 bg-surface-sunk p-3 sm:ml-[3.25rem]">
                                                        @if ($tests->isEmpty())
                                                            <p class="text-sm text-ink-soft">{{ __(':class has not sat another exam this session. Add the periodic tests on Exams first.', ['class' => $class->name]) }}</p>
                                                        @else
                                                            <p class="text-sm text-ink-soft">{{ __('Take the marks from') }}</p>
                                                            <div class="flex flex-wrap gap-2">
                                                                @foreach ($tests as $test)
                                                                    @php $on = in_array((string) $test->id, $row['from'] ?? [], true); @endphp
                                                                    <label wire:key="test-{{ $i }}-{{ $test->id }}" @class([
                                                                        'flex cursor-pointer items-center gap-2 border px-3 py-1.5 text-body transition-colors',
                                                                        'border-copper bg-surface-tint text-ink' => $on,
                                                                        'border-line bg-surface-raised text-ink-soft hover:border-line-strong' => ! $on,
                                                                    ])>
                                                                        <input type="checkbox" value="{{ $test->id }}" wire:model.live="rows.{{ $i }}.from" class="h-4 w-4 accent-copper" />
                                                                        {{ $test->name }}
                                                                    </label>
                                                                @endforeach
                                                            </div>
                                                            @if (count($row['from'] ?? []) > 1)
                                                                <label class="flex flex-wrap items-center gap-2 text-sm text-ink-soft">
                                                                    {{ __('Count the best') }}
                                                                    <input type="number" min="1" max="{{ count($row['from']) }}" inputmode="numeric"
                                                                        wire:model.blur="rows.{{ $i }}.best_of" placeholder="{{ count($row['from']) }}"
                                                                        @class(['u-input w-14 py-1 text-body', 'border-error' => $errors->has("rows.$i.best_of")]) />
                                                                    {{ __('of :count, averaged', ['count' => count($row['from'])]) }}
                                                                </label>
                                                            @endif
                                                        @endif
                                                    </div>
                                                @endif

                                                @if ($problem = $errors->first("rows.$i.*"))
                                                    <p class="mt-2 text-sm text-error sm:ml-[3.25rem]" role="alert">{{ $problem }}</p>
                                                @endif
                                            </div>
                                        @endforeach

                                        @if (count($rows) < 12)
                                            <div class="pt-3">
                                                <x-button size="sm" variant="ghost" wire:click="addRow">{{ __('+ Add a part') }}</x-button>
                                            </div>
                                        @endif

                                        @error('rows')
                                            <p class="pt-2 text-sm text-error" role="alert">{{ $message }}</p>
                                        @enderror
                                    </div>

                                    <div class="flex flex-col gap-4 border-t border-line pt-5 sm:flex-row sm:items-center sm:justify-between">
                                        <div class="flex flex-wrap items-center gap-3">
                                            <x-button wire:click="save" wire:loading.attr="disabled">{{ __('Save :class', ['class' => $class->name]) }}</x-button>
                                            @if ($dirty && $saved->isNotEmpty())
                                                <x-button variant="ghost" wire:click="discard">{{ __('Undo changes') }}</x-button>
                                            @endif
                                            @if ($dirty)
                                                <span class="text-sm text-warning">{{ __('Not saved yet') }}</span>
                                            @endif
                                        </div>
                                        <div class="flex flex-wrap items-center gap-x-5 gap-y-2">
                                            @unless ($choosing)
                                                <button type="button" wire:click="$set('choosing', true)" class="t-label text-copper-text hover:text-copper">{{ __('Use a pattern') }}</button>
                                            @endunless
                                            @if ($saved->isNotEmpty())
                                                <button type="button" wire:click="clear" class="t-label text-error hover:underline"
                                                    wire:confirm="{{ __('Clear the marks for :class? Any subject marked differently loses its own numbers too.', ['class' => $class->name]) }}">
                                                    {{ __('Clear') }}
                                                </button>
                                            @endif
                                        </div>
                                    </div>

                                    @can('exams.papers')
                                        <p class="text-sm text-ink-muted">
                                            {{ __('One subject marked differently — Physics 70 + 30, say?') }}
                                            <a href="{{ route('exams.subjects', ['exam' => $exam->id, 'class' => $class->id]) }}" wire:navigate class="text-copper-text underline underline-offset-4">{{ __('Change it on Exam subjects') }}</a>
                                        </p>
                                    @endcan
                                @endif
                            @endif
                        </div>
                    </section>

                    {{-- ------------------------------------------- copy --}}
                    @if (! $locked && $saved->isNotEmpty() && $classCount > 1)
                        <section class="u-hover-shadow flex flex-col gap-4 border border-line bg-surface-raised p-4 sm:p-6" aria-label="{{ __('Copy to other classes') }}">
                            <div class="flex flex-wrap items-baseline justify-between gap-3">
                                <h3 class="text-lead font-medium text-ink">{{ __('Same marks for other classes?') }}</h3>
                                <button type="button" wire:click="tickUnset" class="t-label text-copper-text hover:text-copper">{{ __('Tick the ones not set') }}</button>
                            </div>

                            <div class="flex flex-wrap gap-2">
                                @foreach ($overview->reject(fn ($row) => $row['class']->id === $classId) as $row)
                                    @php $on = in_array((string) $row['class']->id, $copyTo, true); @endphp
                                    <label wire:key="copy-{{ $row['class']->id }}" @class([
                                        'flex cursor-pointer items-center gap-2 border px-3 py-1.5 text-body transition-colors',
                                        'border-copper bg-surface-tint text-ink' => $on,
                                        'border-line text-ink-soft hover:border-line-strong' => ! $on,
                                    ])>
                                        <input type="checkbox" value="{{ $row['class']->id }}" wire:model.live="copyTo" class="h-4 w-4 accent-copper" />
                                        {{ $row['class']->name }}
                                        <span @class(['t-num text-sm', 'text-success' => $row['parts']->isNotEmpty(), 'text-warning' => $row['parts']->isEmpty()])>
                                            {{ $row['parts']->isNotEmpty() ? $row['total'] : __('not set') }}
                                        </span>
                                    </label>
                                @endforeach
                            </div>

                            <div class="flex flex-wrap items-center gap-3">
                                <x-button size="sm" wire:click="copy" :disabled="! count($copyTo) || $dirty">
                                    {{ trans_choice('{0}Copy|{1}Copy to 1 class|[2,*]Copy to :count classes', count($copyTo), ['count' => count($copyTo)]) }}
                                </x-button>
                                <span class="text-sm text-ink-muted">
                                    {{ $dirty ? __('Save :class first.', ['class' => $class->name]) : __('A class that already has marks is replaced.') }}
                                </span>
                            </div>
                            @error('classes')
                                <p class="text-sm text-error" role="alert">{{ $message }}</p>
                            @enderror
                        </section>
                    @endif
                </div>
            </div>
        @endif
    @endif
</div>

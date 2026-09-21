@php
    $tile = 'u-lift u-art u-sheen u-sheen-bright max-sm:gap-3 max-sm:px-4 max-sm:py-4';
    $groups = $offer['groups'] ?? collect();
    $singles = $offer['singles'] ?? collect();
    $optionalCount = ($offer['optional'] ?? collect())->count();
@endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Optional subjects')"
        :subtitle="__('Which subjects a class lets its students choose, and what each student picked. Everything saves as you go.')"
    >
        <x-slot:actions>
            <x-button variant="ghost" :href="route('settings.subjects')" wire:navigate>{{ __('Subjects') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    <section class="grid grid-cols-2 gap-3 sm:gap-6 xl:grid-cols-4" aria-label="{{ __('Choosing, in numbers') }}">
        <x-stat :class="$tile" accent="copper" icon="subjects" :label="__('Classes with options')" :value="$totals['classes']" :meta="__('The rest take every subject')" />
        <x-stat :class="$tile" accent="amber" icon="students" :label="__('Students chosen')" :value="number_format($totals['done'])"
            :progress="$totals['students'] ? (int) round($totals['done'] / max(1, $totals['students']) * 100) : 0"
            :meta="__('of :n who have a choice to make', ['n' => number_format($totals['students'])])" :index="1" />
        <x-stat :class="$tile" accent="stone" icon="check" :label="__('Still to choose')" :value="number_format($totals['pending'])"
            :meta="$totals['pending'] ? __('Waiting on a pick') : __('Everybody has chosen')" :status="$totals['pending'] ? 'warn' : null" />
        <x-stat :class="$tile" accent="ink" icon="classes" :label="__('Choices in this class')" :value="$groups->count() + $singles->count()" :meta="$class?->name ?? '—'" />
    </section>

    {{-- ---------------------------------------------------- which class --}}
    {{-- Class and section together, above the class it is showing: a school
         with twenty classes made a rail longer than the screen, and picking a
         section was a separate hunt further down the page. The state of each
         class rides in its own option, so nothing is lost with the list. --}}
    <section class="u-hover-shadow flex flex-col gap-4 border border-line bg-surface-raised p-4 sm:flex-row sm:items-end sm:gap-5 sm:p-5"
        aria-label="{{ __('Which class') }}">
        @php
            // Each class carries its own state into the list, so choosing one
            // is still an informed choice without the rail beside it.
            $classOptions = $overview->mapWithKeys(fn ($c) => [$c['class']->id => $c['class']->name.' — '.match (true) {
                $c['optional'] === 0 => __('no options'),
                $c['pending'] > 0 => trans_choice('{1}1 still to choose|[2,*]:count still to choose', $c['pending'], ['count' => $c['pending']]),
                default => __('all chosen'),
            }])->all();
            $current = $overview->firstWhere(fn ($c) => $c['class']->id === $classId);
        @endphp

        <div class="sm:max-w-sm sm:flex-1" wire:key="class-pick-{{ $classId }}">
            <x-form.select name="classId" :label="__('Class')" keyed wire:model.live="classId" :options="$classOptions" />
        </div>

        <div class="sm:max-w-xs sm:flex-1" wire:key="sec-{{ $classId }}-{{ $sectionId }}">
            <x-form.select name="sectionId" :label="__('Section')" keyed wire:model.live="sectionId"
                :placeholder="__('All sections')"
                :options="$sections->mapWithKeys(fn ($s) => [$s->id => __('Section :name', ['name' => $s->name])])->all()"
                :helper="$sections->isEmpty() ? __('This class has no sections') : null" />
        </div>

        {{-- How this class stands, since the list that used to say so is gone. --}}
        @if ($current)
            <p class="flex flex-wrap items-center gap-2 sm:pb-3">
                @if ($current['optional'] === 0)
                    <span class="t-overline bg-surface-sunk px-1.5 py-0.5 text-ink-muted">{{ __('No options') }}</span>
                @elseif ($current['pending'])
                    <span class="t-overline bg-warning-fill px-1.5 py-0.5 text-warning">{{ trans_choice('{1}1 to choose|[2,*]:count to choose', $current['pending'], ['count' => $current['pending']]) }}</span>
                @else
                    <span class="t-overline bg-success-fill px-1.5 py-0.5 text-success">{{ __('All chosen') }}</span>
                @endif
                @if ($current['optional'])
                    <span class="t-num text-sm text-ink-muted">{{ $current['done'] }}/{{ $current['students'] }} {{ __('chosen') }}</span>
                @endif
            </p>
        @endif
    </section>

    <div class="grid grid-cols-1 gap-6">

        @if (! $class)
            <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-8">
                <p class="t-overline text-ink-muted">{{ __('No classes yet') }}</p>
                <a href="{{ route('settings.classes') }}" wire:navigate class="t-label text-copper-text underline underline-offset-4">{{ __('Add classes') }}</a>
            </div>
        @else
            <div class="flex min-w-0 flex-col gap-8" wire:loading.class="opacity-70" wire:target="classId">
                {{-- ------------------------------------------ what is on offer --}}
                <section class="u-hover-shadow flex flex-col gap-4 border border-line border-t-[3px] border-t-copper bg-surface-raised p-4 sm:p-6" aria-label="{{ __('What this class offers') }}">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h2 class="t-title text-xl">{{ $class->name }}</h2>
                            <p class="mt-1 text-sm text-ink-soft">
                                @if ($optionalCount === 0)
                                    {{ __('Every subject here is taken by the whole class.') }}
                                @else
                                    {{ trans_choice('{1}1 subject is chosen by the student.|[2,*]:count subjects are chosen by the student.', $optionalCount, ['count' => $optionalCount]) }}
                                    @if ($groups->count())
                                        {{ trans_choice('{1}One of them is a choice of one from a group.|[2,*]:count of them are groups to pick one from.', $groups->count(), ['count' => $groups->count()]) }}
                                    @endif
                                @endif
                            </p>
                        </div>
                        <x-button variant="ghost" size="sm" wire:click="$toggle('setupOpen')">
                            {{ $setupOpen ? __('Hide the set-up') : __('Set up the options') }}
                        </x-button>
                    </div>

                    @if ($setupOpen)
                        <p class="text-sm text-ink-soft">{{ __('Tick a subject the students choose. Give two or more the same group name — "Third language" — and each student picks exactly one of them.') }}</p>

                        <ul class="grid grid-cols-1 gap-2 xl:grid-cols-2">
                            @foreach ($subjects as $subject)
                                @php $isOptional = (bool) $subject->pivot->is_optional; @endphp
                                <li wire:key="opt-{{ $class->id }}-{{ $subject->id }}" @class([
                                    'flex flex-wrap items-center gap-3 border border-l-[3px] px-3 py-2.5',
                                    'border-line border-l-copper bg-surface' => $isOptional,
                                    'border-line-soft border-l-line-strong bg-surface-alt' => ! $isOptional,
                                ])>
                                    <label class="flex min-w-0 flex-1 items-center gap-2.5">
                                        <input type="checkbox" class="h-4 w-4 accent-copper" @checked($isOptional) wire:click="toggleOptional({{ $subject->id }})" />
                                        <span class="min-w-0">
                                            <span @class(['block truncate font-medium', 'text-ink' => $isOptional, 'text-ink-soft' => ! $isOptional])>{{ $subject->name }}</span>
                                            <span class="block text-sm text-ink-muted">{{ $isOptional ? __('Chosen by the student') : __('Taken by everybody') }}</span>
                                        </span>
                                    </label>

                                    @if ($isOptional)
                                        <label class="flex items-center gap-2">
                                            <span class="t-overline text-ink-muted">{{ __('Group') }}</span>
                                            <input
                                                type="text"
                                                list="option-groups"
                                                maxlength="40"
                                                placeholder="{{ __('On its own') }}"
                                                class="u-input h-10 w-44"
                                                wire:model.blur="groupOf.{{ $subject->id }}"
                                                aria-label="{{ __('Group for :subject', ['subject' => $subject->name]) }}"
                                            />
                                        </label>
                                    @endif
                                </li>
                            @endforeach
                        </ul>

                        <datalist id="option-groups">
                            @foreach ($groupNames as $name)
                                <option value="{{ $name }}"></option>
                            @endforeach
                        </datalist>
                    @endif
                </section>

                @if ($optionalCount === 0)
                    <div class="flex flex-col items-start gap-2 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-6">
                        <p class="t-overline text-ink-muted">{{ __('Nothing to choose') }}</p>
                        <p class="max-w-prose leading-6 text-ink-soft">{{ __('Set up the options above, and this class\'s students will have something to pick.') }}</p>
                    </div>
                @else
                    {{-- ------------------------------------------- the students --}}
                    {{-- A white card with a coloured top rule, like every section
                         of the page. Amber: the offer panel above is copper. --}}
                    <x-card :lift="false" :title="__('Who chose what')" tone="raised" accent="amber" aria-label="{{ __('Who chose what') }}">
                        <p class="-mt-2 text-sm leading-6 text-ink-muted">{{ __('One tap a student. A pick inside a group replaces the last one.') }}</p>

                        <div class="mt-4 flex flex-col gap-3 border-b border-line-soft pb-5 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between">
                            <div class="flex flex-wrap items-end gap-2">
                                <div class="grid grid-cols-2 border border-line-strong" role="group" aria-label="{{ __('Show') }}">
                                    @foreach (['all' => __('Everybody'), 'pending' => __('Still to choose')] as $key => $label)
                                        <button type="button" wire:click="$set('show', '{{ $key }}')" aria-pressed="{{ $show === $key ? 'true' : 'false' }}"
                                            @class([
                                                't-label h-10 px-3 transition-colors duration-200',
                                                'bg-copper text-ink-invert' => $show === $key,
                                                'text-ink-muted hover:bg-surface-tint hover:text-ink' => $show !== $key,
                                            ])>{{ $label }}@if ($key === 'pending' && $pendingCount) · {{ $pendingCount }}@endif</button>
                                    @endforeach
                                </div>
                            </div>

                        {{-- How the class split, and a way to settle the rest. --}}
                        <div class="flex flex-wrap items-center gap-2">
                            @foreach ($offer['optional'] as $subject)
                                @php $taken = $counts[$subject->id] ?? 0; @endphp
                                <span class="flex items-center gap-2 border border-line bg-surface-raised px-3 py-1.5">
                                    <span class="text-ink">{{ $subject->name }}</span>
                                    <span class="t-num font-medium text-copper-text">{{ $taken }}</span>
                                    @if ($sectionId || $sections->isEmpty())
                                        <button type="button" wire:click="giveRest({{ $subject->id }})" class="t-label text-copper-text underline underline-offset-2 hover:text-copper">{{ __('give the rest') }}</button>
                                    @endif
                                </span>
                            @endforeach
                        </div>
                        </div>

                        @if ($roster->isEmpty())
                            <div class="mt-5 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-6 text-ink-soft">
                                {{ $show === 'pending' ? __('Everybody in this list has chosen.') : __('No students on this roll yet.') }}
                            </div>
                        @else
                            <div class="-mx-6 overflow-x-auto">
                                <table class="w-full border-collapse">
                                    <thead class="hidden sm:table-header-group">
                                        <tr class="bg-surface-sunk text-left">
                                            <th class="t-overline sticky left-0 z-10 min-w-56 bg-surface-sunk px-6 py-3 font-medium text-ink-muted">{{ __('Student') }}</th>
                                            @foreach ($groups as $groupName => $groupSubjects)
                                                <th class="t-overline min-w-56 px-4 py-3 font-medium text-ink last:pr-6">{{ $groupName }}</th>
                                            @endforeach
                                            @if ($singles->count())
                                                <th class="t-overline min-w-56 px-4 py-3 pr-6 font-medium text-ink">{{ __('Extra subjects') }}</th>
                                            @endif
                                        </tr>
                                    </thead>
                                    <tbody class="block sm:table-row-group">
                                        @foreach ($roster as $row)
                                            @php
                                                $student = $row['student'];
                                                $chosen = collect($row['choices'])->pluck('subject_id')->all();
                                            @endphp
                                            <tr wire:key="row-{{ $student->id }}" @class([
                                                'u-row block border-b border-line-soft last:border-0 sm:table-row',
                                                'bg-warning-fill/40' => ! $row['done'],
                                            ])>
                                                <th scope="row" class="sticky left-0 z-10 block bg-surface-raised px-6 pt-3 text-left font-normal sm:table-cell sm:py-3">
                                                    <span class="flex items-center gap-2">
                                                        @if ($row['roll'])
                                                            <span class="t-num flex h-7 min-w-7 items-center justify-center bg-surface-sunk px-1 text-ink-soft">{{ $row['roll'] }}</span>
                                                        @endif
                                                        <span class="min-w-0">
                                                            <span class="block truncate font-medium text-ink">{{ $student->fullName() }}</span>
                                                            <span class="t-num block text-sm text-ink-muted">
                                                                {{ $student->admission_no }}@isset($row['section']) · {{ $row['section']->name }}@endisset
                                                            </span>
                                                        </span>
                                                    </span>
                                                </th>

                                                @foreach ($groups as $groupName => $groupSubjects)
                                                    <td class="block px-6 pb-3 sm:table-cell sm:px-4 sm:py-2 sm:last:pr-6">
                                                        <span class="t-overline mb-1 block text-ink-muted sm:hidden">{{ $groupName }}</span>
                                                        <span class="flex flex-wrap gap-1.5">
                                                            @foreach ($groupSubjects as $subject)
                                                                @php $on = in_array($subject->id, $chosen, true); @endphp
                                                                <button
                                                                    type="button"
                                                                    wire:click="pick({{ $student->id }}, {{ $subject->id }})"
                                                                    aria-pressed="{{ $on ? 'true' : 'false' }}"
                                                                    @class([
                                                                        'u-btn border px-3 py-1.5 transition-colors duration-200',
                                                                        'border-copper bg-copper text-ink-invert' => $on,
                                                                        'border-line-strong text-ink hover:border-copper hover:bg-surface-tint' => ! $on,
                                                                    ])
                                                                >{{ $subject->label() }}</button>
                                                            @endforeach
                                                        </span>
                                                    </td>
                                                @endforeach

                                                @if ($singles->count())
                                                    <td class="block px-6 pb-3 sm:table-cell sm:px-4 sm:py-2 sm:pr-6">
                                                        <span class="t-overline mb-1 block text-ink-muted sm:hidden">{{ __('Extra subjects') }}</span>
                                                        <span class="flex flex-wrap gap-3">
                                                            @foreach ($singles as $subject)
                                                                <label class="flex items-center gap-2 text-ink">
                                                                    <input type="checkbox" class="h-4 w-4 accent-copper"
                                                                        @checked(in_array($subject->id, $chosen, true))
                                                                        wire:click="toggle({{ $student->id }}, {{ $subject->id }})" />
                                                                    {{ $subject->label() }}
                                                                </label>
                                                            @endforeach
                                                        </span>
                                                    </td>
                                                @endif
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>

                            <p class="border-t border-line-soft pt-4 text-sm text-ink-muted">
                                {{ __('A row with an amber tint is still waiting on a pick. Core subjects are not listed — everybody takes those.') }}
                            </p>
                        @endif
                    </x-card>
                @endif
            </div>
        @endif
    </div>
</div>

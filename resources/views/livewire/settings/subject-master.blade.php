<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Subjects')"
        :subtitle="__('What the school teaches, whether each subject is examined as theory, practical or both, and the percentage it takes to pass.')"
    >
        <x-slot:actions>
            @unless ($showForm)
                <x-button wire:click="startAdding">{{ __('Add subject') }}</x-button>
            @endunless
        </x-slot:actions>
    </x-page-header>

    {{-- The second column only opens for the form. Prose beside the table was
         costing it 320px, which the actions column paid for by stacking three
         buttons into three lines on every row. --}}
    <div @class([
        'grid grid-cols-1 gap-10',
        'xl:grid-cols-[minmax(0,1fr)_370px] xl:gap-x-(--gutter)' => $showForm,
    ])>

        <section class="flex min-w-0 flex-col gap-6">
            {{-- Every section of the page is a white card with a coloured top
                 rule - the dashboard's card (x-card tone="raised"). --}}
            <x-card :title="__('Subjects')" tone="raised" accent="copper">
            {{-- Whose subject it is. Most private schools teach a few the board
                 never prescribed, and those are worth finding on their own. --}}
            @if ($counts['all'] > 0)
                <div class="mb-5 border-b border-line-soft pb-5">
                <div class="flex w-full border border-line-strong bg-surface-raised sm:w-fit" role="group" aria-label="{{ __('Show subjects') }}">
                    @foreach (['all' => __('All'), 'BOARD' => __(':board subjects', ['board' => $board]), 'SCHOOL' => __('School’s own')] as $key => $label)
                        <button
                            type="button"
                            wire:click="setFilter('{{ $key }}')"
                            aria-pressed="{{ $filter === $key ? 'true' : 'false' }}"
                            @class([
                                't-label flex h-11 flex-1 items-center justify-center gap-2 px-4 whitespace-nowrap transition-colors duration-200 sm:flex-none',
                                'bg-copper text-ink-invert' => $filter === $key,
                                'text-ink-muted hover:bg-surface-tint hover:text-ink' => $filter !== $key,
                            ])
                        >
                            {{ $label }}
                            <span @class(['t-num text-sm', 'text-ink-invert-muted' => $filter === $key, 'text-ink-muted' => $filter !== $key])>{{ $counts[$key] }}</span>
                        </button>
                    @endforeach
                </div>
                </div>
            @endif

            @if ($counts['all'] === 0)
                <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-10">
                    <p class="t-overline text-ink-muted">{{ __('Nothing here') }}</p>
                    <p class="max-w-xl text-lead leading-7 text-ink-soft">
                        {{ __('No subjects yet. Add the ones the school teaches, then put each on the classes that run it.') }}
                    </p>
                    <x-button size="sm" wire:click="startAdding">{{ __('Add subject') }}</x-button>
                </div>
            @elseif ($subjects->isEmpty())
                <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
                    <p class="t-overline text-ink-muted">{{ __('None of these yet') }}</p>
                    <p class="max-w-xl text-body leading-6 text-ink-soft">
                        {{ $filter === 'SCHOOL'
                            ? __('Subjects the school teaches on its own — Moral Science, GK, Abacus, Robotics — go here. Add one and choose “School’s own”.')
                            : __('No :board subjects yet.', ['board' => $board]) }}
                    </p>
                    <x-button size="sm" wire:click="startAdding">{{ __('Add subject') }}</x-button>
                </div>
            @else
                <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                    <table class="w-full min-w-[46rem] border-collapse text-body" data-stack data-pin>
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Subject') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Examined as') }}</th>
                                <th class="t-overline px-4 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Result') }}</th>
                                <th class="t-overline px-4 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Shown in') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Classes') }}</th>
                                <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($subjects as $subject)
                                <tr wire:key="subject-{{ $subject->id }}" @class([
                                    'u-row border-b border-line-soft last:border-0',
                                    'bg-surface-sunk' => $selected?->id === $subject->id,
                                ])>
                                    <td class="px-6 py-4 align-top" data-cell="identity">
                                        <span class="flex flex-wrap items-center gap-2">
                                            <span @class(['font-medium', 'text-ink' => $subject->is_active, 'text-ink-muted' => ! $subject->is_active])>
                                                {{ $subject->name }}
                                            </span>
                                            @if ($subject->isSchoolOwn())
                                                <span class="t-overline bg-amber-fill px-1.5 py-0.5 whitespace-nowrap text-copper-text">{{ $subject->lookupLabel('source_code') ?? __('School’s own') }}</span>
                                            @endif
                                        </span>
                                        <span class="block font-mono text-sm tracking-[0.06em] text-ink-muted">
                                            {{ $subject->code }}
                                            @if ($subject->short_name) &middot; {{ $subject->short_name }} @endif
                                            @if ($subject->lookupLabel('kind_code')) &middot; {{ $subject->lookupLabel('kind_code') }} @endif
                                            @if ($subject->is_elective) &middot; {{ __('Elective') }} @endif
                                            @unless ($subject->is_active) &middot; {{ __('Inactive') }} @endunless
                                        </span>
                                    </td>

                                    <td class="px-4 py-4 align-top" data-label="{{ __('Examined as') }}">
                                        <span class="flex flex-wrap items-center gap-1.5">
                                            @if ($subject->isGraded())
                                                <span class="t-overline bg-surface-sunk px-2 py-1 whitespace-nowrap text-ink-muted">{{ __('Graded') }}</span>
                                            @else
                                                @if ($subject->hasTheory())
                                                    <span class="t-overline border border-line px-2 py-1 whitespace-nowrap text-ink-soft">{{ __('Theory') }}</span>
                                                @endif
                                                @if ($subject->hasPractical())
                                                    <span class="t-overline border border-copper px-2 py-1 whitespace-nowrap text-copper-text">{{ __('Practical') }}</span>
                                                @endif
                                            @endif
                                        </span>
                                    </td>

                                    <td class="px-4 py-4 align-top" data-label="{{ __('Result') }}">
                                        {{-- Set right here, so a whole board's subjects are decided in one
                                             pass. One of three, so a radio group: every choice shows at a
                                             glance, and it fits a phone's column where a switch did not. --}}
                                        @can('subjects.result')
                                            <fieldset wire:key="result-{{ $subject->id }}-{{ $subject->result_code }}" class="flex flex-col gap-1.5">
                                                <legend class="sr-only">{{ __('Result for :subject', ['subject' => $subject->name]) }}</legend>
                                                @foreach ($results as $mode => $label)
                                                    @php $on = ($subject->result_code ?? $subject->result_as) === $mode; @endphp
                                                    <label class="flex cursor-pointer items-center gap-2 text-body leading-5 whitespace-nowrap">
                                                        <input type="radio" class="h-4 w-4 shrink-0 accent-copper"
                                                            name="result-{{ $subject->id }}" value="{{ $mode }}"
                                                            @checked($on)
                                                            @unless ($on) wire:click="setResult({{ $subject->id }}, '{{ $mode }}')" @endunless />
                                                        <span @class(['font-medium text-ink' => $on, 'text-ink-soft' => ! $on])>{{ $label }}</span>
                                                    </label>
                                                @endforeach
                                            </fieldset>
                                        @else
                                            <span class="t-overline border border-line px-2 py-1 whitespace-nowrap text-ink-soft">{{ $subject->resultLabel() }}</span>
                                        @endcan

                                        @if ($subject->entersMarks())
                                            <span class="t-num mt-2 block text-sm whitespace-nowrap text-ink-muted">{{ $subject->passLabel() }}</span>
                                        @endif
                                    </td>

                                    <td class="px-4 py-4 align-top text-sm leading-5 text-ink-soft" data-label="{{ __('Shown in') }}">
                                        <span class="block max-w-[14rem]">{{ $subject->modulesSummary() }}</span>
                                    </td>

                                    <td class="t-num px-4 py-4 align-top text-ink-muted" data-label="{{ __('Classes') }}">
                                        {{ $subject->school_classes_count }}
                                    </td>

                                    <td class="px-6 py-4 align-top" data-cell="actions">
                                        {{-- One menu, not a row of buttons: active/inactive
                                             is a checkbox in the edit panel already. --}}
                                        <div class="flex items-center justify-end">
                                            <x-row-actions :actions="[
                                                ['label' => $selected?->id === $subject->id ? __('Close classes') : __('Classes'), 'click' => 'select('.$subject->id.')', 'active' => $selected?->id === $subject->id],
                                                ['label' => __('Edit'), 'click' => 'edit('.$subject->id.')', 'active' => $editing === $subject->id],
                                                ['label' => __('Delete'), 'click' => '$set(\'confirmingDelete\', '.$subject->id.')', 'danger' => true],
                                            ]" />
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            </x-card>

            {{-- ------------------------------------------ class assignment --}}
            @if ($selected)
                <x-card :lift="false" :title="__('Classes that run :subject', ['subject' => $selected->name])" tone="raised" accent="stone" wire:key="classes-{{ $selected->id }}-{{ $revision }}">
                    <p class="-mt-2 max-w-2xl border-b border-line-soft pb-4 text-sm leading-6 text-ink-muted">{{ __('Tick the classes that teach it.') }}</p>

                    <ul class="-mb-4 flex flex-col divide-y divide-line-soft">
                        @foreach ($classes as $class)
                            @php
                                $pivot = $class->subjects->firstWhere('id', $selected->id)?->pivot;
                                $assigned = $pivot !== null;
                            @endphp

                            <li class="flex flex-col gap-4 py-4" wire:key="class-{{ $class->id }}-{{ $revision }}">
                                <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                    <label class="flex min-w-0 items-start gap-3">
                                        <input
                                            type="checkbox"
                                            class="mt-1 h-4 w-4 shrink-0 accent-copper"
                                            wire:click="toggleClass({{ $class->id }})"
                                            @checked($assigned)
                                        >
                                        <span class="min-w-0">
                                            <span class="block text-body font-medium text-ink">{{ $class->name }}</span>
                                            @if ($assigned)
                                                <span class="block font-mono text-sm tracking-[0.06em] text-ink-muted">{{ __('Taught here') }}</span>
                                            @else
                                                <span class="block font-mono text-sm tracking-[0.06em] text-line-strong">{{ __('Not taught here') }}</span>
                                            @endif
                                        </span>
                                    </label>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </x-card>
            @endif
        </section>

        <aside class="flex min-w-0 flex-col gap-6">
            @if ($showForm)
                <x-card :lift="false" :title="$editing ? __('Edit subject') : __('Add subject')" tone="raised" accent="amber">
                <div class="flex flex-col gap-6">
                    <p class="-mt-2 border-b border-line-soft pb-4 text-sm leading-6 text-ink-muted">
                        {{ __('How the subject is examined, the percentage it takes to pass, and where it shows. What each paper is marked out of is set with each exam.') }}
                    </p>

                    <div class="flex flex-col gap-7">
                        {{-- Every choice below is a list the school manages under
                             Settings → Lists → Subjects: rename the values, add
                             your own. --}}
                        <x-form.radio-group
                            name="form.source_code"
                            :label="__('Whose subject')"
                            :options="$sources"
                            :helper="__('School’s own: taught by choice, not by the board — Moral Science, GK, Abacus')"
                            required
                            wire:model.live="form.source_code"
                        />
                        @if ($canManageLists)
                            <a href="{{ route('settings.lists', ['type' => 'subject_source']) }}" wire:navigate class="t-label -mt-4 inline-flex w-fit items-center gap-1.5 text-sm text-ink-muted transition-colors hover:text-copper">
                                {{ __('Manage this list') }}
                                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M3 8h10M9 4l4 4-4 4" /></svg>
                            </a>
                        @endif

                        <x-form.field name="form.name" :label="__('Name')" required :helper="__('As it appears on the timetable')" wire:model="form.name" />
                        <x-form.field name="form.code" :label="__('Code')" required :helper="__('Short and stable — SCI, SOC_SCI. Reports use it')" wire:model="form.code" />
                        <x-form.field name="form.short_name" :label="__('Short name')" :helper="__('For the marksheet column, where the full name will not fit')" wire:model="form.short_name" />

                        <x-form.select name="form.exam_type_code" :label="__('Examined as')" :options="$types" :keyed="true" required wire:model.live="form.exam_type_code" />
                        @if ($canManageLists)
                            <a href="{{ route('settings.lists', ['type' => 'subject_exam_type']) }}" wire:navigate class="t-label -mt-4 inline-flex w-fit items-center gap-1.5 text-sm text-ink-muted transition-colors hover:text-copper">
                                {{ __('Manage this list') }}
                                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M3 8h10M9 4l4 4-4 4" /></svg>
                            </a>
                        @endif
                        {{-- Kind is a list the school manages (Settings → Lists →
                             Subject kinds). Each kind says which part of the
                             report card it prints in; the shortcut below adds one
                             without leaving this form. --}}
                        <div class="flex flex-col gap-2">
                            <x-form.select
                                name="form.kind_code"
                                :label="__('Kind')"
                                :options="$kinds"
                                :keyed="true"
                                required
                                :helper="$kindPart
                                    ? __('Prints in the :part part of the report card', ['part' => mb_strtolower($kindPart)])
                                    : __('Which part of the report card it prints in')"
                                wire:model.live="form.kind_code"
                            />

                            @if ($canManageLists)
                                @if ($addingKind)
                                    <div class="flex flex-col gap-5 border-l-[3px] border-l-amber bg-surface-sunk p-4" wire:key="add-kind">
                                        <p class="t-overline text-copper-text">{{ __('New subject kind') }}</p>
                                        <x-form.field
                                            name="kindForm.name"
                                            :label="__('Name')"
                                            required
                                            :helper="__('Language, Additional, Internal assessment…')"
                                            wire:model="kindForm.name"
                                            wire:keydown.enter.prevent="addKind"
                                        />
                                        <x-form.radio-group
                                            name="kindForm.maps_to"
                                            :label="__('Report card part')"
                                            :options="$parts"
                                            required
                                            :helper="__('Parts are a list too — add your own under Settings → Lists → Report card parts')"
                                            wire:model="kindForm.maps_to"
                                        />
                                        <div class="flex flex-wrap gap-2">
                                            <x-button size="sm" wire:click="addKind" wire:loading.attr="disabled" wire:target="addKind">{{ __('Add kind') }}</x-button>
                                            <x-button size="sm" variant="ghost" wire:click="cancelKind">{{ __('Cancel') }}</x-button>
                                        </div>
                                    </div>
                                @else
                                    <div class="flex flex-wrap items-center gap-x-5 gap-y-1">
                                        <button type="button" wire:click="startAddingKind" class="t-label inline-flex items-center gap-1.5 text-copper-text transition-colors hover:text-copper">
                                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.75" class="h-3.5 w-3.5" aria-hidden="true"><path d="M8 3v10M3 8h10" /></svg>
                                            {{ __('Add a kind') }}
                                        </button>
                                        <a href="{{ route('settings.lists', ['type' => 'subject_kind']) }}" wire:navigate class="t-label inline-flex items-center gap-1.5 text-ink-muted transition-colors hover:text-copper">
                                            {{ __('Manage kinds') }}
                                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M3 8h10M9 4l4 4-4 4" /></svg>
                                        </a>
                                        <a href="{{ route('settings.lists', ['type' => 'report_card_part']) }}" wire:navigate class="t-label inline-flex items-center gap-1.5 text-ink-muted transition-colors hover:text-copper">
                                            {{ __('Report card parts') }}
                                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M3 8h10M9 4l4 4-4 4" /></svg>
                                        </a>
                                    </div>
                                @endif
                            @endif
                        </div>

                        {{-- Everybody who can open Subjects sees the result; only the
                             admin and principal (subjects.result) can change it. --}}
                        @can('subjects.result')
                            <x-form.select name="form.result_code" :label="__('Result as')" :options="$resultOptions" :keyed="true" required
                                :helper="__('Marks → grade uses the grade scale set up with exams')" wire:model.live="form.result_code" />
                        @if ($canManageLists)
                            <a href="{{ route('settings.lists', ['type' => 'subject_result']) }}" wire:navigate class="t-label -mt-4 inline-flex w-fit items-center gap-1.5 text-sm text-ink-muted transition-colors hover:text-copper">
                                {{ __('Manage this list') }}
                                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M3 8h10M9 4l4 4-4 4" /></svg>
                            </a>
                        @endif
                        @else
                            <p class="flex flex-col gap-1">
                                <span class="t-overline text-ink-muted">{{ __('Result as') }}</span>
                                <span class="text-body text-ink">{{ $resultOptions[$form['result_code'] ?? ''] ?? '' }}</span>
                                <span class="text-sm text-ink-muted">{{ __('Set by the admin or principal') }}</span>
                            </p>
                        @endcan

                        <x-form.checkbox name="form.is_elective" :label="__('Elective')" :helper="__('Chosen by the student rather than taken by everybody')" wire:model="form.is_elective" />
                        <x-form.checkbox name="form.is_active" :label="__('Active')" :helper="__('Untick to stop offering it on new classes')" wire:model="form.is_active" />
                    </div>

                    {{-- The one number that stays with the subject: the share of the
                         marks it takes to pass. A percentage, because what a paper
                         is out of belongs to each exam - a unit test out of 20 and
                         the annual exam out of 80 both pass at 33%. --}}
                    @unless ($graded)
                        <div class="flex flex-col gap-5 border-t border-line pt-6">
                            <p class="t-overline text-ink-muted">{{ __('Passing') }}</p>
                            <x-form.field
                                name="form.pass_percent"
                                :label="__('Pass marks (%)')"
                                inputmode="numeric"
                                :helper="__('Out of 100, whatever the exam is marked out of. CBSE is 33. Leave it empty for no pass mark.')"
                                wire:model="form.pass_percent"
                            />
                        </div>
                    @endunless

                    {{-- Where the subject appears. Every module that lists subjects
                         - timetable, exams, library - reads this, so unticking one
                         takes the subject off that screen for every class. --}}
                    <fieldset class="flex flex-col gap-5 border-t border-line pt-6" aria-labelledby="subject-modules-label">
                        <div class="flex items-baseline justify-between gap-3">
                            <p id="subject-modules-label" class="t-overline text-ink-muted">{{ __('Show this subject in') }}</p>
                            <span class="flex shrink-0 gap-3">
                                <button type="button" wire:click="allModules(true)" class="t-label text-sm text-copper-text transition-colors hover:text-ink">{{ __('All') }}</button>
                                <button type="button" wire:click="allModules(false)" class="t-label text-sm text-ink-muted transition-colors hover:text-ink">{{ __('None') }}</button>
                            </span>
                        </div>

                        @foreach ($moduleGroups as $group => $modules)
                            <div class="flex flex-col gap-3">
                                <p class="text-sm font-medium text-ink-soft">{{ $group }}</p>
                                @foreach ($modules as $code => $module)
                                    <label class="flex items-start gap-3 text-body leading-6 text-ink" wire:key="module-{{ $code }}">
                                        <input
                                            type="checkbox"
                                            value="{{ $code }}"
                                            wire:model.live="form.modules"
                                            class="mt-1 h-4 w-4 shrink-0 accent-copper"
                                        />
                                        <span class="flex flex-col">
                                            <span>{{ $module['label'] }}</span>
                                            <span class="font-mono text-sm leading-4 tracking-[0.06em] text-ink-muted">{{ $module['helper'] }}</span>
                                        </span>
                                    </label>
                                @endforeach
                            </div>
                        @endforeach

                        @error('form.modules.*')
                            <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error">{{ $message }}</p>
                        @enderror

                        @if (($form['modules'] ?? []) === [])
                            <p class="border-l-[3px] border-l-warning bg-warning-fill px-3 py-2 text-sm text-warning">
                                {{ __('Ticked nowhere, the subject exists but no screen will list it.') }}
                            </p>
                        @endif
                    </fieldset>

                    <div class="flex flex-col gap-3 sm:flex-row">
                        <x-button wire:click="save" wire:loading.attr="disabled" wire:target="save">{{ $editing ? __('Save subject') : __('Add subject') }}</x-button>
                        <x-button variant="ghost" wire:click="resetForm">{{ __('Cancel') }}</x-button>
                    </div>
                </div>
                </x-card>
            @endif
        </aside>
    </div>

    @unless ($showForm)
        <x-card :title="__('Marks and passing')" tone="raised" accent="ink">
            <p class="max-w-4xl text-body leading-6 text-ink-soft">
                {{ __('A subject keeps one number: the percentage it takes to pass. What each paper is marked out of — theory, practical, internal — is set with each exam, because a unit test and the annual exam mark the same subject differently.') }}
            </p>
            <p class="mt-4 max-w-4xl text-body leading-6 text-ink-soft">
                {{ __('Pass marks are optional. Leave them blank for a subject that is examined but does not decide whether a child passes — common for a school’s own subjects.') }}
            </p>
            <p class="mt-4 max-w-4xl text-body leading-6 text-ink-soft">
                {{ __('Result decides what teachers enter and what the report card shows: marks; a grade given directly; or marks entered and printed as the grade they fall in. Only the admin and the principal can change it.') }}
            </p>
            <p class="mt-4 max-w-4xl text-body leading-6 text-ink-soft">
                {{ __('“Show this subject in” decides which screens list it — the timetable, the marks register, the report card, the library. A school’s own subject stays off the transfer certificate unless you tick it.') }}
            </p>
            <p class="mt-4 max-w-4xl text-body leading-6 text-ink-soft">
                {{ __('A subject that runs in a class cannot be deleted — take it off the class first, so nobody loses a marksheet column without deciding to.') }}
            </p>
        </x-card>
    @endunless


    @if ($confirming)
        <div class="fixed inset-0 z-50 flex items-end justify-center p-4 sm:items-center" style="background-color: var(--overlay-scrim);" wire:key="confirm-{{ $confirming->id }}">
            <div class="w-full max-w-md border border-line-strong bg-surface-raised p-6" role="alertdialog" aria-modal="true" aria-labelledby="subject-confirm-title">
                <h2 id="subject-confirm-title" class="t-title text-xl">{{ __('Remove this subject?') }}</h2>
                <p class="mt-4 text-body leading-6 text-ink-soft">
                    {{ __('":name" will be removed. This is refused while any class still runs it.', ['name' => $confirming->name]) }}
                </p>
                <div class="mt-8 flex flex-col gap-3 sm:flex-row sm:justify-end">
                    <x-button variant="ghost" wire:click="$set('confirmingDelete', null)">{{ __('Cancel') }}</x-button>
                    <x-button variant="danger" wire:click="delete">{{ __('Remove') }}</x-button>
                </div>
            </div>
        </div>
    @endif
</div>

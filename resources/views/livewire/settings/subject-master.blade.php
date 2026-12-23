<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Subjects')"
        :subtitle="__('What the school teaches, whether each subject is examined as theory, practical or both, and where it shows.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            @if (! $showForm && Gate::allows('subjects.manage:add'))
                <x-button variant="ghost" @click="$dispatch('open-subject-import')" data-guide="import-subjects" dusk="import-subjects">{{ __('Import from Excel') }}</x-button>
                <x-button wire:click="startAdding" data-guide="add-subject">{{ __('Add subject') }}</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    @can('subjects.manage:add')
        <livewire:settings.subject-import />
    @endcan

    <x-guide id="subjects" :steps="$guides['page']" />

    {{-- The table keeps the whole width; Add and Edit open in a drawer, as
         a student's Quick edit does (owner, 2026-11-10). --}}
    <div class="grid grid-cols-1 gap-10">

        <section class="flex min-w-0 flex-col gap-6">
            {{-- Every section of the page is a white card with a coloured top
                 rule - the dashboard's card (x-card tone="raised"). --}}
            <x-card :title="__('Subjects')" tone="raised" accent="copper" data-guide="subject-list">
            {{-- Whose subject it is. Most private schools teach a few the board
                 never prescribed, and those are worth finding on their own. --}}
            @if ($counts['all'] > 0)
                <div class="mb-5 flex flex-col gap-4 border-b border-line-soft pb-5 xl:flex-row xl:items-end xl:gap-6" data-guide="subject-tools">
                <div class="flex w-full shrink-0 border border-line-strong bg-surface-raised sm:w-fit" role="group" aria-label="{{ __('Show subjects') }}">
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

                {{-- The filters share the rest of the row evenly. --}}
                <div class="grid min-w-0 flex-1 grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <div class="min-w-0">
                    <x-form.select name="examined" :label="__('Examined as')" keyed wire:model.live="examined" :placeholder="__('All')" :options="$examTypes" />
                </div>
                <div class="min-w-0">
                    <x-form.select name="subjectType" :label="__('Subject type')" keyed wire:model.live="subjectType" :placeholder="__('All')"
                        :options="['normal' => __('Normal subject'), 'optional' => __('Optional subject')]" />
                </div>
                <div class="min-w-0">
                    <x-form.select name="resultFilter" :label="__('Result')" keyed wire:model.live="resultFilter" :placeholder="__('All')" :options="$results" />
                </div>

                {{-- Name, short name or code; works with the filters beside it. --}}
                <div class="min-w-0">
                    <x-form.field name="search" :label="__('Search')" :placeholder="__('Subject name, code or teacher')" wire:model.live.debounce.300ms="search" />
                </div>
                </div>
                </div>
            @endif

            @if ($counts['all'] === 0)
                <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-10">
                    <p class="t-overline text-ink-muted">{{ __('Nothing here') }}</p>
                    @can('subjects.manage:add')
                        <p class="max-w-xl text-lead leading-7 text-ink-soft">
                            {{ __('No subjects yet. Add the ones the school teaches, then put each on the classes that run it.') }}
                        </p>
                        <div class="flex flex-wrap gap-3">
                            <x-button size="sm" wire:click="startAdding">{{ __('Add subject') }}</x-button>
                            <x-button size="sm" variant="ghost" @click="$dispatch('open-subject-import')">{{ __('Import from Excel') }}</x-button>
                        </div>
                    @else
                        <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('No subjects have been set up for this school.') }}</p>
                    @endcan
                </div>
            @elseif ($subjects->isEmpty() && ($examined !== '' || $subjectType !== '' || $resultFilter !== ''))
                <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
                    <p class="t-overline text-ink-muted">{{ __('No match') }}</p>
                    <p class="text-body leading-6 text-ink-soft">{{ __('No subject fits these filters.') }}</p>
                    <x-button size="sm" variant="ghost" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                </div>
            @elseif ($subjects->isEmpty() && trim($search) !== '')
                <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
                    <p class="t-overline text-ink-muted">{{ __('No match') }}</p>
                    <p class="text-body leading-6 text-ink-soft">{{ __('No subject’s name or code has “:q” in it.', ['q' => trim($search)]) }}</p>
                    <x-button size="sm" variant="ghost" wire:click="$set('search', '')">{{ __('Clear the search') }}</x-button>
                </div>
            @elseif ($subjects->isEmpty())
                <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
                    <p class="t-overline text-ink-muted">{{ __('None of these yet') }}</p>
                    <p class="text-body leading-6 text-ink-soft">
                        {{ $filter === 'SCHOOL'
                            ? (Gate::allows('subjects.manage:add')
                                ? __('Subjects the school teaches on its own — Moral Science, GK, Abacus, Robotics — go here. Add one and choose “School’s own”.')
                                : __('Subjects the school teaches on its own — Moral Science, GK, Abacus, Robotics — show here.'))
                            : __('No :board subjects yet.', ['board' => $board]) }}
                    </p>
                    @can('subjects.manage:add')
                        <x-button size="sm" wire:click="startAdding">{{ __('Add subject') }}</x-button>
                    @endcan
                </div>
            @else
                <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                    <table class="w-full min-w-[56rem] border-collapse text-body" data-stack data-pin>
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Subject') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Examined as') }}</th>
                                <th class="t-overline px-4 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Result') }}</th>
                                <th class="t-overline px-4 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Shown in') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Classes') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Teachers') }}</th>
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
                                            @if ($subject->is_elective)
                                                <span class="t-overline bg-copper px-1.5 py-0.5 whitespace-nowrap text-ink-invert">{{ __('Optional') }}</span>
                                            @endif
                                        </span>
                                        <span class="block font-mono text-sm tracking-[0.06em] text-ink-muted">
                                            {{ $subject->tag() }}
                                            @if ($subject->short_name) &middot; {{ $subject->short_name }} @endif
                                            @if ($subject->lookupLabel('kind_code')) &middot; {{ $subject->lookupLabel('kind_code') }} @endif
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
                                             pass. Number or Grade, so a radio group: both choices show at a
                                             glance, and it fits a phone's column where a switch did not.
                                             Changing it here is an edit of the subject as well. An old
                                             Grade-only or Marks -> grade subject reads as Grade. --}}
                                        @php $resultNow = $resultTypes->codeFor($subject->result_code, $subject->result_as); @endphp
                                        @if (Gate::allows('subjects.result') && Gate::allows('subjects.manage:edit'))
                                            <fieldset wire:key="result-{{ $subject->id }}-{{ $subject->result_code }}" class="flex flex-col gap-1.5" @if ($loop->first) data-guide="subject-result" @endif>
                                                <legend class="sr-only">{{ __('Result for :subject', ['subject' => $subject->name]) }}</legend>
                                                @foreach ($results as $mode => $label)
                                                    @php $on = $resultNow === $mode; @endphp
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
                                            <span class="t-overline border border-line px-2 py-1 whitespace-nowrap text-ink-soft">{{ $results[$resultNow] ?? $subject->resultLabel() }}</span>
                                        @endif

                                        @if ($subject->gradeScale)
                                            <span class="mt-2 block text-sm text-ink-muted">{{ __('Scale: :name', ['name' => $subject->gradeScale->name]) }}</span>
                                        @endif

                                        @if ($subject->entersMarks())
                                            <span class="t-num mt-2 block text-sm whitespace-nowrap text-ink-muted">{{ $subject->passLabel() }}</span>
                                        @endif
                                    </td>

                                    <td class="px-4 py-4 align-top text-sm leading-5 text-ink-soft" data-label="{{ __('Shown in') }}">
                                        <span class="block max-w-[14rem]">{{ $subject->modulesSummary() }}</span>
                                    </td>

                                    {{-- The count opens its classes, to tick on and off. --}}
                                    <td class="px-4 py-4 align-top" data-label="{{ __('Classes') }}" @if ($loop->first) data-guide="subject-classes" @endif>
                                        <x-button size="sm" variant="ghost" wire:click="select({{ $subject->id }})" :active="$selected?->id === $subject->id"
                                            class="t-num cursor-pointer gap-1.5 whitespace-nowrap"
                                            title="{{ __('Classes that run :subject', ['subject' => $subject->name]) }}"
                                            aria-label="{{ trans_choice('{0}:subject is on no class - choose classes|{1}:subject is on 1 class - change classes|[2,*]:subject is on :count classes - change classes', $subject->school_classes_count, ['subject' => $subject->name, 'count' => $subject->school_classes_count]) }}">
                                            {{ $subject->school_classes_count }}
                                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M3 8h10M9 4l4 4-4 4" /></svg>
                                        </x-button>
                                    </td>

                                    {{-- How many teach it this session; the count opens the names and class-sections. --}}
                                    <td class="px-4 py-4 align-top text-sm leading-5" data-label="{{ __('Teachers') }}">
                                        @php $teacherCount = $teachers->get($subject->id, collect())->count(); @endphp
                                        @if ($teacherCount > 0)
                                            <x-button size="sm" variant="ghost" wire:click="showTeachers({{ $subject->id }})" :active="$teachersOf?->id === $subject->id"
                                                class="t-num cursor-pointer gap-1.5 whitespace-nowrap"
                                                title="{{ __('Teachers of :subject', ['subject' => $subject->name]) }}"
                                                aria-label="{{ trans_choice('{1}:subject has 1 teacher - see who|[2,*]:subject has :count teachers - see who', $teacherCount, ['subject' => $subject->name, 'count' => $teacherCount]) }}">
                                                {{ $teacherCount }}
                                                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M3 8h10M9 4l4 4-4 4" /></svg>
                                            </x-button>
                                        @else
                                            <span class="text-ink-muted">{{ __('Not assigned') }}</span>
                                        @endif
                                    </td>

                                    <td class="px-6 py-4 align-top" data-cell="actions" @if ($loop->first) data-guide="subject-actions" @endif>
                                        {{-- One menu, not a row of buttons: active/inactive
                                             is a checkbox in the edit panel already. --}}
                                        <div class="flex items-center justify-end">
                                            <x-row-actions :actions="[
                                                ['label' => $selected?->id === $subject->id ? __('Close classes') : __('Classes'), 'click' => 'select('.$subject->id.')', 'active' => $selected?->id === $subject->id],
                                                ['label' => __('Edit'), 'click' => 'edit('.$subject->id.')', 'active' => $editing === $subject->id, 'can' => 'subjects.manage:edit'],
                                                ['label' => __('Delete'), 'click' => '$set(\'confirmingDelete\', '.$subject->id.')', 'danger' => true, 'can' => 'subjects.manage:delete'],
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
            {{-- Opened from a subject's class count: every class, one tick each,
                 saved as it is ticked. All and None put it on or take it off
                 every class at once. --}}
            @if ($selected)
                @php
                    $canTick = Gate::allows('subjects.manage:edit');
                    $on = $classes->filter(fn ($c) => $c->subjects->contains('id', $selected->id))->count();
                @endphp
                <x-drawer wire:key="subject-classes-drawer" close="closeClasses" :label="__('Classes that run :subject', ['subject' => $selected->name])">
                    <x-slot:header>
                        <p class="t-overline text-ink-muted">{{ __('Classes that run') }}</p>
                        <h2 class="truncate pt-1 text-xl leading-7 font-medium text-ink">{{ $selected->name }} <x-subject-tag :subject="$selected" /></h2>
                        <p class="t-num pt-1 text-sm text-ink-muted" data-guide="sc-head">{{ $selected->code }} · {{ __(':on of :total classes', ['on' => $on, 'total' => $classes->count()]) }}</p>
                        <div class="mt-3">
                            <x-button @click="$dispatch('guide-start', { id: 'subjects-classes' })" variant="ghost" size="sm" dusk="show-me-how-subjects-classes">{{ __('Show me how') }}</x-button>
                        </div>
                    </x-slot:header>

                    <x-guide id="subjects-classes" :steps="$guides['classes']" :only="true" />

                    <div class="flex flex-col gap-5 px-6 py-5" wire:key="classes-{{ $selected->id }}-{{ $revision }}">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <p class="text-sm text-ink-muted">{{ $canTick ? __('Tick the classes that teach it. Each tick saves.') : __('The classes that teach it.') }}</p>
                            @if ($canTick)
                                <span class="flex gap-4" data-guide="sc-all">
                                    <button type="button" wire:click="allClassesFor(true)" class="t-label text-copper-text transition-colors hover:text-copper">{{ __('All') }}</button>
                                    <button type="button" wire:click="allClassesFor(false)"
                                        wire:confirm="{{ __('Take :subject off every class?', ['subject' => $selected->name]) }}" data-confirm-label="{{ __('Take off every class') }}" data-confirm-danger
                                        class="t-label text-ink-muted transition-colors hover:text-ink">{{ __('None') }}</button>
                                </span>
                            @endif
                        </div>

                        @if ($canTick)
                            <p class="-mt-3 text-sm text-ink-muted">{{ __('Untick a section if this subject is not taught there.') }}</p>
                        @endif

                        {{-- A ticked class lists its sections under it (class and section
                             stay two things). No limit stored = every section ticked. --}}
                        <div class="grid grid-cols-2 items-start gap-2 sm:grid-cols-3" data-guide="sc-ticks">
                            @foreach ($classes as $class)
                                @php
                                    $assigned = $class->subjects->contains('id', $selected->id);
                                    $limit = $limits[$class->id] ?? null;
                                @endphp
                                <div wire:key="class-{{ $class->id }}-{{ $revision }}" @class([
                                    'flex flex-col border transition-colors',
                                    'border-copper bg-surface-tint' => $assigned,
                                    'border-line hover:border-line-strong' => ! $assigned,
                                ])>
                                    <label @class([
                                        'flex items-center gap-2.5 px-3 py-2.5 text-body',
                                        'cursor-pointer' => $canTick,
                                        'text-ink' => $assigned,
                                        'text-ink-soft' => ! $assigned,
                                    ])>
                                        <input
                                            type="checkbox"
                                            class="h-4 w-4 shrink-0 accent-copper"
                                            @if ($canTick) wire:click="toggleClass({{ $class->id }})" @endif
                                            @checked($assigned)
                                            @disabled(! $canTick)
                                            dusk="class-tick-{{ $class->id }}"
                                        >
                                        <span class="truncate">{{ $class->name }}</span>
                                    </label>

                                    @if ($assigned && $class->sections->count() > 1)
                                        <div class="flex flex-wrap gap-x-3 gap-y-1.5 border-t border-line px-3 py-2" @if ($loop->first) data-guide="sc-sections" @endif>
                                            @foreach ($class->sections as $section)
                                                @php $taught = $limit === null || in_array($section->id, $limit, true); @endphp
                                                <label @class(['flex items-center gap-1.5 text-sm', 'cursor-pointer' => $canTick, 'text-ink' => $taught, 'text-ink-muted' => ! $taught])>
                                                    <input
                                                        type="checkbox"
                                                        class="h-3.5 w-3.5 shrink-0 accent-copper"
                                                        aria-label="{{ __(':class section :section', ['class' => $class->name, 'section' => $section->name]) }}"
                                                        @if ($canTick) wire:click="toggleSection({{ $class->id }}, {{ $section->id }})" wire:loading.attr="disabled" wire:target="toggleSection, toggleClass" @endif
                                                        @checked($taught)
                                                        @disabled(! $canTick)
                                                        dusk="section-tick-{{ $class->id }}-{{ $section->id }}"
                                                    >
                                                    <span>{{ $section->name }}</span>
                                                </label>
                                            @endforeach
                                        </div>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </div>
                </x-drawer>
            @endif
        </section>

            @if ($showForm)
                <x-drawer wire:key="subject-form-drawer" close="resetForm" :label="$editing ? __('Edit subject') : __('Add subject')">
                <x-slot:header>
                    <div class="flex items-center gap-4">
                        <div class="min-w-0 flex-1">
                            <p class="t-overline text-ink-muted">{{ $editing ? __('Edit subject') : __('Add subject') }}</p>
                            <h2 class="truncate pt-1 text-xl leading-7 font-medium text-ink">{{ trim((string) ($form['name'] ?? '')) !== '' ? $form['name'] : __('New subject') }}</h2>
                            <p class="pt-2 text-sm text-ink-soft">{{ __('How the subject is examined and where it shows.') }}</p>
                        </div>
                        <x-button @click="$dispatch('guide-start', { id: 'subjects-form' })" variant="ghost" size="sm" class="shrink-0" dusk="show-me-how-subjects-form">{{ __('Show me how') }}</x-button>
                    </div>
                </x-slot:header>
                <x-guide id="subjects-form" :steps="$guides['form']" :only="true" />

                {{-- Laid out for the drawer's width (owner, 2026-11-10): sections
                     with a rule under each heading, as on a student's Quick
                     edit, fields side by side on a wide screen. --}}
                <div class="flex flex-col gap-10">
                    <p class="text-sm leading-6 text-ink-muted">
                        {{ __('What each paper is marked out of, and its pass marks, are set with each exam.') }}
                    </p>

                    {{-- Every choice below is a list the school manages under
                         Settings → Lists → Subjects: rename the values, add
                         your own. --}}
                    <x-fieldset :title="__('The subject')" :columns="3" data-guide="sbf-names">
                        <div class="flex flex-col gap-4 sm:col-span-2 xl:col-span-3">
                        <div data-guide="sbf-source">
                        <x-form.radio-group
                            name="form.source_code"
                            :label="__('Whose subject')"
                            :options="$sources"
                            :helper="__('School’s own: taught by choice, not by the board — Moral Science, GK, Abacus')"
                            required
                            wire:model.live="form.source_code"
                        />
                        </div>
                        @if ($canManageLists)
                            <a href="{{ route('settings.lists', ['type' => 'subject_source']) }}" wire:navigate class="t-label -mt-2 inline-flex w-fit items-center gap-1.5 text-sm text-ink-muted transition-colors hover:text-copper">
                                {{ __('Manage this list') }}
                                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M3 8h10M9 4l4 4-4 4" /></svg>
                            </a>
                        @endif
                        </div>
                        <div class="sm:col-span-2 xl:col-span-3">
                        <x-form.radio-group
                            name="form.is_elective"
                            :label="__('Subject type')"
                            keyed
                            :options="['0' => __('Normal subject'), '1' => __('Optional subject')]"
                            :helper="__('Normal: every student of the class has it. Optional: only students who choose it have it.')"
                            required
                            wire:model="form.is_elective"
                        />
                        </div>
                        <x-form.field name="form.name" :label="__('Name')" required :helper="__('As it appears on the timetable')" wire:model="form.name" />
                        <x-form.field name="form.code" :label="__('Code')" required :helper="__('Short and stable — SCI, SOC_SCI. Reports use it')" wire:model="form.code" />
                        <x-form.field name="form.short_name" :label="__('Short name')" :helper="__('For the marksheet column, where the full name will not fit')" wire:model="form.short_name" />
                    </x-fieldset>

                    <x-fieldset :title="__('How it is examined')" :note="__('Each category prints as its own section of the report card.')" :columns="3">
                        <div class="flex flex-col gap-4">
                        <div data-guide="sbf-exam">
                        <x-form.select lookup="subject_exam_type" name="form.exam_type_code" :label="__('Examined as')" :options="$types" :keyed="true" required wire:model.live="form.exam_type_code" />
                        </div>
                        @if ($canManageLists)
                            <a href="{{ route('settings.lists', ['type' => 'subject_exam_type']) }}" wire:navigate class="t-label -mt-2 inline-flex w-fit items-center gap-1.5 text-sm text-ink-muted transition-colors hover:text-copper">
                                {{ __('Manage this list') }}
                                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M3 8h10M9 4l4 4-4 4" /></svg>
                            </a>
                        @endif
                        </div>
                        <div class="flex flex-col gap-2" data-guide="sbf-kind">
                            <x-form.select
                                name="form.kind_code"
                                :label="__('Subject category')"
                                :options="$kinds"
                                :keyed="true"
                                required
                                :helper="__('Each category prints as its own section of the report card')"
                                wire:model.live="form.kind_code"
                            />

                            @if ($canManageLists)
                                {{-- A new category is an Add on Lists. --}}
                                @if ($addingKind && Gate::allows('settings.lists:add'))
                                    <div class="flex flex-col gap-5 border-l-[3px] border-l-amber bg-surface-sunk p-4" wire:key="add-kind">
                                        <p class="t-overline text-copper-text">{{ __('New subject category') }}</p>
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
                                            :label="__('New subjects start as')"
                                            :options="['MARKS' => __('Marks'), 'GRADE' => __('Grade')]"
                                            required
                                            :helper="__('The category prints as its own section of the report card')"
                                            wire:model="kindForm.maps_to"
                                        />
                                        <div class="flex flex-wrap gap-2">
                                            <x-button size="sm" wire:click="addKind" wire:loading.attr="disabled" wire:target="addKind">{{ __('Add category') }}</x-button>
                                            <x-button size="sm" variant="ghost" wire:click="cancelKind">{{ __('Cancel') }}</x-button>
                                        </div>
                                    </div>
                                @else
                                    <div class="flex flex-wrap items-center gap-x-5 gap-y-1">
                                        @can('settings.lists:add')
                                            <button type="button" wire:click="startAddingKind" class="t-label inline-flex items-center gap-1.5 text-copper-text transition-colors hover:text-copper">
                                                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.75" class="h-3.5 w-3.5" aria-hidden="true"><path d="M8 3v10M3 8h10" /></svg>
                                                {{ __('Add a category') }}
                                            </button>
                                        @endcan
                                        <a href="{{ route('settings.lists', ['type' => 'subject_kind']) }}" wire:navigate class="t-label inline-flex items-center gap-1.5 text-ink-muted transition-colors hover:text-copper">
                                            {{ __('Manage categories') }}
                                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M3 8h10M9 4l4 4-4 4" /></svg>
                                        </a>
                                    </div>
                                @endif
                            @endif
                        </div>
                        <div class="flex flex-col gap-4">
                        @can('subjects.result')
                            <div data-guide="sbf-result" class="flex flex-col gap-3">
                                <x-form.radio-group name="form.result_code" :label="__('Result as')" :options="$results" :keyed="true" required
                                    :helper="$graded ? __('The report card prints a grade') : __('The report card prints the marks')" wire:model.live="form.result_code" />
                                @if ($canManageLists)
                                    <a href="{{ route('settings.lists', ['type' => 'subject_result']) }}" wire:navigate class="t-label inline-flex w-fit items-center gap-1.5 text-sm text-ink-muted transition-colors hover:text-copper">
                                        {{ __('Manage this list') }}
                                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M3 8h10M9 4l4 4-4 4" /></svg>
                                    </a>
                                @endif
                            </div>
                            <div data-guide="sbf-scale" class="flex flex-col gap-3">
                                <x-form.select name="form.grade_scale_id" :label="__('Grade scale')" :options="$scaleOptions" :keyed="true" :placeholder="__('None')"
                                    :helper="$graded ? __('Marks typed turn into this scale’s grades; letters are picked from it') : __('Optional: the grade printed beside the marks. Empty: the total scale')"
                                    wire:model="form.grade_scale_id" />
                                @can('exams.grades')
                                    <a href="{{ route('exams.grades') }}" wire:navigate class="t-label inline-flex w-fit items-center gap-1.5 text-sm text-ink-muted transition-colors hover:text-copper">
                                        {{ __('Grade scales') }}
                                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M3 8h10M9 4l4 4-4 4" /></svg>
                                    </a>
                                @endcan
                            </div>
                        @else
                            <p class="flex flex-col gap-1">
                                <span class="t-overline text-ink-muted">{{ __('Result as') }}</span>
                                <span class="text-body text-ink">{{ $results[$form['result_code'] ?? ''] ?? '' }}</span>
                                <span class="text-sm text-ink-muted">{{ __('Set by the admin or principal') }}</span>
                            </p>
                            <p class="flex flex-col gap-1">
                                <span class="t-overline text-ink-muted">{{ __('Grade scale') }}</span>
                                <span class="text-body text-ink">{{ $scaleOptions[$form['grade_scale_id'] ?? ''] ?? __('None') }}</span>
                            </p>
                        @endcan
                        </div>
                    </x-fieldset>

                    <x-fieldset :title="__('Choices')" :columns="3" data-guide="sbf-ticks">
                        @unless ($graded)
                            <x-form.checkbox name="form.decides_pass" :label="__('Decides pass or fail')" :helper="__('Untick for a subject that never fails anybody — Moral Science, say.')" wire:model.live="form.decides_pass" />
                        @endunless
                        <x-form.checkbox name="form.is_active" :label="__('Active')" :helper="__('Untick to stop offering it on new classes')" wire:model="form.is_active" />
                    </x-fieldset>

                    @if (! $graded && ($form['decides_pass'] ?? true))
                        <div class="flex flex-col gap-5 border-t border-line pt-6" data-guide="sbf-pass">
                            <p class="t-title text-xl">{{ __('Passing') }}</p>
                            <div class="grid grid-cols-1 gap-x-8 gap-y-5 sm:grid-cols-2 xl:grid-cols-3">
                                @if ($inTheory)
                                    <x-form.field
                                        name="form.theory_pass_marks"
                                        :label="__('Theory pass marks')"
                                        inputmode="numeric"
                                        :helper="__('Marks needed in the theory — blank for none')"
                                        wire:model="form.theory_pass_marks"
                                    />
                                @endif
                                @if ($inPractical)
                                    <x-form.field
                                        name="form.practical_pass_marks"
                                        :label="__('Practical pass marks')"
                                        inputmode="numeric"
                                        :helper="__('Marks needed in the practical — blank for none')"
                                        wire:model="form.practical_pass_marks"
                                    />
                                @endif
                            </div>
                            <p class="text-sm text-ink-muted">{{ __('An exam can set its own pass marks on Marks distribution or Exam subjects; then those count instead.') }}</p>
                        </div>
                    @endif

                    <fieldset class="flex flex-col gap-5 border-t border-line pt-6" aria-labelledby="subject-modules-label" data-guide="sbf-modules">
                        <div class="flex items-baseline justify-between gap-3">
                            <p id="subject-modules-label" class="t-title text-xl">{{ __('Show this subject in') }}</p>
                            <span class="flex shrink-0 gap-3">
                                <button type="button" wire:click="allModules(true)" class="t-label text-sm text-copper-text transition-colors hover:text-ink">{{ __('All') }}</button>
                                <button type="button" wire:click="allModules(false)" class="t-label text-sm text-ink-muted transition-colors hover:text-ink">{{ __('None') }}</button>
                            </span>
                        </div>

                        <div class="grid grid-cols-1 gap-x-8 gap-y-6 sm:grid-cols-2 xl:grid-cols-3">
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
                        </div>

                        @error('form.modules.*')
                            <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error">{{ $message }}</p>
                        @enderror

                        @if (($form['modules'] ?? []) === [])
                            <p class="border-l-[3px] border-l-warning bg-warning-fill px-3 py-2 text-sm text-warning">
                                {{ __('Ticked nowhere, the subject exists but no screen will list it.') }}
                            </p>
                        @endif
                    </fieldset>

                </div>

                <x-slot:footer>
                    <div class="flex flex-col gap-3 sm:flex-row" data-guide="sbf-save">
                        <x-button wire:click="save" wire:loading.attr="disabled" wire:target="save">
                            <span wire:loading.remove wire:target="save">{{ $editing ? __('Save subject') : __('Add subject') }}</span>
                            <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                        </x-button>
                        <x-button variant="ghost" wire:click="resetForm">{{ __('Cancel') }}</x-button>
                    </div>
                </x-slot:footer>
                </x-drawer>
            @endif
    </div>

    @unless ($showForm)
        <x-card :title="__('Marks and passing')" tone="raised" accent="ink" data-guide="marks-help">
            <ul class="list-disc space-y-1 pl-5 text-body leading-6 text-ink-soft">
                <li>{{ __('Theory and practical are passed separately. Each exam can set its own pass marks.') }}</li>
                <li>{{ __('Only the admin and the principal can change Result.') }}</li>
                <li>{{ __('To delete a subject, first take it off its classes.') }}</li>
            </ul>
        </x-card>
    @endunless


    @if ($typeConfirm)
        <x-confirm
            :title="$typeConfirm['title']"
            :body="$typeConfirm['body']"
            :confirm="$typeConfirm['confirm']"
            action="confirmSave"
            cancel="cancelSave"
            variant="primary"
            dusk="type-confirm"
        />
    @endif

    @if ($sectionConfirm)
        <div wire:key="section-confirm-{{ $confirmingSection['class'] ?? 0 }}-{{ $confirmingSection['section'] ?? 0 }}">
            <x-confirm
                :title="$sectionConfirm['title']"
                :body="$sectionConfirm['body']"
                :confirm="$sectionConfirm['confirm']"
                action="confirmSection"
                cancel="cancelSection"
                variant="primary"
                dusk="section-confirm"
            />
        </div>
    @endif

    @if ($teachersOf)
        @php $canTickMarks = Gate::allows('subjects.manage:edit'); @endphp
        <div class="fixed inset-0 z-50 flex items-end justify-center p-4 sm:items-center" style="background-color: var(--overlay-scrim);" wire:key="subject-teachers-{{ $teachersOf->id }}"
            x-data x-init="$nextTick(() => $refs.cancel.focus())" x-on:keydown.escape.window="$wire.closeTeachers()">
            <div class="flex max-h-full w-full max-w-2xl flex-col border border-line-strong bg-surface-raised p-6" role="dialog" aria-modal="true" aria-labelledby="subject-teachers-title" dusk="subject-teachers">
                <h2 id="subject-teachers-title" class="t-title text-xl">{{ __('Teachers of :subject', ['subject' => $teachersOf->fullLabel()]) }}</h2>
                <p class="mt-2 text-sm leading-5 text-ink-muted">
                    {{ __('Tick who can enter marks for this subject, in the classes they teach. If nobody is ticked, every teacher of the subject and the class teachers can.') }}
                </p>
                <ul class="mt-4 min-h-0 overflow-y-auto border-y border-line">
                    @foreach ($teachers->get($teachersOf->id, collect()) as $teacher)
                        <li class="border-b border-line-soft last:border-0" wire:key="mark-staff-{{ $teachersOf->id }}-{{ $teacher['id'] }}">
                            <label @class(['flex items-start gap-3 py-3', 'cursor-pointer' => $canTickMarks])>
                                <input type="checkbox" value="{{ $teacher['id'] }}" wire:model="markStaff" @disabled(! $canTickMarks)
                                    class="mt-1 h-4 w-4 shrink-0 accent-copper" dusk="mark-staff-{{ $teacher['id'] }}">
                                <span class="min-w-0">
                                    <span class="block font-medium text-ink">{{ $teacher['name'] }}</span>
                                    @if ($teacher['sections'] !== '')
                                        <span class="block pt-0.5 text-sm leading-5 text-ink-muted">{{ $teacher['sections'] }}</span>
                                    @endif
                                </span>
                            </label>
                        </li>
                    @endforeach
                </ul>
                <div class="mt-6 flex flex-col gap-3 sm:flex-row sm:justify-end">
                    <x-button variant="ghost" x-ref="cancel" wire:click="closeTeachers">{{ __('Cancel') }}</x-button>
                    @if ($canTickMarks)
                        <x-button wire:click="saveMarkStaff" wire:loading.attr="disabled" wire:target="saveMarkStaff" dusk="save-mark-staff">{{ __('Save') }}</x-button>
                    @endif
                </div>
            </div>
        </div>
    @endif

    @if ($confirming)
        <div class="fixed inset-0 z-50 flex items-end justify-center p-4 sm:items-center" style="background-color: var(--overlay-scrim);" wire:key="confirm-{{ $confirming->id }}">
            <div class="w-full max-w-md border border-line-strong bg-surface-raised p-6" role="alertdialog" aria-modal="true" aria-labelledby="subject-confirm-title">
                <h2 id="subject-confirm-title" class="t-title text-xl">{{ __('Remove this subject?') }}</h2>
                <p class="mt-4 text-body leading-6 text-ink-soft">
                    {{ __('":name" will be removed. This is refused while any class still runs it.', ['name' => $confirming->name]) }}
                </p>
                <div class="mt-4">
                    <x-button @click="$dispatch('guide-start', { id: 'subjects-delete' })" variant="ghost" size="sm" dusk="show-me-how-subjects-delete">{{ __('Show me how') }}</x-button>
                </div>
                <x-guide id="subjects-delete" :steps="$guides['delete']" :only="true" />
                <div class="mt-8 flex flex-col gap-3 sm:flex-row sm:justify-end">
                    <x-button variant="ghost" wire:click="$set('confirmingDelete', null)">{{ __('Cancel') }}</x-button>
                    <x-button variant="danger" wire:click="delete">{{ __('Remove') }}</x-button>
                </div>
            </div>
        </div>
    @endif
</div>

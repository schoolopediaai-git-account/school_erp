@php
    // Settings -> Permissions: a control this person cannot use is not drawn.
    $canAdd = Gate::allows('exams.grades:add');
    $canEdit = Gate::allows('exams.grades:edit');
    $canDelete = Gate::allows('exams.grades:delete');
    $editingGrade = $editIndex !== null;
    $newList = $gradeForm['scale'] === \App\Livewire\Exams\GradeScales::NEW_LIST;
    $formLocked = (bool) $formVersion?->isLocked();
    $usedBy = fn ($scale) => trans_choice('{0}Used by no subject|{1}Used by 1 subject|[2,*]Used by :count subjects', $subjectCounts[$scale->id] ?? 0, ['count' => $subjectCounts[$scale->id] ?? 0]);
    $num = fn ($v) => $v === null ? '' : rtrim(rtrim((string) $v, '0'), '.');
@endphp

<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header
        :title="__('Grade scales')"
        :subtitle="__('Each list of grades is a scale, like A – C or A1 – E. Add its grades one at a time with the Add grade form. A subject picks its scale on Settings → Subjects.')"
    >
        <x-slot:actions>
            @if ($canAdd)
                <x-button variant="ghost" wire:click="openTemplates">{{ __('Start from a ready list') }}</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    @if ($scales->isNotEmpty() && ! $total)
        <p class="border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 text-sm leading-6 text-warning">
            {{ __('No scale is used for the total yet, so totals and percentages get no grade. On a list with a % on every grade, press Use for the total.') }}
        </p>
    @endif

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-12 lg:items-start lg:gap-x-(--gutter)">
        {{-- ------------------------------------------------------ the form --}}
        @if ($canAdd || $canEdit)
            <div class="lg:col-span-4 lg:sticky lg:top-24">
                <x-card :lift="false" :title="$editingGrade ? __('Change grade') : __('Add grade')" tone="raised" accent="copper" wire:key="grade-form">
                    <form wire:submit="saveGrade" class="flex flex-col gap-5" novalidate>
                        <x-form.select name="gradeForm.scale" :label="__('Scale')" :options="$scaleOptions" :keyed="true" required
                            :disabled="$editingGrade" wire:model.live="gradeForm.scale" />

                        @if ($newList)
                            <x-form.field name="gradeForm.name" :label="__('Name of the new list')" required :helper="__('Like A – C, or Primary')" wire:model="gradeForm.name" />
                        @elseif ($formVersion && ($scales->firstWhere('id', (int) $gradeForm['scale'])?->versions->count() ?? 0) > 1)
                            <p class="text-sm text-ink-muted">{{ __('Into the version from :date', ['date' => $formVersion->effective_from->format('d/m/Y')]) }}</p>
                        @endif

                        @if ($formLocked)
                            <p class="border-l-[3px] border-l-copper bg-surface-sunk px-4 py-3 text-sm leading-6 text-ink-soft">
                                {{ __('Grades have been given on this version, so it cannot change. Open the list’s Settings and start a new version from the day the change applies.') }}
                            </p>
                        @endif

                        @error('gradeForm') <p class="border-l-[3px] border-l-error bg-error-fill px-3 py-2 text-sm text-error" role="alert">{{ $message }}</p> @enderror

                        <x-form.field name="gradeForm.grade" :label="__('Grade')" required maxlength="10" :helper="__('What the report card prints, like A1')" wire:model="gradeForm.grade" />

                        <div class="grid grid-cols-2 gap-5">
                            <x-form.field name="gradeForm.min" :label="__('Percent from')" inputmode="decimal" wire:model.live.debounce.400ms="gradeForm.min" />
                            <div class="flex flex-col gap-1">
                                <span class="t-overline text-ink-muted">{{ __('Percent to') }}</span>
                                <span class="t-num flex h-10 items-center border-b border-line text-body text-ink-soft" aria-live="polite">{{ $formTo !== '' ? $formTo : '—' }}</span>
                            </div>
                        </div>
                        <p class="-mt-3 text-sm leading-6 text-ink-muted">{{ __('Fill a % for every grade so marks turn into grades, or leave all empty to only pick them. Percent to comes from the next higher grade.') }}</p>

                        <x-form.field name="gradeForm.point" :label="__('Grade point')" inputmode="decimal" :helper="__('Optional, like 10 or 9.5')" wire:model="gradeForm.point" />
                        <x-form.field name="gradeForm.remark" :label="__('Description')" maxlength="80" :helper="__('The words beside it, like Excellent')" wire:model="gradeForm.remark" />
                        <x-form.checkbox name="gradeForm.fail" :label="__('Not passed')" :helper="__('Tick for a grade that means the student did not pass')" wire:model="gradeForm.fail" />

                        <div class="flex flex-wrap gap-3">
                            <x-button type="submit" :disabled="$formLocked" wire:loading.attr="disabled" wire:target="saveGrade">
                                <span wire:loading.remove wire:target="saveGrade">{{ $editingGrade ? __('Save grade') : __('Add grade') }}</span>
                                <span wire:loading wire:target="saveGrade">{{ __('Saving…') }}</span>
                            </x-button>
                            @if ($editingGrade)
                                <x-button variant="ghost" type="button" wire:click="cancelGrade">{{ __('Cancel') }}</x-button>
                            @endif
                        </div>
                    </form>
                </x-card>
            </div>
        @endif

        {{-- ----------------------------------------------------- the lists --}}
        <div @class(['flex min-w-0 flex-col gap-6', 'lg:col-span-8' => $canAdd || $canEdit, 'lg:col-span-12' => ! ($canAdd || $canEdit)])>
            @forelse ($scales as $scale)
                @php
                    $version = $shown[$scale->id] ?? null;
                    $locked = (bool) $version?->isLocked();
                    $bands = $version?->bands->values() ?? collect();
                    $lowest = $bands->last()?->min_percent;
                @endphp
                <x-card wire:key="scale-{{ $scale->id }}" :title="$scale->name" tone="raised" :accent="$scale->is_active ? 'copper' : 'stone'" :lift="false">
                    <x-slot:action>
                        <span class="flex flex-wrap items-center gap-2">
                            @if ($scale->for_total)
                                <span class="t-label bg-copper px-2 py-1 text-ink-invert">{{ __('Used for the total') }}</span>
                            @endif
                            @unless ($scale->is_active)
                                <span class="t-label bg-warning-fill px-2 py-1 text-warning">{{ __('Not in use') }}</span>
                            @endunless
                            <span class="t-label bg-surface-sunk px-2 py-1 text-ink-soft">{{ $scale->kindLabel() }}</span>
                        </span>
                    </x-slot:action>

                    <div class="flex flex-col gap-4">
                        <div class="-mt-2 flex flex-wrap items-center justify-between gap-3">
                            <p class="text-sm text-ink-muted">{{ $usedBy($scale) }}</p>
                            <span class="flex flex-wrap gap-2">
                                @if ($canEdit && ! $scale->for_total && $scale->convertsMarks() && $scale->is_active && ($complete[$scale->id] ?? false))
                                    <x-button variant="ghost" size="sm" wire:click="$set('confirmingTotal', {{ $scale->id }})">{{ __('Use for the total') }}</x-button>
                                @endif
                                <x-button variant="ghost" size="sm" wire:click="settings({{ $scale->id }})">{{ __('Settings') }}</x-button>
                            </span>
                        </div>

                        @if ($scale->versions->count() > 1)
                            <div class="flex flex-wrap items-center gap-2" role="group" aria-label="{{ __('Versions of :name', ['name' => $scale->name]) }}">
                                <span class="t-overline text-ink-muted">{{ __('Version') }}</span>
                                @foreach ($scale->versions as $v)
                                    <x-button variant="ghost" size="sm" :active="$v->id === $version?->id" wire:click="pickVersion({{ $scale->id }}, {{ $v->id }})" wire:key="v-{{ $v->id }}">
                                        {{ __('From :date', ['date' => $v->effective_from->format('d/m/Y')]) }}@if ($v->isLocked()) · {{ __('in use') }}@endif
                                    </x-button>
                                @endforeach
                            </div>
                        @endif

                        @if ($locked)
                            <p class="text-sm leading-6 text-ink-muted">{{ __('Grades have been given on this version, so it is read-only. To change it, start a new version in Settings.') }}</p>
                        @endif

                        @if ($bands->isEmpty())
                            <p class="border-l-[3px] border-l-warning bg-warning-fill px-3 py-2 text-sm text-warning">{{ __('No grades yet. Pick this list in the Add grade form and add its grades.') }}</p>
                        @else
                            @if ($lowest !== null && (float) $lowest > 0)
                                <p class="border-l-[3px] border-l-warning bg-warning-fill px-3 py-2 text-sm text-warning">
                                    {{ __('Marks below :min % get no grade yet. Add a grade that starts at 0.', ['min' => $num($lowest)]) }}
                                </p>
                            @endif
                            <div class="overflow-x-auto">
                                <table class="w-full border-collapse text-body" data-stack data-pin="2">
                                    <thead>
                                        <tr class="bg-surface-sunk text-left">
                                            <th class="t-overline w-12 px-3 py-2 font-medium text-ink-muted">{{ __('Sl') }}</th>
                                            <th class="t-overline px-3 py-2 font-medium text-ink-muted">{{ __('Grade') }}</th>
                                            <th class="t-overline px-3 py-2 font-medium text-ink-muted">{{ __('Grade point') }}</th>
                                            <th class="t-overline px-3 py-2 font-medium whitespace-nowrap text-ink-muted">{{ __('Percent') }}</th>
                                            <th class="t-overline px-3 py-2 font-medium text-ink-muted">{{ __('Description') }}</th>
                                            @if (! $locked && ($canEdit || $canDelete))
                                                <th class="px-3 py-2"><span class="sr-only">{{ __('Actions') }}</span></th>
                                            @endif
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($bands as $i => $band)
                                            <tr wire:key="band-{{ $version->id }}-{{ $i }}" @class([
                                                'border-b border-line-soft',
                                                'bg-surface-tint' => $editVersion === $version->id && $editIndex === $i,
                                            ])>
                                                <td class="t-num px-3 py-2.5 text-ink-muted" data-label="{{ __('Sl') }}">{{ $i + 1 }}</td>
                                                <td class="px-3 py-2.5 font-medium text-ink" data-label="{{ __('Grade') }}">
                                                    {{ $band->grade }}
                                                    @if ($band->is_fail)
                                                        <span class="t-label ml-2 bg-error-fill px-1.5 py-0.5 text-error">{{ __('Not passed') }}</span>
                                                    @endif
                                                </td>
                                                <td class="t-num px-3 py-2.5 text-ink-soft" data-label="{{ __('Grade point') }}">{{ $num($band->grade_point) ?: '—' }}</td>
                                                <td class="t-num px-3 py-2.5 whitespace-nowrap text-ink-soft" data-label="{{ __('Percent') }}">{{ ($ranges[$scale->id][$i] ?? '') ?: __('Picked') }}</td>
                                                <td class="px-3 py-2.5 text-ink-soft" data-label="{{ __('Description') }}">{{ $band->remark ?: '—' }}</td>
                                                @if (! $locked && ($canEdit || $canDelete))
                                                    <td class="px-3 py-2.5 text-right whitespace-nowrap" data-cell="actions">
                                                        <span class="inline-flex gap-3">
                                                            @if ($canEdit)
                                                                <button type="button" wire:click="editGrade({{ $version->id }}, {{ $i }})" class="t-label text-sm text-copper-text transition-colors hover:text-ink">{{ __('Edit') }}</button>
                                                            @endif
                                                            @if ($canDelete)
                                                                <button type="button" wire:click="confirmRemoveGrade({{ $version->id }}, {{ $i }})" class="t-label text-sm text-error transition-colors hover:text-ink">{{ __('Remove') }}</button>
                                                            @endif
                                                        </span>
                                                    </td>
                                                @endif
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                </x-card>
            @empty
                <div class="flex flex-col items-start gap-4 border border-dashed border-line bg-surface-raised px-6 py-10">
                    <p class="t-overline text-ink-muted">{{ __('No scales yet') }}</p>
                    <p class="text-body leading-6 text-ink-soft">
                        {{ __('Type the first grade in the Add grade form to start a new list, or start from a ready list and change it.') }}
                    </p>
                    @if ($canAdd)
                        <x-button variant="ghost" size="sm" wire:click="openTemplates">{{ __('Start from a ready list') }}</x-button>
                    @endif
                </div>
            @endforelse
        </div>
    </div>

    {{-- ------------------------------------------------- ready lists drawer --}}
    @if ($showTemplates && $canAdd)
        <x-drawer wire:key="grade-templates-drawer" close="closeTemplates" :label="__('Start from a ready list')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Grade scales') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Start from a ready list') }}</h2>
                <p class="pt-2 text-sm text-ink-soft">{{ __('A ready list is only a start. Check every grade before you use it.') }}</p>
            </x-slot:header>

            <fieldset class="flex flex-col gap-3">
                <legend class="sr-only">{{ __('Ready lists') }}</legend>
                <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
                    @foreach ($templates as $key => $t)
                        <label wire:key="template-{{ $key }}" @class([
                            'flex cursor-pointer flex-col gap-2 border border-l-[3px] p-4 transition-colors',
                            'border-copper border-l-copper bg-surface-tint' => $template === $key,
                            'border-line border-l-line-strong hover:border-copper' => $template !== $key,
                        ])>
                            <span class="flex items-start gap-3">
                                <input type="radio" value="{{ $key }}" wire:model.live="template" class="mt-1 h-4 w-4 shrink-0 accent-copper" />
                                <span class="min-w-0">
                                    <span class="block font-medium text-ink">{{ __($t['name']) }}</span>
                                    <span class="block text-sm leading-5 text-ink-muted">{{ __($t['note']) }}</span>
                                </span>
                            </span>
                            <span class="flex flex-wrap gap-1 pl-7">
                                @foreach ($t['bands'] as $band)
                                    <span class="t-num border border-line px-1.5 py-0.5 text-sm text-ink-soft">
                                        {{ $band['grade'] }}@isset($band['min']) <span class="text-ink-muted">{{ $band['min'] }}%</span>@endisset
                                    </span>
                                @endforeach
                            </span>
                        </label>
                    @endforeach
                </div>
                @error('template') <p class="text-sm text-error" role="alert">{{ $message }}</p> @enderror
            </fieldset>

            <x-slot:footer>
                <x-button wire:click="createFromTemplate" wire:loading.attr="disabled" wire:target="createFromTemplate">{{ __('Add this list') }}</x-button>
                <x-button variant="ghost" wire:click="closeTemplates">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif

    {{-- ------------------------------------------------ list settings drawer --}}
    @if ($settingsScale)
        @php $settingsVersion = $shown[$settingsScale->id] ?? null; @endphp
        <x-drawer wire:key="grade-settings-drawer" close="closeSettings" :label="__('Settings of :name', ['name' => $settingsScale->name])">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Scale settings') }}</p>
                <h2 class="truncate pt-1 text-xl leading-7 font-medium text-ink">{{ $settingsScale->name }}</h2>
                <p class="pt-2 text-sm text-ink-soft">{{ $usedBy($settingsScale) }}@if ($settingsSubjects->isNotEmpty()): {{ $settingsSubjects->pluck('name')->unique()->implode(', ') }}@endif</p>
            </x-slot:header>

            <div class="grid grid-cols-1 gap-8 lg:grid-cols-12 lg:gap-x-(--gutter)">
                <section class="flex flex-col gap-5 lg:col-span-6">
                    <p class="t-title text-xl">{{ __('Name') }}</p>
                    <fieldset @disabled(! $canEdit) class="flex min-w-0 flex-col gap-5">
                        <x-form.field name="scaleForm.name" :label="__('Name')" required wire:model="scaleForm.name" />
                        <x-form.checkbox name="scaleForm.active" :label="__('In use')" :helper="__('Untick to stop grading with it; grades already given stay')" wire:model="scaleForm.active" />
                    </fieldset>
                    <div class="flex flex-wrap gap-3">
                        @if ($canEdit)
                            <x-button variant="ghost" wire:click="saveScale" wire:loading.attr="disabled" wire:target="saveScale">{{ __('Save') }}</x-button>
                        @endif
                        @if ($canDelete)
                            <x-button variant="ghost-danger" wire:click="$set('confirmingDelete', {{ $settingsScale->id }})">{{ __('Delete scale') }}</x-button>
                        @endif
                    </div>

                    <div class="flex flex-col gap-3 border-t border-line-soft pt-5">
                        <p class="t-overline text-ink-muted">{{ __('Used for the total') }}</p>
                        @if ($settingsScale->for_total)
                            <p class="text-body text-ink">{{ __('Yes. This scale grades the total.') }}</p>
                        @elseif ($settingsScale->convertsMarks() && ($complete[$settingsScale->id] ?? false))
                            @if ($canEdit)
                                <div><x-button variant="ghost" size="sm" wire:click="$set('confirmingTotal', {{ $settingsScale->id }})">{{ __('Use for the total') }}</x-button></div>
                            @else
                                <p class="text-body text-ink-soft">{{ __('No') }}</p>
                            @endif
                        @else
                            <p class="text-body text-ink-soft">{{ __('Not possible yet: every grade needs a %, and the lowest must start at 0.') }}</p>
                        @endif
                        <p class="text-sm leading-6 text-ink-muted">{{ __('Grades the total and percentage on report cards') }}</p>
                    </div>
                </section>

                <section class="flex flex-col gap-5 lg:col-span-6">
                    <p class="t-title text-xl">{{ __('Versions') }}</p>
                    <ul class="flex flex-col divide-y divide-line-soft border-y border-line-soft">
                        @foreach ($settingsScale->versions as $v)
                            <li class="flex flex-wrap items-center justify-between gap-3 py-3" wire:key="sv-{{ $v->id }}">
                                <span class="text-body text-ink">
                                    {{ __('From :date', ['date' => $v->effective_from->format('d/m/Y')]) }}
                                    @if ($v->isLocked()) <span class="t-label ml-2 bg-surface-sunk px-1.5 py-0.5 text-ink-soft">{{ __('in use') }}</span> @endif
                                    @if ($v->reference) <span class="block text-sm text-ink-muted">{{ $v->reference }}</span> @endif
                                </span>
                                @if ($canDelete && ! $v->isLocked() && $settingsScale->versions->count() > 1)
                                    <button type="button" wire:click="$set('confirmingVersion', {{ $v->id }})" class="t-label text-sm text-error transition-colors hover:text-ink">{{ __('Remove') }}</button>
                                @endif
                            </li>
                        @endforeach
                    </ul>

                    @if ($canAdd)
                        <div class="flex flex-col gap-4">
                            <p class="t-overline text-ink-muted">{{ __('New version') }}</p>
                            <p class="text-sm leading-6 text-ink-muted">{{ __('When the grades change. Exams from this day on use the new version; earlier ones keep theirs. It starts as a copy; change its grades with the Add grade form.') }}</p>
                            <x-form.date name="newVersion.effective_from" :label="__('Applies from')" :value="$newVersionFrom" wire:model="newVersionFrom" />
                            <x-form.field name="newVersion.reference" :label="__('Reference')" :helper="__('Where the change comes from, like a circular number')" wire:model="newVersionReference" />
                            <div>
                                <x-button variant="ghost" wire:click="newVersion" wire:loading.attr="disabled" wire:target="newVersion">{{ __('Start new version') }}</x-button>
                            </div>
                        </div>
                    @endif
                </section>
            </div>

            <x-slot:footer>
                <x-button variant="ghost" wire:click="closeSettings">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif

    {{-- ------------------------------------------------------------ confirms --}}
    @if ($removingBand && $canDelete)
        <x-confirm
            :title="__('Remove grade :grade?', ['grade' => $removingBand->grade])"
            :body="__('Grade :grade comes off this list. Grades already given stay as they were.', ['grade' => $removingBand->grade])"
            :confirm="__('Remove grade')"
            action="removeGrade"
            cancel="cancelRemoveGrade"
        />
    @endif

    @if ($confirming && $canDelete)
        <x-confirm
            :title="__('Remove this scale?')"
            :body="__('“:name” and all its versions will be removed. This is refused once anybody has been graded on it, or while a subject or the total uses it.', ['name' => $confirming->name])"
            :confirm="__('Remove')"
            action="delete"
            cancel="$set('confirmingDelete', null)"
        />
    @endif

    @if ($confirmingVersionRow && $canDelete)
        <x-confirm
            :title="__('Remove this version?')"
            :body="__('The version from :date and its grades will be removed. Exams then use the version before it.', ['date' => $confirmingVersionRow->effective_from->format('d/m/Y')])"
            :confirm="__('Remove version')"
            action="deleteVersion"
            cancel="$set('confirmingVersion', null)"
        />
    @endif

    @if ($confirmingTotalScale && $canEdit)
        <x-confirm
            variant="primary"
            :title="__('Use “:name” for the total?', ['name' => $confirmingTotalScale->name])"
            :body="$total
                ? __('Totals and percentages on report cards will be graded on “:name” instead of “:old”.', ['name' => $confirmingTotalScale->name, 'old' => $total->name])
                : __('Totals and percentages on report cards will be graded on “:name”.', ['name' => $confirmingTotalScale->name])"
            :confirm="__('Use for the total')"
            action="useForTotal"
            cancel="$set('confirmingTotal', null)"
        />
    @endif
</div>

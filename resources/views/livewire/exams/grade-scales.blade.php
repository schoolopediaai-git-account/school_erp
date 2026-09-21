@php
    // "Scholastic · Class VI, Class VII" - where a scale applies, in words.
    $usesLabel = function ($scale) use ($partIds, $classes) {
        if ($scale->uses->isEmpty()) {
            return __('Not used yet');
        }

        $parts = $scale->uses->pluck('report_card_part_id')->filter()->unique()->map(fn ($id) => $partIds[$id] ?? $scale->uses->firstWhere('report_card_part_id', $id)?->part?->name)->filter();
        $names = $classes->whereIn('id', $scale->uses->pluck('school_class_id')->filter()->unique())->pluck('name');

        return collect([
            $parts->isEmpty() ? __('Every part') : $parts->implode(', '),
            $names->isEmpty() ? __('every class') : $names->implode(', '),
        ])->implode(' · ');
    };
    $marks = $selected?->convertsMarks();
    $locked = (bool) $version?->isLocked();
@endphp

<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header
        :title="__('Grade scales')"
        :subtitle="__('The grades a subject can get, and where each scale applies. A scale keeps every version it has had, so a marksheet made on an old one never changes.')"
    >
        <x-slot:actions>
            @unless ($adding)
                <x-button wire:click="startAdding">{{ __('Add scale') }}</x-button>
            @endunless
        </x-slot:actions>
    </x-page-header>

    {{-- ---------------------------------------------------------- adding --}}
    @if ($adding)
        <x-card :lift="false" :title="__('Add a grade scale')" tone="raised" accent="amber" wire:key="adding">
            <div class="flex flex-col gap-6">
                <div class="border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 text-sm leading-6 text-warning">
                    {{ __('Templates are the common reading of each scheme, not a verified rule. Check every grade against your board’s current circular before you use the scale.') }}
                </div>

                <fieldset class="flex flex-col gap-3">
                    <legend class="t-overline mb-2 text-ink-muted">{{ __('Start from a template') }}</legend>
                    <div class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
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
                                            {{ $band['grade'] }}@isset($band['min']) <span class="text-ink-muted">{{ $band['min'] }}</span>@endisset
                                        </span>
                                    @endforeach
                                </span>
                            </label>
                        @endforeach
                    </div>
                    @error('template') <p class="font-mono text-sm tracking-[0.06em] text-error">{{ $message }}</p> @enderror
                    <div>
                        <x-button wire:click="createFromTemplate" wire:loading.attr="disabled" wire:target="createFromTemplate">{{ __('Add from this template') }}</x-button>
                    </div>
                </fieldset>

                <fieldset class="flex flex-col gap-4 border-t border-line-soft pt-6">
                    <legend class="t-overline mb-2 text-ink-muted">{{ __('Or start from nothing') }}</legend>
                    <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                        <x-form.field name="blank.name" :label="__('Name')" :helper="__('Scholastic, Co-scholastic, Primary')" wire:model="blank.name" />
                        <x-form.radio-group name="blank.kind" :label="__('How grades are given')" :options="$kinds" wire:model="blank.kind" />
                    </div>
                    <div class="flex flex-wrap gap-3">
                        <x-button variant="ghost" wire:click="createBlank" wire:loading.attr="disabled" wire:target="createBlank">{{ __('Add empty scale') }}</x-button>
                        <x-button variant="ghost" wire:click="cancelAdding">{{ __('Cancel') }}</x-button>
                    </div>
                </fieldset>
            </div>
        </x-card>
    @endif

    {{-- ------------------------------------------------------------ editor --}}
    @if ($selected)
        <x-card :lift="false" :title="$selected->name" tone="raised" accent="copper" wire:key="editor-{{ $selected->id }}-{{ $versionId }}">
            <x-slot:action>
                <span class="flex items-center gap-3">
                    <span class="t-label bg-surface-sunk px-2 py-1 text-ink-soft">{{ $selected->kindLabel() }}</span>
                    <x-button variant="ghost" size="sm" wire:click="close">{{ __('Close') }}</x-button>
                </span>
            </x-slot:action>

            <div class="grid grid-cols-1 gap-8 xl:grid-cols-[minmax(0,1fr)_22rem]">
                {{-- Bands of the chosen version --}}
                <section class="flex min-w-0 flex-col gap-5" aria-label="{{ __('Grades') }}">
                    <div class="flex flex-wrap items-end justify-between gap-3">
                        <div class="flex flex-col gap-2">
                            <p class="t-overline text-ink-muted">{{ __('Version') }}</p>
                            <div class="flex flex-wrap gap-2" role="group" aria-label="{{ __('Versions') }}">
                                @foreach ($selected->versions as $v)
                                    <x-button variant="ghost" size="sm" :active="$v->id === $versionId" wire:click="pickVersion({{ $v->id }})" wire:key="v-{{ $v->id }}">
                                        {{ __('From :date', ['date' => $v->effective_from->format('d/m/Y')]) }}
                                        @if ($v->isLocked()) · {{ __('in use') }} @endif
                                    </x-button>
                                @endforeach
                            </div>
                        </div>
                        @if ($version && ! $locked && $selected->versions->count() > 1)
                            <button type="button" wire:click="deleteVersion({{ $version->id }})" wire:confirm="{{ __('Remove this version?') }}"
                                class="t-label text-sm text-ink-muted transition-colors hover:text-error">{{ __('Remove this version') }}</button>
                        @endif
                    </div>

                    @if ($locked)
                        <p class="border-l-[3px] border-l-copper bg-surface-sunk px-4 py-3 text-sm leading-6 text-ink-soft">
                            {{ __('Grades have been given on this version, so it is read-only. To change a grade, start a new version from the day the change applies.') }}
                        </p>
                    @endif

                    <div class="overflow-x-auto">
                        <table class="w-full border-collapse text-body md:min-w-[34rem]" data-stack data-pin="1">
                            <thead>
                                <tr class="bg-surface-sunk text-left">
                                    <th class="t-overline px-3 py-2 font-medium text-ink-muted">{{ __('Grade') }}</th>
                                    @if ($marks)
                                        <th class="t-overline px-3 py-2 font-medium whitespace-nowrap text-ink-muted">{{ __('From %') }}</th>
                                    @endif
                                    <th class="t-overline px-3 py-2 font-medium whitespace-nowrap text-ink-muted">{{ __('Grade point') }}</th>
                                    <th class="t-overline px-3 py-2 font-medium text-ink-muted">{{ __('Remark') }}</th>
                                    <th class="t-overline px-3 py-2 font-medium whitespace-nowrap text-ink-muted">{{ __('Not passed') }}</th>
                                    <th class="px-3 py-2"><span class="sr-only">{{ __('Remove') }}</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($bands as $i => $band)
                                    <tr wire:key="band-{{ $versionId }}-{{ $i }}" class="border-b border-line-soft align-top">
                                        <td class="px-3 py-2" data-label="{{ __('Grade') }}">
                                            <input type="text" wire:model="bands.{{ $i }}.grade" maxlength="10" @disabled($locked)
                                                class="u-input h-10 w-20 font-medium" aria-label="{{ __('Grade') }}" />
                                            @error("bands.$i.grade") <p class="mt-1 text-sm text-error">{{ $message }}</p> @enderror
                                        </td>
                                        @if ($marks)
                                            <td class="px-3 py-2" data-label="{{ __('From %') }}">
                                                <input type="text" inputmode="decimal" wire:model="bands.{{ $i }}.min" @disabled($locked)
                                                    class="u-input t-num h-10 w-20" aria-label="{{ __('From %') }}" />
                                                @error("bands.$i.min") <p class="mt-1 text-sm text-error">{{ $message }}</p> @enderror
                                            </td>
                                        @endif
                                        <td class="px-3 py-2" data-label="{{ __('Grade point') }}">
                                            <input type="text" inputmode="decimal" wire:model="bands.{{ $i }}.point" @disabled($locked)
                                                class="u-input t-num h-10 w-20" aria-label="{{ __('Grade point') }}" />
                                            @error("bands.$i.point") <p class="mt-1 text-sm text-error">{{ $message }}</p> @enderror
                                        </td>
                                        <td class="px-3 py-2" data-label="{{ __('Remark') }}">
                                            <input type="text" wire:model="bands.{{ $i }}.remark" maxlength="80" @disabled($locked)
                                                class="u-input h-10 w-full min-w-[10rem]" aria-label="{{ __('Remark') }}" />
                                        </td>
                                        <td class="px-3 py-2 md:text-center" data-label="{{ __('Not passed') }}">
                                            <input type="checkbox" wire:model="bands.{{ $i }}.fail" @disabled($locked)
                                                class="h-4 w-4 accent-copper md:mt-3" aria-label="{{ __('Not passed') }}" />
                                        </td>
                                        <td class="px-3 py-2 text-right" data-cell="actions">
                                            @unless ($locked)
                                                <button type="button" wire:click="removeBand({{ $i }})" class="t-label text-sm text-ink-muted transition-colors hover:text-error md:mt-2.5">{{ __('Remove') }}</button>
                                            @endunless
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    @error('bands') <p class="border-l-[3px] border-l-error bg-error-fill px-3 py-2 text-sm text-error">{{ $message }}</p> @enderror

                    @if ($marks)
                        <p class="text-sm leading-6 text-ink-muted">{{ __('A grade runs from its percentage up to the next one. 90.5% is below a grade that starts at 91. The lowest grade starts at 0.') }}</p>
                    @endif

                    @unless ($locked)
                        <div class="flex flex-col gap-4 border-t border-line-soft pt-5">
                            <x-form.field name="reference" :label="__('Reference')" :helper="__('The circular or decision this version follows — CBSE Acad-05/2017, principal’s note of 2 April')" wire:model="reference" />
                            <div class="flex flex-wrap gap-3">
                                <x-button wire:click="saveBands" wire:loading.attr="disabled" wire:target="saveBands">{{ __('Save grades') }}</x-button>
                                <x-button variant="ghost" wire:click="addBand">{{ __('Add a grade') }}</x-button>
                            </div>
                        </div>
                    @elseif ($version?->reference)
                        <p class="text-sm text-ink-muted">{{ __('Reference: :ref', ['ref' => $version->reference]) }}</p>
                    @endunless
                </section>

                {{-- The scale itself: name, where it applies, a new version --}}
                <aside class="flex flex-col gap-6 xl:border-l xl:border-line-soft xl:pl-8">
                    <div class="flex flex-col gap-5">
                        <x-form.field name="scaleForm.name" :label="__('Name')" required wire:model="scaleForm.name" />
                        <x-form.checkbox name="scaleForm.active" :label="__('In use')" :helper="__('Untick to stop grading with it; grades already given stay')" wire:model="scaleForm.active" />

                        <fieldset class="flex flex-col gap-2">
                            <legend class="t-overline mb-1 text-ink-muted">{{ __('Subject categories') }}</legend>
                            <p class="text-sm text-ink-muted">{{ __('None ticked: every part') }}</p>
                            @foreach ($partIds as $id => $label)
                                <label class="flex items-center gap-2 text-body text-ink" wire:key="part-{{ $id }}">
                                    <input type="checkbox" value="{{ $id }}" wire:model="scaleForm.parts" class="h-4 w-4 accent-copper" />
                                    {{ $label }}
                                </label>
                            @endforeach
                        </fieldset>

                        <fieldset class="flex flex-col gap-2">
                            <legend class="t-overline mb-1 text-ink-muted">{{ __('Classes') }}</legend>
                            <p class="text-sm text-ink-muted">{{ __('None ticked: every class') }}</p>
                            <div class="grid grid-cols-2 gap-x-4 gap-y-2">
                                @foreach ($classes as $schoolClass)
                                    <label class="flex items-center gap-2 text-body text-ink" wire:key="class-{{ $schoolClass->id }}">
                                        <input type="checkbox" value="{{ $schoolClass->id }}" wire:model="scaleForm.classes" class="h-4 w-4 accent-copper" />
                                        {{ $schoolClass->name }}
                                    </label>
                                @endforeach
                            </div>
                        </fieldset>

                        <div class="flex flex-wrap gap-3">
                            <x-button variant="ghost" wire:click="saveScale" wire:loading.attr="disabled" wire:target="saveScale">{{ __('Save scale') }}</x-button>
                            <x-button variant="ghost-danger" wire:click="$set('confirmingDelete', {{ $selected->id }})">{{ __('Delete') }}</x-button>
                        </div>
                    </div>

                    <div class="flex flex-col gap-4 border-t border-line-soft pt-6">
                        <p class="t-overline text-ink-muted">{{ __('New version') }}</p>
                        <p class="text-sm leading-6 text-ink-muted">{{ __('When the board changes its grades. Exams from this day on use the new version; earlier ones keep theirs.') }}</p>
                        <x-form.date name="newVersion.effective_from" :label="__('Applies from')" :value="$newVersionFrom" wire:model="newVersionFrom" />
                        <x-form.field name="newVersion.reference" :label="__('Reference')" wire:model="newVersionReference" />
                        <div>
                            <x-button variant="ghost" wire:click="newVersion" wire:loading.attr="disabled" wire:target="newVersion">{{ __('Start new version') }}</x-button>
                        </div>
                    </div>
                </aside>
            </div>
        </x-card>
    @endif

    {{-- -------------------------------------------------------------- list --}}
    @if ($scales->isEmpty() && ! $adding)
        <div class="flex flex-col items-start gap-4 border border-dashed border-line bg-surface-raised px-6 py-10">
            <p class="t-overline text-ink-muted">{{ __('No scales yet') }}</p>
            <p class="max-w-2xl text-body leading-6 text-ink-soft">
                {{ __('Subjects shown as a grade, and subjects graded directly, need a scale. Start from your board’s template and check it against the current circular.') }}
            </p>
            <x-button size="sm" wire:click="startAdding">{{ __('Add scale') }}</x-button>
        </div>
    @else
        <div class="grid grid-cols-1 gap-6 xl:grid-cols-2 xl:items-start">
            @foreach ($scales as $scale)
                @php $current = $scale->currentVersion(); @endphp
                <x-card wire:key="scale-{{ $scale->id }}" :title="$scale->name" tone="raised" :accent="$scale->is_active ? 'copper' : 'stone'" class="u-lift">
                    <x-slot:action>
                        <span class="flex flex-wrap items-center gap-2">
                            @unless ($scale->is_active)
                                <span class="t-label bg-warning-fill px-2 py-1 text-warning">{{ __('Not in use') }}</span>
                            @endunless
                            <span class="t-label bg-surface-sunk px-2 py-1 text-ink-soft">{{ $scale->kindLabel() }}</span>
                        </span>
                    </x-slot:action>

                    <div class="flex flex-col gap-4">
                        <p class="-mt-2 text-sm text-ink-muted">{{ $usesLabel($scale) }}</p>

                        @if ($current && $current->bands->isNotEmpty())
                            <div class="flex flex-wrap gap-2">
                                @foreach ($current->bands as $band)
                                    <span @class([
                                        'flex flex-col border px-2.5 py-1.5',
                                        'border-error bg-error-fill' => $band->is_fail,
                                        'border-line' => ! $band->is_fail,
                                    ]) title="{{ $band->remark }}">
                                        <span class="font-medium text-ink">{{ $band->grade }}</span>
                                        @if ($band->min_percent !== null)
                                            <span class="t-num text-sm text-ink-muted">{{ rtrim(rtrim((string) $band->min_percent, '0'), '.') }}%+</span>
                                        @endif
                                    </span>
                                @endforeach
                            </div>
                        @else
                            <p class="border-l-[3px] border-l-warning bg-warning-fill px-3 py-2 text-sm text-warning">{{ __('No grades yet — it grades nothing until it has some.') }}</p>
                        @endif

                        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line-soft pt-4">
                            <span class="t-num text-sm text-ink-muted">
                                {{ trans_choice('{1}1 version|[2,*]:count versions', $scale->versions->count(), ['count' => $scale->versions->count()]) }}
                                @if ($current) · {{ __('from :date', ['date' => $current->effective_from->format('d/m/Y')]) }} @endif
                            </span>
                            <x-button variant="ghost" size="sm" :active="$scaleId === $scale->id" wire:click="open({{ $scale->id }})">{{ __('Edit') }}</x-button>
                        </div>
                    </div>
                </x-card>
            @endforeach
        </div>
    @endif

    @if ($confirming)
        <x-confirm
            :title="__('Remove this scale?')"
            :body="__('“:name” and all its versions will be removed. This is refused once anybody has been graded on it.', ['name' => $confirming->name])"
            :confirm="__('Remove')"
            action="delete"
            cancel="$set('confirmingDelete', null)"
        />
    @endif
</div>

{{-- Who a notice is for: one of the four staff groups, or chosen people -
     roles, single members of staff and single students (whose parents read
     it), in any mix. The owner's words: a notice can go to one student, one
     member of staff, or by role, and to many of each. --}}
@php
    $custom = ($form['audience'] ?? null) === \App\Models\Notice::CUSTOM;
    $parts = collect([
        $byClass && $chosenClasses ? trans_choice('{0}No students in the ticked classes|{1}Classes: 1 student (their parents)|[2,*]Classes: :count students (their parents)', $classReach, ['count' => number_format($classReach)]) : null,
        $custom && count($chosenRoles) ? trans_choice('{1}1 role|[2,*]:count roles', count($chosenRoles), ['count' => count($chosenRoles)]) : null,
        $custom && count($chosenStaff) ? trans_choice('{1}1 staff|[2,*]:count staff', count($chosenStaff), ['count' => count($chosenStaff)]) : null,
        ! $byClass && count($chosenStudents) ? trans_choice('{1}1 student (their parents)|[2,*]:count students (their parents)', count($chosenStudents), ['count' => count($chosenStudents)]) : null,
    ])->filter();
@endphp

<div class="flex flex-col gap-5 border-t border-line-soft pt-5">
    <x-form.radio-group
        name="form.audience"
        wire:model.live="form.audience"
        :label="__('Who is it for')"
        :options="[
            'ALL' => __('All staff'),
            'TEACHING' => __('Teaching staff'),
            'OFFICE' => __('Office staff'),
            'HEADS' => __('Heads only'),
            \App\Livewire\Communication\NoticeBoard::CLASSES => __('Classes'),
            \App\Livewire\Communication\NoticeBoard::STUDENTS => __('Filter students'),
            \App\Models\Notice::CUSTOM => __('Chosen people'),
        ]"
        :helper="$custom || $byClass || $filtering ? null : __('The first four reach staff only. To reach parents, choose Classes, Filter students or Chosen people.')"
    />

    @if ($byClass || $filtering)
        <div class="flex flex-col gap-6 border-l-[3px] border-l-copper py-1 pl-3 sm:pl-5" wire:key="notice-{{ $byClass ? 'classes' : 'filter' }}">
            <p class="text-body text-ink" aria-live="polite">
                <span class="t-overline mr-2 text-ink-muted">{{ __('Will reach') }}</span>
                @if ($parts->isNotEmpty())
                    <span class="t-num font-medium">{{ $parts->implode(' · ') }}</span>
                @else
                    <span class="text-ink-muted">{{ $byClass ? __('Nobody yet. Tick a class or a section below.') : __('Nobody yet. Choose filters below, then add students.') }}</span>
                @endif
            </p>

            @if ($byClass)
                <div class="flex flex-col gap-3">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <p class="text-sm text-ink-muted">{{ __('Tick a class for all its sections, or only the sections you want.') }}</p>
                        <x-button size="sm" variant="ghost" wire:click="tickAllClasses" dusk="tick-all-classes">{{ count(array_filter($chosenClasses, fn ($k) => ! str_contains($k, ':'))) === count($classList) ? __('Unselect all') : __('Tick all classes') }}</x-button>
                    </div>
                    <div class="grid grid-cols-1 gap-3 lg:grid-cols-2">
                        @foreach ($classList as $class)
                            @php $whole = in_array((string) $class['id'], $chosenClasses, true); @endphp
                            <div class="flex flex-col gap-2 border border-line bg-surface-raised px-3 py-2" wire:key="class-{{ $class['id'] }}">
                                <label class="flex cursor-pointer items-center gap-2 text-body font-medium text-ink">
                                    <input type="checkbox" value="{{ $class['id'] }}" wire:model.live="chosenClasses" class="h-4 w-4 shrink-0 accent-copper" dusk="class-{{ $class['id'] }}" />
                                    <span class="min-w-0 flex-1">{{ $class['name'] }}</span>
                                    <span class="t-num text-sm text-ink-muted">{{ trans_choice('{1}1 student|[2,*]:count students', $class['students'], ['count' => $class['students']]) }}</span>
                                </label>
                                @if ($class['sections'])
                                    <div class="flex flex-wrap gap-x-5 gap-y-2 pl-6">
                                        @foreach ($class['sections'] as $section)
                                            <label class="flex cursor-pointer items-center gap-2 text-sm text-ink-soft" wire:key="class-{{ $class['id'] }}-{{ $section['id'] }}-{{ $whole ? 'all' : 'one' }}">
                                                @if ($whole)
                                                    <input type="checkbox" checked disabled class="h-4 w-4 shrink-0 accent-copper" />
                                                @else
                                                    <input type="checkbox" value="{{ $class['id'] }}:{{ $section['id'] }}" wire:model.live="chosenClasses" class="h-4 w-4 shrink-0 accent-copper" dusk="class-{{ $class['id'] }}-{{ $section['id'] }}" />
                                                @endif
                                                <span>{{ $section['name'] }} <span class="t-num text-ink-muted">({{ $section['students'] }})</span></span>
                                            </label>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>
            @else
                <x-form.people-picker
                    name="notice-filter"
                    split
                    :label="__('Students')"
                    search="studentSearch"
                    :term="$studentSearch"
                    :results="$studentResults"
                    :total="$studentTotal"
                    :more="$studentMore"
                    :chosen="$chosenStudents"
                    :open="$filtersOn || mb_strlen(trim($studentSearch)) >= 2"
                    add="addStudent"
                    remove="removeStudent"
                    clear="clearStudents"
                    add-all="addAllStudents"
                    :noun="__('students')"
                    :placeholder="__('Name or admission number…')"
                    :helper="__('Add one student, or Add all found. Change the filters and add more: those already added stay.')"
                >
                    <div class="flex flex-wrap items-end gap-3">
                        <div class="w-full sm:w-44"><x-form.multi-pick name="filter-class" :label="__('Class')" :options="$classes" :placeholder="__('All classes')" :all-label="__('Tick every class')" wire:model="filterClasses" :live="true" dusk="filter-class" /></div>
                        {{-- Drawn again for other classes: its sections and its ticks start over. --}}
                        <div class="w-full sm:w-44" wire:key="filter-sections-{{ implode('-', $filterClasses) ?: 'none' }}">
                            <x-form.multi-pick name="filter-section" :label="__('Section')" :options="$filterSectionList" :placeholder="$filterClasses ? __('All sections') : __('Pick a class first')" :all-label="__('Tick every section')" wire:model="filterSections" :live="true" dusk="filter-section" />
                        </div>
                        <div class="w-full sm:w-44"><x-form.select name="filter-rte" :label="__('RTE')" :options="['YES' => __('RTE only'), 'NO' => __('Not RTE')]" :placeholder="__('All')" wire:model.live="studentRte" /></div>
                        @if ($canLate)
                            <label class="flex h-10 items-center gap-2 text-body text-ink">
                                <input type="checkbox" wire:model.live="studentLate" class="h-4 w-4 accent-copper" dusk="filter-late" />
                                <span>{{ __('Only with late fees') }}</span>
                            </label>
                        @endif
                    </div>
                </x-form.people-picker>
            @endif

            @error('form.recipients')
                <p role="alert" class="font-mono text-sm leading-4 tracking-[0.06em] text-error">{{ $message }}</p>
            @enderror
        </div>
    @endif

    @if ($custom)
        <div class="flex flex-col gap-6 border-l-[3px] border-l-copper py-1 pl-3 sm:pl-5" wire:key="notice-recipients">
            {{-- What it adds up to, said before anything is saved. --}}
            <p class="text-body text-ink" aria-live="polite">
                <span class="t-overline mr-2 text-ink-muted">{{ __('Will reach') }}</span>
                @if ($parts->isNotEmpty())
                    <span class="t-num font-medium">{{ $parts->implode(' · ') }}</span>
                @else
                    <span class="text-ink-muted">{{ __('Nobody yet. Tick a role, or add staff or students below.') }}</span>
                @endif
            </p>

            {{-- Roles: a short list, so every one is on show as a toggle. --}}
            <fieldset class="flex flex-col gap-2">
                <legend class="t-overline pb-2 text-ink-muted">{{ __('Roles') }}</legend>
                <div class="flex flex-wrap gap-2">
                    @forelse ($roles as $role)
                        <label wire:key="role-{{ $role['id'] }}"
                            class="inline-flex min-h-10 cursor-pointer items-center gap-2 border border-line bg-surface-raised px-3 py-1.5 text-body text-ink transition-colors hover:border-copper has-checked:border-copper has-checked:bg-surface-tint has-focus-visible:outline-2 has-focus-visible:outline-copper">
                            <input type="checkbox" value="{{ $role['id'] }}" wire:model.live="chosenRoles" class="h-4 w-4 shrink-0 accent-copper" />
                            <span>{{ $role['name'] }}</span>
                            @if (($role['code'] ?? null) === 'parent')
                                <span class="font-mono text-sm tracking-[0.06em] text-ink-muted">{{ __('every parent') }}</span>
                            @endif
                        </label>
                    @empty
                        <p class="text-body text-ink-muted">{{ __('No roles are set up yet.') }}</p>
                    @endforelse
                </div>
            </fieldset>

            <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                <x-form.people-picker
                    name="notice-staff"
                    :label="__('Staff')"
                    search="staffSearch"
                    :term="$staffSearch"
                    :results="$staffResults"
                    :chosen="$chosenStaff"
                    :open="mb_strlen(trim($staffSearch)) >= 2"
                    add="addStaff"
                    remove="removeStaff"
                    clear="clearStaff"
                    :noun="__('staff')"
                    :placeholder="__('Name, employee code or mobile…')"
                    :helper="__('Type two letters or more, then pick. Each one you add is told.')"
                />

                <x-form.people-picker
                    name="notice-students"
                    :label="__('Students')"
                    search="studentSearch"
                    :term="$studentSearch"
                    :results="$studentResults"
                    :total="$studentTotal"
                    :more="$studentMore"
                    :chosen="$chosenStudents"
                    :open="$studentClass || mb_strlen(trim($studentSearch)) >= 2"
                    add="addStudent"
                    remove="removeStudent"
                    clear="clearStudents"
                    add-all="addAllStudents"
                    :noun="__('students')"
                    :placeholder="__('Name or admission number…')"
                    :helper="__('A student’s notice goes to their parents. Pick a class and section to add them all at once.')"
                >
                    {{-- Class and section: always two dropdowns, never one combined list. --}}
                    <div class="grid grid-cols-2 gap-3">
                        <x-form.select name="notice-student-class" :label="__('Class')" :options="$classes" :placeholder="__('All classes')" wire:model.live="studentClass" />
                        <div wire:key="notice-sections-{{ $studentClass ?? 'none' }}">
                            <x-form.select
                                name="notice-student-section"
                                :label="__('Section')"
                                :options="$sections"
                                :placeholder="$studentClass ? __('All sections') : __('Pick a class first')"
                                :disabled="! $studentClass"
                                wire:model.live="studentSection"
                            />
                        </div>
                    </div>
                </x-form.people-picker>
            </div>

            @error('form.recipients')
                <p id="form.recipients-error" role="alert" class="font-mono text-sm leading-4 tracking-[0.06em] text-error">{{ $message }}</p>
            @enderror
        </div>
    @endif
</div>

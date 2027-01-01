{{-- One student, read without leaving the register. Everything here is
     read-only; changing anything is the Edit button, on the full form. --}}
@php
    $enrollment = $student->currentEnrollment;
    $address = collect([
        $student->permanent_address,
        $student->permanent_city,
        $student->permanent_district,
        collect([$student->lookupLabel('permanent_state_code'), $student->permanent_pin])->filter()->implode(' '),
    ])->filter()->implode(', ');
    // Where the child lives now - said only when it is somewhere else.
    $currentAddress = $student->livesElsewhere() ? collect([
        $student->current_address,
        $student->current_city,
        $student->current_district,
        collect([$student->lookupLabel('current_state_code'), $student->current_pin])->filter()->implode(' '),
    ])->filter()->implode(', ') : null;
    $flags = collect([
        __('RTE admission') => $student->is_rte,
        __('Single girl child') => $student->is_single_girl_child,
        __('Single parent') => $student->is_single_parent,
        __('CWSN') => $student->is_cwsn,
        __('Uses school transport') => $student->needs_transport,
    ])->filter()->keys();
    $age = $student->ageOnCutoff();
@endphp

<x-drawer wire:key="student-drawer" close="closeView" :label="__('Student :name', ['name' => $student->fullName()])" :wide="true">
    <x-slot:header>
        <div class="flex items-center gap-4">
            <x-student-photo :student="$student" size="md" />
            <div class="min-w-0 flex-1">
                <p class="t-overline text-ink-muted">{{ __('Adm. no') }} <span class="t-num">{{ $student->admission_no }}</span></p>
                <h2 class="truncate pt-1 text-xl leading-7 font-medium text-ink">{{ $student->fullName() }}</h2>
                <p class="flex flex-wrap items-center gap-2 pt-2">
                    <span class="text-sm text-ink-soft">{{ $enrollment?->classLabel() ?? __('Not in any class this session') }}</span>
                    <span @class([
                        't-overline px-2 py-0.5',
                        'bg-success-fill text-success' => $student->status === 'ACTIVE',
                        'bg-warning-fill text-warning' => $student->status === 'INACTIVE',
                        // Left without a TC: its own badge, so it is never read as one more status.
                        'bg-error-fill text-error' => $student->status === 'LWTC',
                        'bg-surface-sunk text-ink-muted' => ! in_array($student->status, ['ACTIVE', 'INACTIVE', 'LWTC'], true),
                    ]) @if ($student->status === 'LWTC') data-lwtc @endif>{{ $student->status === 'LWTC' ? __('LWTC') : ($student->lookupLabel('status_code') ?? __($student->status)) }}</span>
                </p>
            </div>
            @if (! empty($viewGuide))
                <x-button @click="$dispatch('guide-start', { id: 'students-list-view' })" variant="ghost" size="sm" class="shrink-0" dusk="show-me-how-view">{{ __('Show me how') }}</x-button>
            @endif
        </div>
    </x-slot:header>

    <x-guide id="students-list-view" :steps="$viewGuide ?? []" :only="true" />

    <x-drawer.section :title="__('School')">
        <x-drawer.item :label="__('Class and section')" :value="$enrollment?->classLabel()" />
        <x-drawer.item :label="__('Roll no')" :value="$enrollment?->roll_no" mono />
        <x-drawer.item :label="__('Admitted on')" :value="$student->admission_date?->format('d/m/Y')" mono />
        <x-drawer.item :label="__('Admission type')" :value="$student->lookupLabel('admission_type_code')" />
        <x-drawer.item :label="__('Stream')" :value="$enrollment?->lookupLabel('stream_code')" />
        <x-drawer.item :label="__('House')" :value="$enrollment?->lookupLabel('house_code')" />
        <x-drawer.item :label="__('Fee discount')" :value="$student->lookupLabel('concession_type_code')" />
        <x-drawer.item :label="__('Board registration no')" :value="$student->board_reg_no" mono />
        @if ($student->prev_school_name)
            <x-drawer.item :label="__('Previous school')" :value="$student->prev_school_name" wide />
        @endif

        {{-- What they chose, where a class offers a choice. Core subjects are
             the class's own list and are not repeated per student. --}}
        @php
            $chosen = $enrollment
                ? \App\Models\StudentSubject::query()
                    ->where('academic_session_id', $enrollment->academic_session_id)
                    ->where('student_id', $student->id)
                    ->with('subject')
                    ->get()
                : collect();
        @endphp
        @if ($chosen->isNotEmpty())
            <x-drawer.item :label="__('Optional subjects')" wide>
                <span class="flex flex-wrap gap-1.5">
                    @foreach ($chosen as $choice)
                        <span class="border border-line bg-surface-raised px-2 py-1">
                            {{ $choice->subject?->name }}
                            <x-subject-tag :subject="$choice->subject" />
                            @if ($choice->option_group)
                                <span class="text-ink-muted">· {{ $choice->option_group }}</span>
                            @endif
                        </span>
                    @endforeach
                </span>
            </x-drawer.item>
        @endif
        @php
            $notTaken = $enrollment
                ? array_keys(app(\App\Services\StudentSubjectService::class)->dropped((int) $enrollment->academic_session_id, [$student->id]))
                : [];
        @endphp
        @if ($notTaken !== [])
            <x-drawer.item :label="__('Normal subjects not taken')" :value="\App\Models\Subject::query()->whereKey($notTaken)->orderBy('name')->pluck('name')->implode(', ')" wide />
        @endif
    </x-drawer.section>

    <x-drawer.section :title="__('Personal')">
        <x-drawer.item :label="__('Date of birth')" :value="$student->dob ? $student->dob->format('d/m/Y').($age !== null ? ' · '.__(':n years on 31 March', ['n' => $age]) : '') : null" />
        <x-drawer.item :label="__('Gender')" :value="$student->lookupLabel('gender')" />
        <x-drawer.item :label="__('Blood group')" :value="$student->lookupLabel('blood_group')" />
        <x-drawer.item :label="__('Category')" :value="$student->lookupLabel('category_code')" />
        <x-drawer.item :label="__('Religion')" :value="$student->lookupLabel('religion_code')" />
        <x-drawer.item :label="__('Mother tongue')" :value="$student->lookupLabel('mother_tongue_code')" />
        <x-drawer.item :label="__('Nationality')" :value="$student->lookupLabel('nationality')" />
        <x-drawer.item :label="__('Place of birth')" :value="$student->place_of_birth" />
        {{-- Masked: this panel is read over a shared office screen. The full
             number is on the form. --}}
        <x-drawer.item :label="__('Aadhaar')" :value="\App\Support\Privacy\Mask::aadhaar($student->aadhaar)" mono />
        <x-drawer.item :label="__('APAAR ID')" :value="$student->apaar_id" mono />
        <x-drawer.item :label="__('PEN')" :value="$student->pen" mono />
        @if ($flags->isNotEmpty())
            <x-drawer.item :label="__('Also')" wide>
                <span class="flex flex-wrap gap-2">
                    @foreach ($flags as $flag)
                        <span class="t-overline bg-surface-tint px-2 py-1 text-copper-text">{{ $flag }}</span>
                    @endforeach
                </span>
            </x-drawer.item>
        @endif
    </x-drawer.section>

    <div data-guide="drawer-parents">
    <x-drawer.section :title="__('Parents and guardians')" cols="1">
        @if ($student->family?->code)
            <p class="text-sm text-ink-soft">
                <span class="t-overline text-ink-muted">{{ __('Parent ID') }}</span>
                <span class="t-num pl-2 font-medium text-ink">{{ $student->family->code }}</span>
            </p>
        @endif
        @forelse ($student->guardians->sortBy(fn ($g) => ['FATHER' => 0, 'MOTHER' => 1][$g->relationship] ?? 2) as $guardian)
            <div class="flex items-start gap-3 border-l-[3px] border-l-line bg-surface-alt px-4 py-3">
                <x-guardian-photo :guardian="$guardian" size="sm" />
                <div class="flex min-w-0 flex-col gap-1">
                <p class="flex flex-wrap items-center gap-2">
                    <span class="t-overline text-ink-muted">{{ __(str($guardian->relationship)->title()->toString()) }}</span>
                    @if ($guardian->is_primary_contact)
                        <span class="t-overline bg-surface-tint px-1.5 text-copper-text">{{ __('Main contact') }}</span>
                    @endif
                </p>
                <p class="text-body font-medium text-ink">{{ $guardian->name }}</p>
                <p class="flex flex-wrap gap-x-4 gap-y-1 text-sm text-ink-soft">
                    @if ($guardian->mobile)
                        <a href="tel:{{ $guardian->mobile }}" class="t-num text-copper-text underline-offset-2 hover:underline">{{ $guardian->mobile }}</a>
                    @endif
                    @if ($guardian->email)
                        <a href="mailto:{{ $guardian->email }}" class="break-all text-copper-text underline-offset-2 hover:underline">{{ $guardian->email }}</a>
                    @endif
                    @if ($guardian->occupation)
                        <span>{{ $guardian->occupation }}</span>
                    @endif
                </p>
                </div>
            </div>
        @empty
            <p class="text-sm text-ink-muted">{{ __('No parent or guardian added.') }}</p>
        @endforelse
    </x-drawer.section>
    </div>

    {{-- Brothers and sisters on the register, linked at admission. A tap
         opens theirs in this same panel. --}}
    @php $siblings = $student->siblings(); @endphp
    @if ($siblings->isNotEmpty())
        <x-drawer.section :title="__('Brothers and sisters')" cols="1">
            @foreach ($siblings as $sibling)
                <button
                    type="button"
                    wire:key="drawer-sibling-{{ $sibling->id }}"
                    wire:click="view({{ $sibling->id }})"
                    class="group flex w-full items-center gap-3 border border-line-soft px-4 py-3 text-left transition-colors duration-200 hover:border-copper hover:bg-surface-tint"
                >
                    <x-student-photo :student="$sibling" size="sm" />
                    <span class="min-w-0 flex-1">
                        <span class="block truncate text-body font-medium text-ink">{{ $sibling->fullName() }}</span>
                        <span class="block text-sm text-ink-soft">
                            <span class="t-num">{{ $sibling->admission_no }}</span>
                            · {{ $sibling->currentEnrollment?->classLabel() ?? __('Not in any class this session') }}
                        </span>
                    </span>
                    <span class="t-label shrink-0 text-sm text-ink-muted group-hover:text-copper-text">{{ __('Open') }} →</span>
                </button>
            @endforeach
        </x-drawer.section>
    @endif

    <x-drawer.section :title="__('Address and emergency')">
        <x-drawer.item :label="__('Permanent address')" :value="$address" wide />
        <x-drawer.item :label="__('Current address')" :value="$currentAddress ?? ($address !== '' ? __('Same as permanent address') : null)" wide />
        <x-drawer.item :label="__('Emergency contact')" :value="$student->emergency_name ? $student->emergency_name.($student->lookupLabel('emergency_relationship') ? ' ('.$student->lookupLabel('emergency_relationship').')' : '') : null" />
        <x-drawer.item :label="__('Emergency mobile')">
            @if ($student->emergency_mobile)
                <a href="tel:{{ $student->emergency_mobile }}" class="t-num text-copper-text underline-offset-2 hover:underline">{{ $student->emergency_mobile }}</a>
            @endif
        </x-drawer.item>
    </x-drawer.section>

    @if ($student->allergies || $student->chronic_conditions || $student->is_cwsn)
        <x-drawer.section :title="__('Health')">
            <x-drawer.item :label="__('Allergies')" :value="$student->allergies" wide />
            <x-drawer.item :label="__('Long-term illness')" :value="$student->chronic_conditions" wide />
            @if ($student->is_cwsn)
                <x-drawer.item :label="__('UDISE')" :value="$student->udid" mono />
            @endif
        </x-drawer.section>
    @endif

    <div data-guide="drawer-documents">
    <x-drawer.section :title="__('Documents')" cols="1">
        @forelse ($student->documents->sortByDesc('id')->unique('type') as $document)
            <a href="{{ $document->url() }}" target="_blank" rel="noopener" class="group flex items-center justify-between gap-3 border border-line-soft px-4 py-3 transition-colors duration-200 hover:border-copper hover:bg-surface-tint">
                <span class="text-body text-ink">{{ $document->typeLabel() }}</span>
                <span class="t-label text-sm text-ink-muted group-hover:text-copper-text">{{ strtoupper($document->extension) }} ↗</span>
            </a>
        @empty
            <p class="text-sm text-ink-muted">{{ __('No documents added yet.') }}</p>
        @endforelse
    </x-drawer.section>
    </div>

    {{-- Remove sits at the far end, red, and named: next to Edit it read as
         Cancel and got pressed as one. It still asks before it acts. --}}
    {{-- No footer at all for someone who can neither edit nor remove:
         an empty bar reads as a control that failed to load. --}}
    @php
        $canTc = ! ($isParent ?? false) && Gate::allows('students.tc');
        $canCharacter = ! ($isParent ?? false) && Gate::allows('students.character');
    @endphp
    @if (Gate::allows('students.view:edit') || $canTc || $canCharacter || (! ($isParent ?? false) && Gate::allows('students.view:delete')))
    <x-slot:footer>
        @can('students.view:edit')
            <x-button :href="route('students.edit', $student)" wire:navigate data-guide="drawer-edit">{{ __('Edit record') }}</x-button>
        @endcan
        {{-- Opens their TC - prepared from this record if there is none yet. --}}
        @if ($canTc)
            <x-button variant="ghost" :href="route('students.tc', ['student' => $student->id])" wire:navigate data-guide="drawer-tc">{{ __('Transfer certificate') }}</x-button>
        @endif
        {{-- Opens this session's certificate, or the form to issue one. --}}
        @if ($canCharacter)
            <x-button variant="ghost" :href="route('students.character', ['student' => $student->id])" wire:navigate data-guide="drawer-character">{{ __('Character certificate') }}</x-button>
        @endif
        {{-- A parent reads their child's record; removing it is the office's. --}}
        {{-- Not drawn at all without Delete: the footer can now be there for
             the TC button alone, and a hidden Remove is still a Remove. --}}
        @if (! ($isParent ?? false) && Gate::allows('students.view:delete'))
            <div class="ml-auto">
                <x-button variant="ghost-danger" wire:click="confirmDelete({{ $student->id }})" data-guide="drawer-remove"><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M2.5 4.5h11M6 4.5V3h4v1.5M4 4.5l.7 9h6.6l.7-9"/></svg> {{ __('Remove student') }}</x-button>
            </div>
        @endif
    </x-slot:footer>
    @endif
</x-drawer>

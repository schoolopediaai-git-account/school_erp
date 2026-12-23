{{-- One person, read without leaving the directory. Read-only; changing
     anything is Edit, on the full form.

     Bank details and salary are deliberately absent. This panel opens over a
     list on a shared office screen, and payroll belongs to the few who open
     the full record for it. --}}
@php
    $join = fn (...$parts) => collect($parts)->filter()->implode(', ');
    $current = $join(
        $person->current_address,
        $person->current_city,
        $person->current_district,
        collect([$person->lookupLabel('current_state_code'), $person->current_pin])->filter()->implode(' '),
    );
    $permanent = $join(
        $person->permanent_address,
        $person->permanent_city,
        $person->permanent_district,
        collect([$person->lookupLabel('permanent_state_code'), $person->permanent_pin])->filter()->implode(' '),
    );
    $experience = $person->experience_years !== null && $person->experience_years !== ''
        ? __(':n yrs', ['n' => rtrim(rtrim((string) $person->experience_years, '0'), '.')])
        : null;
@endphp

<x-drawer wire:key="staff-drawer" close="closeView" :label="__('Staff member :name', ['name' => $person->fullName()])" :wide="true">
    <x-slot:header>
        <div class="flex items-center gap-4">
            <x-person-photo :person="$person" size="md" />
            <div class="min-w-0">
                <p class="t-overline text-ink-muted">{{ __('Code') }} <span class="t-num">{{ $person->employee_code }}</span></p>
                <h2 class="truncate pt-1 text-xl leading-7 font-medium text-ink">{{ $person->fullName() }}</h2>
                <p class="flex flex-wrap items-center gap-2 pt-2">
                    <span class="text-sm text-ink-soft">{{ $person->postLabel() }}</span>
                    <span @class([
                        't-overline px-2 py-0.5 whitespace-nowrap',
                        'bg-success-fill text-success' => $person->status === 'ACTIVE',
                        'bg-warning-fill text-warning' => $person->status === 'ON_LEAVE',
                        'bg-surface-sunk text-ink-muted' => ! in_array($person->status, ['ACTIVE', 'ON_LEAVE'], true),
                    ])>{{ $person->statusLabel() }}</span>
                </p>
            </div>
        </div>
    </x-slot:header>

    <x-drawer.section :title="__('Contact')">
        <x-drawer.item :label="__('Mobile')">
            @if ($person->mobile)
                <a href="tel:{{ $person->mobile }}" class="t-num text-copper-text underline-offset-2 hover:underline">{{ $person->mobile }}</a>
            @endif
        </x-drawer.item>
        <x-drawer.item :label="__('Alternate mobile')">
            @if ($person->alternate_mobile)
                <a href="tel:{{ $person->alternate_mobile }}" class="t-num text-copper-text underline-offset-2 hover:underline">{{ $person->alternate_mobile }}</a>
            @endif
        </x-drawer.item>
        <x-drawer.item :label="__('Email')" wide>
            @if ($person->email)
                <a href="mailto:{{ $person->email }}" class="break-all text-copper-text underline-offset-2 hover:underline">{{ $person->email }}</a>
            @endif
        </x-drawer.item>
    </x-drawer.section>

    <x-drawer.section :title="__('Employment')">
        <x-drawer.item :label="__('Designation')" :value="$person->lookupLabel('designation_code')" />
        <x-drawer.item :label="__('Department')" :value="$person->lookupLabel('department_code')" />
        <x-drawer.item :label="__('Joined on')" :value="$person->joined_on ? $person->joined_on->format('d/m/Y').' · '.__(':years yrs', ['years' => $person->serviceYears()]) : null" />
        <x-drawer.item :label="__('Employment type')" :value="$person->lookupLabel('employment_type_code')" />
        <x-drawer.item :label="__('Staff type')" :value="$person->is_teaching ? __('Teaching') : __('Non-teaching')" />
        <x-drawer.item :label="__('Reports to')" :value="$person->reportsTo?->fullName()" />
        <x-drawer.item :label="__('System role')" :value="$person->role?->name" />
        @if ($person->left_on)
            <x-drawer.item :label="__('Left on')" :value="$person->left_on->format('d/m/Y')" mono />
        @endif
        @if ($person->leaving_reason)
            <x-drawer.item :label="__('Reason for leaving')" :value="$person->leaving_reason" />
        @endif
    </x-drawer.section>

    @if ($person->is_teaching)
        <x-drawer.section :title="__('Teaching')">
            <x-drawer.item :label="__('Subjects taught')" :value="$person->subjects_taught" />
            <x-drawer.item :label="__('Classes taught')" :value="$person->classes_taught" />
            <x-drawer.item :label="__('Teacher code')" :value="$person->teacher_code" mono />
            <x-drawer.item :label="__('TET')" :value="$person->is_tet_qualified ? trim(__('Qualified').' '.($person->tet_year ? '· '.$person->tet_year : '')) : __('Not qualified')" />
        </x-drawer.section>
    @endif

    <x-drawer.section :title="__('Qualifications')">
        <x-drawer.item :label="__('Highest qualification')" :value="$person->lookupLabel('highest_qualification_code')" />
        <x-drawer.item :label="__('Professional')" :value="$person->professional_qualification" />
        <x-drawer.item :label="__('Specialisation')" :value="$person->specialisation" />
        <x-drawer.item :label="__('Experience')" :value="$experience" />
        @if ($person->previous_employer)
            <x-drawer.item :label="__('Previously')" :value="trim($person->previous_designation.' · '.$person->previous_employer, ' ·')" wide />
        @endif
    </x-drawer.section>

    <x-drawer.section :title="__('Personal')">
        <x-drawer.item :label="__('Date of birth')" :value="$person->dob?->format('d/m/Y')" mono />
        <x-drawer.item :label="__('Gender')" :value="$person->lookupLabel('gender')" />
        <x-drawer.item :label="__('Blood group')" :value="$person->lookupLabel('blood_group')" />
        <x-drawer.item :label="__('Marital status')" :value="$person->lookupLabel('marital_status_code')" />
        <x-drawer.item :label="__('Father’s name')" :value="$person->father_name" />
        <x-drawer.item :label="__('Spouse’s name')" :value="$person->spouse_name" />
        {{-- Masked: read over a shared screen. The full numbers are on the form. --}}
        <x-drawer.item :label="__('Aadhaar')" :value="\App\Support\Privacy\Mask::aadhaar($person->aadhaar)" mono />
        <x-drawer.item :label="__('PAN')" :value="\App\Support\Privacy\Mask::pan($person->pan)" mono />
    </x-drawer.section>

    <x-drawer.section :title="__('Address and emergency')">
        <x-drawer.item :label="__('Current address')" :value="$current" wide />
        @if ($permanent && $permanent !== $current)
            <x-drawer.item :label="__('Permanent address')" :value="$permanent" wide />
        @endif
        <x-drawer.item :label="__('Emergency contact')" :value="$person->emergency_name ? $person->emergency_name.($person->lookupLabel('emergency_relationship') ? ' ('.$person->lookupLabel('emergency_relationship').')' : '') : null" />
        <x-drawer.item :label="__('Emergency mobile')">
            @if ($person->emergency_mobile)
                <a href="tel:{{ $person->emergency_mobile }}" class="t-num text-copper-text underline-offset-2 hover:underline">{{ $person->emergency_mobile }}</a>
            @endif
        </x-drawer.item>
    </x-drawer.section>

    <x-drawer.section :title="__('Documents')" cols="1">
        @forelse ($person->documents->sortByDesc('id')->unique('type') as $document)
            <a href="{{ $document->url() }}" target="_blank" rel="noopener" class="group flex items-center justify-between gap-3 border border-line-soft px-4 py-3 transition-colors duration-200 hover:border-copper hover:bg-surface-tint">
                <span class="flex flex-col">
                    <span class="text-body text-ink">{{ $document->typeLabel() }}</span>
                    @if ($document->expires_on)
                        <span @class(['text-sm', 'text-error' => $document->expires_on->isPast(), 'text-ink-muted' => ! $document->expires_on->isPast()])>
                            {{ $document->expires_on->isPast() ? __('Expired :date', ['date' => $document->expires_on->format('d/m/Y')]) : __('Valid till :date', ['date' => $document->expires_on->format('d/m/Y')]) }}
                        </span>
                    @endif
                </span>
                <span class="t-label text-sm text-ink-muted group-hover:text-copper-text">{{ strtoupper($document->extension) }} ↗</span>
            </a>
        @empty
            <p class="text-sm text-ink-muted">{{ __('Nothing attached yet.') }}</p>
        @endforelse
    </x-drawer.section>

    {{-- Remove sits at the far end, red, and named - see the student panel. --}}
    {{-- No footer at all for someone who can neither edit nor remove. --}}
    @if (Gate::any(['staff.view:edit', 'staff.view:delete']))
    <x-slot:footer>
        @can('staff.view:edit')
            <x-button :href="route('staff.edit', $person)" wire:navigate>{{ __('Edit record') }}</x-button>
            @if (in_array($person->status, ['ACTIVE', 'ON_LEAVE'], true))
                <x-button variant="ghost" wire:click="askLeft({{ $person->id }})">{{ __('Staff left') }}</x-button>
            @endif
        @endcan
        @php($removalBlock = Gate::allows('staff.view:delete') ? (app(\App\Services\StaffService::class)->removalBlocks([$person->id])[$person->id] ?? null) : null)
        <div @class(['ml-auto', 'hidden' => Gate::denies('staff.view:delete')])>
            {{-- A class or subject teacher of this session stays until Timetable setup lets them go. --}}
            @if ($removalBlock)
                <p class="max-w-xs text-right text-sm text-ink-muted">{{ __('Cannot be removed: :why.', ['why' => $removalBlock]) }}</p>
            @else
                <x-button variant="ghost-danger" wire:click="confirmDelete({{ $person->id }})"><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M2.5 4.5h11M6 4.5V3h4v1.5M4 4.5l.7 9h6.6l.7-9"/></svg> {{ __('Remove staff member') }}</x-button>
            @endif
        </div>
    </x-slot:footer>
    @endif
</x-drawer>

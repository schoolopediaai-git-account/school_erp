@php $key = $this->currentKey(); @endphp

{{-- formDraft keeps what is typed in this tab until the page is left or the
     student is saved, so a reload does not lose an admission half done. --}}
<div class="flex flex-col gap-10" x-data="formDraft">

    <x-page-header
        :title="$this->isEditing() ? __('Edit student') : __('New admission')"
        :subtitle="$this->isEditing()
            ? __('Admission number :no. Changes are saved when you press Save.', ['no' => $student->admission_no])
            : __('These are the details CBSE and ICSE ask for. Fields you must fill are marked, and checked as you type.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" size="sm" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            <x-button variant="ghost" href="{{ route('students.index') }}" wire:navigate data-guide="cancel">{{ __('Cancel') }}</x-button>

            {{-- On a new admission the small screen keeps one way forward. Two
                 primary buttons that mean different things - "Continue" to the
                 next step and "Admit student" to submit all seven - is how a
                 clerk on step 3 gets a wall of errors for tapping the wrong
                 one. Editing is different: saving from any step is the whole
                 point, so that button stays at every width. --}}
            {{-- Wrapped rather than classed: <x-button> already sets a display
                 utility, and two of them in one class list is a coin toss. --}}
            <div @class(['hidden lg:block' => ! $this->isEditing()])>
                <x-button wire:click="save" wire:loading.attr="disabled" wire:target="save" data-guide="save">
                    <span wire:loading.remove wire:target="save">{{ $this->isEditing() ? __('Save changes') : __('Admit student') }}</span>
                    <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                </x-button>
            </div>
        </x-slot:actions>
    </x-page-header>

    {{-- One summary at the top naming every problem, and each field marked too.
         A form that says "3 errors" without showing where is a maze. --}}
    @if ($errors->any())
        <div class="border-l-[3px] border-l-error bg-error-fill px-6 py-4" role="alert">
            <p class="t-overline text-error">
                {{ trans_choice('{1}1 field needs fixing|[2,*]:count fields need fixing', $errors->count(), ['count' => $errors->count()]) }}
            </p>
            <ul class="mt-2 flex flex-col gap-1 text-body text-error">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    {{-- Hidden: the balloons are teleported to <body>; this only keeps the
         wrapper out of the page's gap. --}}
    <div hidden><x-guide :id="'student-form-'.$key" :steps="$guide" /></div>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-[17.5rem_minmax(0,1fr)] lg:gap-x-(--gutter)">

        <x-form.steps :steps="$steps" :current="$step" :passed="$passed" data-guide="form-steps" />

        {{-- The step's fields and the continue bar sit in one white card. --}}
        <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
            <form class="flex flex-col" wire:submit.prevent="save" novalidate>
                <div class="flex flex-col gap-12 pb-10">

                    {{-- ------------------------------------------------------ 1 --}}
                    @if ($key === 'admission')
                        <x-fieldset data-guide="admission-details" :title="__('Admission details')" :note="$this->isEditing() ? null : __('The admission number is given when you save. You do not type it.')">
                            @if ($this->isEditing())
                                {{-- A number typed wrong at admission (or brought over
                                     from the old register) can be put right here; it is
                                     saved with the rest of the form and must stay
                                     unique (owner, 2026-10-10). --}}
                                <x-form.field
                                    name="form.admission_no"
                                    :label="__('Admission number')"
                                    :helper="__('Change it only to correct a mistake. It must not belong to another student.')"
                                    required
                                    maxlength="30"
                                    autocomplete="off"
                                    data-guide="admission-no"
                                    wire:model="form.admission_no"
                                />
                            @else
                                {{-- On a new admission it is the next number in the
                                     series and says it is not final yet: two clerks
                                     admitting at once would both be shown this one,
                                     and the second gets the one after. --}}
                                <x-form.field
                                    name="admission_no_display"
                                    :label="__('Admission number')"
                                    :value="$admissionNo"
                                    :helper="__('The next number — given when you save')"
                                    disabled
                                    data-guide="admission-no"
                                />
                            @endif
                            <x-form.date
                                name="form.admission_date"
                                :value="$form['admission_date'] ?? ''"
                                :label="__('Date of admission')"
                                :min="now()->subYears(\App\Http\Requests\StudentRequest::ADMISSION_YEARS_BACK)->toDateString()"
                                :max="now()->addYear()->toDateString()"
                                :earliest-message="__('A date before :date is more than :years years ago - check the year. For an old student, enter the day they first joined this school.', ['years' => \App\Http\Requests\StudentRequest::ADMISSION_YEARS_BACK])"
                                :latest-message="__('A date after :date is more than a year from now - check the year. Admissions for next session can be entered up to a year ahead.')"
                                :helper="__('For an old student, the day they first joined this school.')"
                                required
                                wire:model="form.admission_date"
                            />
                            <x-form.select lookup="admission_type" name="form.admission_type_code" :label="__('Admission type')" :options="$options['admission_types']" keyed required wire:model.live="form.admission_type_code" />
                            <x-form.select name="form.school_class_id" :label="__('Class')" :options="$options['classes']" required wire:model.live="form.school_class_id" />
                            {{-- Only the sections this class runs (class-section master). --}}
                            <x-form.select
                                name="form.section_id"
                                :label="__('Section')"
                                :options="$options['sections']"
                                :helper="empty($options['sections'])
                                    ? __('Pick a class first, or give it sections in Settings')
                                    : __('Leave blank to give a section later')"
                                wire:model="form.section_id"
                            />
                            <x-form.select lookup="stream" lookup-key="id" name="form.stream_id" :label="__('Stream')" :options="$options['streams']" keyed :helper="__('Classes XI and XII only')" wire:model="form.stream_id" />
                            <x-form.field name="form.roll_no" :label="__('Roll number')" wire:model="form.roll_no" />
                            <x-form.select lookup="house" name="form.house_code" :label="__('House')" :options="$options['houses']" keyed :placeholder="__('No house')" :helper="$options['houses'] ? null : __('Add houses under Settings → Lists → Houses')" wire:model="form.house_code" />
                            <x-form.checkbox name="form.is_rte" :label="__('Admission under RTE :percent% quota', ['percent' => \App\Models\School::currentRteQuotaText()])" :helper="__('Goes into the UDISE+ report')" wire:model="form.is_rte" />
                        </x-fieldset>

                        <x-fieldset data-guide="board" :title="__('Board registration')" :note="__('The board this student studies under, and the numbers it gives them.')">
                            {{-- Only the boards the school offers (School details).
                                 One board on offer is still a select, already
                                 chosen, so the field reads the same everywhere. --}}
                            <x-form.select
                                name="form.board_code"
                                :label="__('Board')"
                                :options="$options['school_boards']"
                                keyed
                                required
                                :helper="count($options['school_boards']) > 1
                                    ? __('The board this student studies under')
                                    : __('The only board in this school — add others on School details')"
                                wire:model="form.board_code"
                            />
                            @if ($options['companies'] !== [])
                                {{-- Manual mode only (multi-company plan §4.1): the books this
                                     student's fees go to. Blank: the main school's. --}}
                                <x-form.select
                                    name="form.account_company_id"
                                    :label="__('School / Company')"
                                    :options="$options['companies']"
                                    keyed
                                    :placeholder="__('Main school')"
                                    :helper="__('Whose accounts this student\'s fees go to')"
                                    wire:model="form.account_company_id"
                                    dusk="student-company"
                                />
                            @endif
                            <x-form.field name="form.apaar_id" :label="__('APAAR ID')" :helper="__('Student ID given by the government')" wire:model="form.apaar_id" />
                            <x-form.field name="form.pen" :label="__('PEN')" :helper="__('Student number given by UDISE+')" wire:model="form.pen" />
                            <x-form.field name="form.board_reg_no" :label="__('Board registration number')" wire:model="form.board_reg_no" />
                        </x-fieldset>
                    @endif

                    {{-- ------------------------------------------------------ 2 --}}
                    @if ($key === 'student')
                        <x-fieldset data-guide="student-details" :title="__('Student details')" :note="__('Write the name exactly as on the birth certificate. It is printed on the marksheet and the transfer certificate.')" :columns="3">
                            <x-form.field name="form.first_name" :label="__('First name')" required wire:model="form.first_name" />
                            <x-form.field name="form.middle_name" :label="__('Middle name')" wire:model="form.middle_name" />
                            <x-form.field name="form.last_name" :label="__('Last name')" required wire:model="form.last_name" />

                            <x-form.date name="form.dob" :value="$form['dob'] ?? ''" :label="__('Date of birth')" range="lifetime" required :helper="__('Cannot be after today')" wire:model="form.dob" />
                            <x-form.field name="form.place_of_birth" :label="__('Place of birth')" wire:model="form.place_of_birth" />
                            <x-form.select lookup="blood_group" name="form.blood_group" :label="__('Blood group')" :options="$options['blood_groups']" wire:model="form.blood_group" />

                            <x-form.radio-group name="form.gender" :label="__('Gender')" :options="$options['genders']" required wire:model="form.gender" />
                            <x-form.select lookup="nationality" name="form.nationality" :label="__('Nationality')" :options="$options['nationalities']" wire:model="form.nationality" />
                            <x-form.select lookup="category" name="form.category_code" :label="__('Category')" :options="$options['categories']" required :helper="__('Goes into the UDISE+ report')" wire:model="form.category_code" />

                            <x-form.select lookup="religion" name="form.religion_code" :label="__('Religion')" :options="$options['religions']" wire:model="form.religion_code" />
                            <x-form.select lookup="mother_tongue" name="form.mother_tongue_code" :label="__('Mother tongue')" :options="$options['mother_tongues']" wire:model="form.mother_tongue_code" />
                            <x-form.field name="form.aadhaar" :label="__('Aadhaar number')" inputmode="numeric" maxlength="12" :helper="__('12 digits. Optional')" wire:model="form.aadhaar" />

                            <x-form.field name="form.identification_mark_1" :label="__('Body mark 1')" wire:model="form.identification_mark_1" />
                            <x-form.field name="form.identification_mark_2" :label="__('Body mark 2')" wire:model="form.identification_mark_2" />
                        </x-fieldset>

                        <x-fieldset data-guide="gov-reports" :title="__('For government reports')" :note="__('These go into the UDISE+ report and decide fee concessions. A wrong tick sends wrong numbers to the government.')">
                            <div class="col-span-full flex flex-col gap-4 sm:flex-row sm:flex-wrap sm:gap-x-10">
                                <x-form.checkbox name="form.is_single_girl_child" :label="__('Single girl child')" wire:model="form.is_single_girl_child" />
                                <x-form.checkbox name="form.is_single_parent" :label="__('Child of a single parent')" wire:model="form.is_single_parent" />
                                <x-form.checkbox name="form.is_cwsn" :label="__('CWSN — child with special needs')" wire:model.live="form.is_cwsn" />
                            </div>

                            @if ($form['is_cwsn'] ?? false)
                                <x-form.field name="form.udid" :label="__('UDID number')" required :helper="__('Upload the disability certificate on the Documents step')" wire:model="form.udid" />
                            @endif
                        </x-fieldset>
                    @endif

                    {{-- ------------------------------------------------------ 3 --}}
                    @if ($key === 'parents')
                        @php
                            $linked = $this->linkedSiblings();
                            $families = $this->familyMatches();
                            $linkedIds = $linked->pluck('id')->all();
                            $parentCode = $this->parentCode();
                        @endphp
                        <x-fieldset
                            data-guide="sibling"
                            :title="__('Parent already in this school?')"
                            :note="__('If the parents already have a child in this school, find them by mobile number and press Link. The new child gets the same Parent ID, and the parents and address are filled in for you.')"
                            :columns="1"
                        >
                            <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
                                <div class="min-w-0 flex-1">
                                    <x-form.field
                                        name="siblingSearch"
                                        :label="__('Parent\'s mobile number')"
                                        inputmode="search"
                                        autocomplete="off"
                                        :helper="__('Or a Parent ID, or a child\'s name or admission number')"
                                        wire:model="siblingSearch"
                                        wire:keydown.enter.prevent="searchSiblings"
                                    />
                                </div>
                                <x-button type="button" variant="ghost" wire:click="searchSiblings" wire:loading.attr="disabled" wire:target="searchSiblings" data-guide="find-parent">{{ __('Find') }}</x-button>
                            </div>

                            @if ($this->siblingSearched)
                                <div class="flex flex-col gap-3" wire:key="family-matches">
                                    @forelse ($families as $family)
                                        @php
                                            $latest = $family->latestChild();
                                            $isLinked = $family->students->every(fn ($child) => in_array($child->id, $linkedIds, true));
                                            $address = $latest ? collect([$latest->permanent_address, $latest->permanent_city, $latest->permanent_pin])->filter()->implode(', ') : null;
                                            $parents = collect(['Father' => $latest?->father, 'Mother' => $latest?->mother])->filter();
                                        @endphp
                                        <div wire:key="family-match-{{ $family->id }}" @class([
                                            'flex flex-col gap-4 border px-4 py-4',
                                            'border-copper bg-surface-tint' => $isLinked,
                                            'border-line-soft' => ! $isLinked,
                                        ])>
                                            <div class="flex items-start justify-between gap-3">
                                                <div class="min-w-0">
                                                    <p class="t-overline text-ink-muted">{{ __('Parent ID') }}</p>
                                                    <p class="t-num pt-1 text-body font-medium text-ink">{{ $family->code }}</p>
                                                </div>
                                                @if ($isLinked)
                                                    <span class="t-overline shrink-0 pt-1 text-success">{{ __('Linked') }}</span>
                                                @else
                                                    <x-button type="button" size="sm" wire:click="linkFamily({{ $family->id }})" wire:loading.attr="disabled" wire:target="linkFamily">{{ __('Link') }}</x-button>
                                                @endif
                                            </div>

                                            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                                @forelse ($parents as $role => $parent)
                                                    <div class="min-w-0">
                                                        <p class="t-overline text-ink-muted">{{ __($role) }}</p>
                                                        <p class="text-body text-ink">{{ $parent->name }}</p>
                                                        @if ($parent->mobile)
                                                            <p class="t-num text-sm text-ink-soft">+91 {{ substr($parent->mobile, 0, 5) }} {{ substr($parent->mobile, 5) }}</p>
                                                        @endif
                                                    </div>
                                                @empty
                                                    <p class="text-sm text-ink-muted">{{ __('No parent recorded.') }}</p>
                                                @endforelse

                                                @if ($address)
                                                    <div class="min-w-0 sm:col-span-2">
                                                        <p class="t-overline text-ink-muted">{{ __('Address') }}</p>
                                                        <p class="text-sm text-ink-soft">{{ $address }}</p>
                                                    </div>
                                                @endif
                                            </div>

                                            <div class="flex flex-col gap-1 border-t border-line-soft pt-3">
                                                <p class="t-overline text-ink-muted">{{ trans_choice('{1}Child in this school|[2,*]Children in this school', $family->students->count()) }}</p>
                                                @foreach ($family->students as $child)
                                                    <p class="text-sm text-ink-soft">
                                                        <span class="font-medium text-ink">{{ $child->fullName() }}</span>
                                                        · <span class="t-num">{{ $child->admission_no }}</span>
                                                        · {{ $child->currentEnrollment?->classLabel() ?? __('Not enrolled this session') }}
                                                    </p>
                                                @endforeach
                                            </div>
                                        </div>
                                    @empty
                                        <p class="text-sm text-ink-muted">{{ __('No parent found. Check the number, or fill in the parents below.') }}</p>
                                    @endforelse
                                </div>
                            @endif

                            @if ($linked->isNotEmpty())
                                <div class="flex flex-col gap-2" wire:key="sibling-linked">
                                    <p class="t-overline text-ink-muted">
                                        {{ __('Linked to Parent ID') }}
                                        @if ($parentCode)
                                            <span class="t-num text-ink">{{ $parentCode }}</span>
                                        @endif
                                        · {{ __('brothers and sisters') }}
                                    </p>
                                    @foreach ($linked as $sibling)
                                        <div wire:key="sibling-linked-{{ $sibling->id }}" class="flex items-center justify-between gap-3 border-l-[3px] border-l-copper bg-surface-alt px-4 py-3">
                                            <div class="min-w-0">
                                                <p class="text-body font-medium text-ink">{{ $sibling->fullName() }}</p>
                                                <p class="text-sm text-ink-soft">
                                                    <span class="t-num">{{ $sibling->admission_no }}</span>
                                                    · {{ $sibling->currentEnrollment?->classLabel() ?? __('Not enrolled this session') }}
                                                </p>
                                            </div>
                                            <x-button type="button" variant="ghost-danger" size="sm" wire:click="unlinkSibling({{ $sibling->id }})">{{ __('Remove link') }}</x-button>
                                        </div>
                                    @endforeach
                                </div>
                            @elseif ($parentCode)
                                <p class="text-sm text-ink-soft">
                                    {{ __('Parent ID') }} <span class="t-num font-medium text-ink">{{ $parentCode }}</span> · {{ __('no brother or sister linked') }}
                                </p>
                            @endif

                            @error('form.sibling_ids')
                                <p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                            @enderror
                        </x-fieldset>

                        <x-fieldset data-guide="father" :title="__('Father')" :columns="3">
                            <x-form.field name="form.father_name" :label="__('Full name')" required wire:model="form.father_name" />
                            <x-form.phone name="form.father_mobile" :label="__('Mobile number')" required :helper="__('Main number for fee and school messages')" wire:model="form.father_mobile" />
                            <x-form.field name="form.father_email" type="email" :label="__('Email address')" wire:model="form.father_email" />
                            <x-form.field name="form.father_occupation" :label="__('Job / work')" wire:model="form.father_occupation" />
                            <x-form.field name="form.father_annual_income" :label="__('Yearly income (₹)')" inputmode="numeric" :helper="__('Used to decide EWS and fee concession')" wire:model="form.father_annual_income" />
                        </x-fieldset>

                        <x-fieldset data-guide="mother" :title="__('Mother')" :columns="3">
                            <x-form.field name="form.mother_name" :label="__('Full name')" required wire:model="form.mother_name" />
                            <x-form.phone name="form.mother_mobile" :label="__('Mobile number')" wire:model="form.mother_mobile" />
                            <x-form.field name="form.mother_email" type="email" :label="__('Email address')" wire:model="form.mother_email" />
                            <x-form.field name="form.mother_occupation" :label="__('Job / work')" wire:model="form.mother_occupation" />
                        </x-fieldset>
                    @endif

                    {{-- ------------------------------------------------------ 4 --}}
                    @if ($key === 'address')
                        <x-fieldset data-guide="address" :title="__('Permanent address')" :columns="2">
                            <div class="sm:col-span-2">
                                <x-form.field name="form.permanent_address" :label="__('House / flat number and street')" required wire:model="form.permanent_address" />
                            </div>
                            <x-form.select lookup="state" name="form.permanent_state_code" :label="__('State')" :options="$options['states']" keyed required wire:model.live="form.permanent_state_code" />
                            <x-form.district
                                name="form.permanent_district_id"
                                :options="$districts['permanent']"
                                :state-chosen="filled($form['permanent_state_code'] ?? null)"
                                :helper="$districtHelpers['permanent']"
                                add-action="addDistrict('permanent')"
                                new-model="newDistrict.permanent"
                                required
                                wire:model="form.permanent_district_id"
                            />
                            <x-form.field name="form.permanent_city" :label="__('City / town / village')" required wire:model="form.permanent_city" />
                            <x-form.field name="form.permanent_pin" :label="__('PIN code')" inputmode="numeric" maxlength="6" required wire:model="form.permanent_pin" />
                        </x-fieldset>

                        <x-fieldset data-guide="current-address" :title="__('Current address')" :note="__('Where the child lives now.')" :columns="2">
                            <div class="sm:col-span-2">
                                <x-form.checkbox name="form.current_same_as_permanent" :label="__('Same as permanent address')" wire:model.live="form.current_same_as_permanent" />
                            </div>

                            @if ($form['current_same_as_permanent'] ?? true)
                                {{-- Saved as a copy of the permanent address (Student::booted). --}}
                                @php
                                    $permanentShort = collect([
                                        $form['permanent_address'] ?? null,
                                        $form['permanent_city'] ?? null,
                                        $form['permanent_pin'] ?? null,
                                    ])->filter(fn ($part) => filled($part))->implode(', ');
                                @endphp
                                @if ($permanentShort !== '')
                                    <p class="sm:col-span-2 text-sm text-ink-muted" data-current-same>{{ $permanentShort }}</p>
                                @endif
                            @else
                                <div class="sm:col-span-2">
                                    <x-form.field name="form.current_address" :label="__('House / flat number and street')" required wire:model="form.current_address" />
                                </div>
                                <x-form.select lookup="state" name="form.current_state_code" :label="__('State')" :options="$options['current_states']" keyed required wire:model.live="form.current_state_code" />
                                <x-form.district
                                    name="form.current_district_id"
                                    :options="$districts['current']"
                                    :state-chosen="filled($form['current_state_code'] ?? null)"
                                    :helper="$districtHelpers['current']"
                                    add-action="addDistrict('current')"
                                    new-model="newDistrict.current"
                                    required
                                    wire:model="form.current_district_id"
                                />
                                <x-form.field name="form.current_city" :label="__('City / town / village')" required wire:model="form.current_city" />
                                <x-form.field name="form.current_pin" :label="__('PIN code')" inputmode="numeric" maxlength="6" required wire:model="form.current_pin" />
                            @endif
                        </x-fieldset>

                        <x-fieldset data-guide="emergency" :title="__('Emergency contact')" :note="__('Someone we can reach in school hours. We call this number if the child is hurt and the parent does not answer.')" :columns="3">
                            {{-- Father or mother: their details come from Parents, so
                                 nobody types them twice and the two never disagree
                                 (StudentRequest::withEmergencyFromParent). --}}
                            <div class="col-span-full">
                                <x-form.radio-group
                                    name="form.emergency_source"
                                    :label="__('Who to call')"
                                    :options="['FATHER' => __('Father'), 'MOTHER' => __('Mother'), 'OTHER' => __('Someone else')]"
                                    required
                                    wire:model.live="form.emergency_source"
                                />
                            </div>

                            @if (in_array($form['emergency_source'] ?? null, ['FATHER', 'MOTHER'], true))
                                @php
                                    $contactParent = strtolower($form['emergency_source']);
                                    $contactName = $form[$contactParent.'_name'] ?? null;
                                    $contactMobile = $form[$contactParent.'_mobile'] ?? null;
                                @endphp
                                <div class="col-span-full flex flex-col gap-4 border-l-[3px] border-l-copper bg-surface-alt px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                                    <div class="min-w-0">
                                        <p class="t-overline text-ink-muted">{{ __('From the Parents step') }}</p>
                                        <p class="mt-1 text-body font-medium text-ink">
                                            {{ $contactName ?: __('No name yet') }}
                                            <span class="font-normal text-ink-muted">· {{ $contactParent === 'father' ? __('Father') : __('Mother') }}</span>
                                        </p>
                                        <p @class(['t-num text-body', 'text-ink-soft' => $contactMobile, 'text-warning' => ! $contactMobile])>
                                            {{ $contactMobile ? '+91 '.substr($contactMobile, 0, 5).' '.substr($contactMobile, 5) : __('No mobile number yet') }}
                                        </p>
                                        @error('form.emergency_mobile')
                                            <p class="mt-2 font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                                        @enderror
                                        @error('form.emergency_name')
                                            <p class="mt-2 font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                                        @enderror
                                    </div>
                                    <x-button variant="ghost" size="sm" wire:click="goToStep(3)">{{ __('Change on Parents') }}</x-button>
                                </div>
                            @else
                                <x-form.field name="form.emergency_name" :label="__('Contact name')" required wire:model="form.emergency_name" />
                                <x-form.select lookup="relationship" name="form.emergency_relationship" :label="__('Relation')" :options="$options['relationships']" required wire:model="form.emergency_relationship" />
                                <x-form.phone name="form.emergency_mobile" :label="__('Mobile number')" required wire:model="form.emergency_mobile" />
                            @endif
                        </x-fieldset>
                    @endif

                    {{-- ------------------------------------------------------ 5 --}}
                    @if ($key === 'previous')
                        <x-fieldset
                            data-guide="previous-school"
                            :title="__('Previous school')"
                            :note="$this->isTransfer()
                                ? __('Must be filled, because the child is coming from another school.')
                                : __('Leave blank if this is the child\'s first school.')"
                            :columns="2"
                        >
                            <x-form.field name="form.prev_school_name" :label="__('School name')" :required="$this->isTransfer()" wire:model="form.prev_school_name" />
                            <x-form.select lookup="board" name="form.prev_board_code" :label="__('Board')" :options="$options['boards']" keyed wire:model="form.prev_board_code" />
                            <x-form.select name="form.prev_class_id" :label="__('Last class studied')" :options="$options['prev_classes']" keyed wire:model="form.prev_class_id" />
                            <x-form.field name="form.tc_number" :label="__('TC number')" :required="$this->isTransfer()" wire:model="form.tc_number" />
                            <x-form.date name="form.tc_date" :value="$form['tc_date'] ?? ''" :label="__('TC date')" range="past" :helper="__('Date the old school gave the TC')" wire:model="form.tc_date" />
                        </x-fieldset>
                    @endif

                    {{-- ------------------------------------------------------ 6 --}}
                    @if ($key === 'health')
                        <x-fieldset data-guide="medical" :title="__('Medical')" :note="__('The school nurse and the teachers on a trip read this. Write clearly what the problem is.')" :columns="2">
                            <x-form.field name="form.allergies" :label="__('Allergies')" :helper="__('Food, medicine, insect bites')" wire:model="form.allergies" />
                            <x-form.field name="form.chronic_conditions" :label="__('Long-term illness')" :helper="__('Asthma, epilepsy, diabetes')" wire:model="form.chronic_conditions" />
                        </x-fieldset>

                        <x-fieldset data-guide="transport-status" :title="__('Transport, concession and status')" :columns="3">
                            <x-form.checkbox name="form.needs_transport" :label="__('Needs school transport')" wire:model="form.needs_transport" />
                            <x-form.select lookup="concession_type" name="form.concession_type_code" :label="__('Fee concession')" :options="$options['concessions']" keyed :placeholder="__('None')" wire:model="form.concession_type_code" />
                            <x-form.select lookup="student_status" name="form.status_code" :label="__('Status')" :options="$options['statuses']" keyed wire:model="form.status_code" />
                        </x-fieldset>
                    @endif

                    {{-- ------------------------------------------------------ 7 --}}
                    @if ($key === 'documents')
                        @if (! $this->isEditing())
                            <div class="border-l-[3px] border-l-warning bg-warning-fill px-6 py-4" role="status" data-guide="save-first">
                                <p class="t-overline text-warning">{{ __('Save first') }}</p>
                                <p class="mt-2 text-body leading-6 text-warning">
                                    {{ __('Save the student first. Then you come back here to upload documents.') }}
                                </p>
                            </div>
                        @else
                            <x-fieldset data-guide="upload" :title="__('Upload')" :note="__('Photos are made at least 25% smaller when you upload them. PDFs are kept as they are. All files are kept private.')" :columns="2">
                                <x-form.select lookup="student_document_type"
                                    name="uploads.type"
                                    :label="__('Document type')"
                                    :options="$options['document_types']"
                                    keyed
                                    wire:model="uploads.type"
                                />

                                <div class="flex flex-col gap-2">
                                    <span class="t-overline text-ink-muted">{{ __('File') }}</span>
                                    <input
                                        type="file"
                                        wire:model="uploads.file"
                                        accept=".jpg,.jpeg,.png,.webp,.gif,.bmp,.avif,.pdf"
                                        class="max-w-full text-body file:mr-3 file:border file:border-line-strong file:bg-transparent file:px-3 file:py-1.5 file:font-mono file:text-sm file:tracking-[0.04em] file:text-ink file:capitalize"
                                    />
                                    <p class="font-mono text-sm tracking-[0.06em] text-ink-muted" wire:loading wire:target="uploads.file">{{ __('Reading file…') }}</p>
                                    @error('uploads.file')
                                        <p class="font-mono text-sm tracking-[0.06em] text-error">{{ $message }}</p>
                                    @enderror
                                </div>

                                @if (! empty($uploads['file']))
                                    <div class="col-span-full">
                                        <x-form.pending-file
                                            :file="$uploads['file']"
                                            :note="__('Photos are made at least 25% smaller on upload')"
                                        />
                                    </div>
                                @endif

                                <div class="col-span-full">
                                    <x-button wire:click="storeDocument" wire:loading.attr="disabled" wire:target="storeDocument,uploads.file" data-guide="upload-button">
                                        <span wire:loading.remove wire:target="storeDocument">{{ __('Upload document') }}</span>
                                        <span wire:loading wire:target="storeDocument">{{ __('Uploading…') }}</span>
                                    </x-button>
                                </div>
                            </x-fieldset>

                            <section class="flex flex-col gap-6" data-guide="attached">
                                <div class="flex flex-col gap-2 border-b border-line pb-4">
                                    <h3 class="t-title text-xl">{{ __('Attached documents') }}</h3>
                                    <p class="text-sm leading-6 text-ink-muted">{{ trans_choice('{0}Nothing attached yet|{1}1 document|[2,*]:count documents', $documents->count(), ['count' => $documents->count()]) }}</p>
                                </div>

                                @forelse ($documents as $document)
                                    <div wire:key="doc-{{ $document->id }}" class="flex flex-col gap-3 border-b border-line-soft pb-4 sm:flex-row sm:items-center sm:justify-between">
                                        <div class="flex min-w-0 items-center gap-4">
                                            {{-- A row of filenames is unreadable; a
                                                 wall of thumbnails is a document
                                                 vault you can check at a glance. --}}
                                            @if ($document->isImage())
                                                <img
                                                    src="{{ $document->url() }}"
                                                    alt="{{ $document->typeLabel() }}"
                                                    class="h-16 w-16 shrink-0 border border-line bg-surface-sunk object-cover"
                                                    loading="lazy"
                                                    onerror="this.hidden = true; this.nextElementSibling.hidden = false"
                                                >
                                                {{-- The file behind the record is missing: say so, not a broken icon. --}}
                                                <span hidden class="t-overline grid h-16 w-16 shrink-0 place-items-center border border-line bg-surface-sunk text-center text-ink-muted">{{ __('Missing') }}</span>
                                            @else
                                                <span class="t-overline grid h-16 w-16 shrink-0 place-items-center border border-line bg-surface-sunk text-ink-muted">
                                                    {{ strtoupper($document->extension) }}
                                                </span>
                                            @endif

                                            <div class="min-w-0">
                                            <p class="text-body text-ink">{{ $document->typeLabel() }}</p>
                                            <p class="font-mono text-sm tracking-[0.06em] break-all text-ink-muted">
                                                {{ $document->original_name }} &middot; {{ strtoupper($document->extension) }} &middot;
                                                {{ __(':n KB', ['n' => number_format($document->bytes / 1024, 0)]) }}
                                                @if ($document->reductionPercent() > 0)
                                                    <span class="text-success">({{ $document->reductionPercent() }}% {{ __('smaller') }})</span>
                                                @endif
                                            </p>
                                            </div>
                                        </div>
                                        <div class="flex shrink-0 gap-2">
                                            <x-button variant="ghost" size="sm" href="{{ $document->url() }}" target="_blank">{{ __('View') }}</x-button>
                                            <x-button variant="ghost-danger" size="sm" wire:click="removeDocument({{ $document->id }})" wire:confirm="{{ __('Remove this document?') }}">{{ __('Remove') }}</x-button>
                                        </div>
                                    </div>
                                @empty
                                    <p class="py-6 text-body text-ink-muted">{{ __('Start with the birth certificate and address proof.') }}</p>
                                @endforelse
                            </section>
                        @endif
                    @endif
                </div>

                <div class="sticky bottom-0 -mx-6 flex flex-col gap-3 border-t border-line-soft bg-surface-raised px-6 py-4 sm:flex-row sm:items-center sm:justify-between">
                    {{-- The stepper above already says where you are, so this bar
                         says where Continue will take you - the one thing it can
                         tell you that the stepper cannot. --}}
                    <p class="t-overline text-ink-muted">
                        @if ($step < count($steps))
                            {{ __('Next: :label', ['label' => $steps[$step]['label']]) }}
                        @else
                            {{ __('Last step') }}
                        @endif
                    </p>

                    <div class="flex gap-3">
                        @if ($step > 1)
                            <x-button type="button" variant="ghost" wire:click="previous" wire:loading.attr="disabled" data-guide="back">{{ __('Back') }}</x-button>
                        @endif

                        @if ($step < count($steps))
                            {{-- On an edit, save from any step down here too, not only in the header. --}}
                            @if ($this->isEditing())
                                <x-button type="submit" variant="ghost" wire:loading.attr="disabled" wire:target="save">{{ __('Save changes') }}</x-button>
                            @endif
                            <x-button type="button" wire:click="next" wire:loading.attr="disabled" wire:target="next" data-guide="continue">{{ __('Continue') }}</x-button>
                        @else
                            <x-button type="submit" wire:loading.attr="disabled" wire:target="save" data-guide="save-bottom">{{ $this->isEditing() ? __('Save changes') : __('Admit student') }}</x-button>
                        @endif
                    </div>
                </div>
            </form>
        </x-card>
    </div>

    {{-- The student's school (accounts company) changes with this save
         (multi-company plan §5.4): how are the receipts already taken treated? --}}
    @if ($companyBox)
        <x-confirm
            :title="__('Move :name to :to?', ['name' => trim(($form['first_name'] ?? '').' '.($form['last_name'] ?? '')), 'to' => $companyBox['to']])"
            :body="__('With this change, this student\'s fees go to the accounts of :to instead of :from.', ['to' => $companyBox['to'], 'from' => $companyBox['from']])"
            :confirm="__('Save and move')"
            action="confirmCompanyChange"
            cancel="cancelCompanyChange"
            variant="primary"
            :center="true"
            :wide="true"
            dusk="company-change"
        >
            <div class="mt-6 flex flex-col gap-6">
                <x-form.radio-group
                    name="companyRule"
                    :label="__('Receipts already taken')"
                    :options="[
                        'forward' => __('Keep them where they are; new receipts from a date go to :to', ['to' => $companyBox['to']]),
                        'move' => __('Move all of this session\'s receipts to :to', ['to' => $companyBox['to']]),
                    ]"
                    required
                    wire:model.live="companyRule"
                />

                @if ($companyRule === 'forward')
                    <x-form.date name="companyFrom" :label="__('From which date')" :value="$companyFrom" range="past" wire:model.live="companyFrom" required
                        :helper="__('Receipts on or after this date move too. Today moves only today\'s receipts.')" />
                @endif

                <x-form.field name="companyNote" :label="__('Note (optional)')" :helper="__('Why the school changed - kept in the log')" wire:model="companyNote" />

                <p class="t-num border-l-[3px] border-l-line-strong bg-surface-sunk px-4 py-3 text-sm leading-6 text-ink-soft" role="status" dusk="company-change-count">
                    {{ $companyBox['receipts'] > 0
                        ? trans_choice(':count receipt (:amount) will be cancelled in :from and entered again in :to.|:count receipts (:amount) will be cancelled in :from and entered again in :to.', $companyBox['receipts'], ['count' => $companyBox['receipts'], 'amount' => \App\Support\Fees\Money::rupees($companyBox['amount']), 'from' => $companyBox['from'], 'to' => $companyBox['to']])
                        : __('No receipt needs to move.') }}
                </p>

                @if ($companyBox['locked'] !== [])
                    <p class="border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-sm leading-6 text-ink" role="alert">
                        {{ __('These months are locked in Accounts, so the receipts cannot move: :months. Ask the principal to unlock them, or pick a later date.', ['months' => implode(', ', $companyBox['locked'])]) }}
                    </p>
                @endif
            </div>
        </x-confirm>
    @endif
</div>

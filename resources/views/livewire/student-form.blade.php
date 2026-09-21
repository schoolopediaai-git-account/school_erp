@php $key = $this->currentKey(); @endphp

{{-- formDraft keeps what is typed in this tab until the page is left or the
     student is saved, so a reload does not lose an admission half done. --}}
<div class="flex flex-col gap-10" x-data="formDraft">

    <x-page-header
        :title="$this->isEditing() ? __('Edit student') : __('New admission')"
        :subtitle="$this->isEditing()
            ? __('Admission number :no. Changes are saved when you press Save.', ['no' => $student->admission_no])
            : __('Field set follows CBSE and ICSE requirements. Required fields are marked and checked as you go.')"
    >
        <x-slot:actions>
            <x-button variant="ghost" size="sm" href="{{ route('students.index') }}" wire:navigate>{{ __('Cancel') }}</x-button>

            {{-- On a new admission the small screen keeps one way forward. Two
                 primary buttons that mean different things - "Continue" to the
                 next step and "Admit student" to submit all seven - is how a
                 clerk on step 3 gets a wall of errors for tapping the wrong
                 one. Editing is different: saving from any step is the whole
                 point, so that button stays at every width. --}}
            {{-- Wrapped rather than classed: <x-button> already sets a display
                 utility, and two of them in one class list is a coin toss. --}}
            <div @class(['hidden lg:block' => ! $this->isEditing()])>
                <x-button wire:click="save" wire:loading.attr="disabled" wire:target="save">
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
                {{ trans_choice('{1}1 field needs attention|[2,*]:count fields need attention', $errors->count(), ['count' => $errors->count()]) }}
            </p>
            <ul class="mt-2 flex flex-col gap-1 text-body text-error">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-[17.5rem_minmax(0,1fr)] lg:gap-x-(--gutter)">

        <x-form.steps :steps="$steps" :current="$step" :passed="$passed" />

        {{-- The step's fields and the continue bar sit in one white card. --}}
        <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
            <form class="flex flex-col" wire:submit.prevent="save" novalidate>
                <div class="flex flex-col gap-12 pb-10">

                    {{-- ------------------------------------------------------ 1 --}}
                    @if ($key === 'admission')
                        <x-fieldset :title="__('Admission details')" :note="__('The admission number is issued by the system on save, never typed.')">
                            {{-- Always shown. On a new admission it is the next
                                 number in the series and says it is not final yet:
                                 two clerks admitting at once would both be shown
                                 this one, and the second gets the one after. --}}
                            <x-form.field
                                name="admission_no_display"
                                :label="__('Admission number')"
                                :value="$admissionNo"
                                :helper="$this->isEditing() ? __('Issued at admission and never changes') : __('Next in the series — assigned when you save')"
                                disabled
                            />
                            <x-form.date name="form.admission_date" :value="$form['admission_date'] ?? ''" :label="__('Date of admission')" range="session" required wire:model="form.admission_date" />
                            <x-form.select name="form.admission_type_code" :label="__('Admission type')" :options="$options['admission_types']" keyed required wire:model.live="form.admission_type_code" />
                            <x-form.select name="form.school_class_id" :label="__('Class')" :options="$options['classes']" required wire:model.live="form.school_class_id" />
                            {{-- Only the sections this class runs (class-section master). --}}
                            <x-form.select
                                name="form.section_id"
                                :label="__('Section')"
                                :options="$options['sections']"
                                :helper="empty($options['sections'])
                                    ? __('Pick a class first, or assign sections to it in Settings')
                                    : __('Assigned at allotment if left blank')"
                                wire:model="form.section_id"
                            />
                            <x-form.select name="form.stream_code" :label="__('Stream')" :options="$options['streams']" keyed :helper="__('Classes XI and XII only')" wire:model="form.stream_code" />
                            <x-form.field name="form.roll_no" :label="__('Roll number')" wire:model="form.roll_no" />
                            <x-form.select name="form.house_code" :label="__('House')" :options="$options['houses']" keyed :placeholder="__('No house')" :helper="$options['houses'] ? null : __('Add houses under Settings → Lists → Houses')" wire:model="form.house_code" />
                            <x-form.checkbox name="form.is_rte" :label="__('Admission under RTE 25% quota')" :helper="__('Reported in UDISE+')" wire:model="form.is_rte" />
                        </x-fieldset>

                        <x-fieldset :title="__('Board registration')" :note="__('Which of these apply comes from the board profile, not from code (ADR-019).')">
                            {{-- Not a choice on this form. The board belongs to the
                                 school, so it is set once in School details; a copy
                                 on every student is a second answer waiting to go
                                 stale. --}}
                            <x-form.field
                                name="board_display"
                                :label="__('Board')"
                                :value="$school?->board_code ?? __('Not set')"
                                :helper="__('From School details — change it there')"
                                disabled
                            />
                            <x-form.field name="form.apaar_id" :label="__('APAAR ID')" :helper="__('Automated Permanent Academic Account Registry')" wire:model="form.apaar_id" />
                            <x-form.field name="form.pen" :label="__('PEN')" :helper="__('Permanent Education Number, UDISE+')" wire:model="form.pen" />
                            <x-form.field name="form.board_reg_no" :label="__('Board registration number')" wire:model="form.board_reg_no" />
                        </x-fieldset>
                    @endif

                    {{-- ------------------------------------------------------ 2 --}}
                    @if ($key === 'student')
                        <x-fieldset :title="__('Student details')" :note="__('Name must match the birth certificate exactly — it is printed on the marksheet and the transfer certificate.')" :columns="3">
                            <x-form.field name="form.first_name" :label="__('First name')" required wire:model="form.first_name" />
                            <x-form.field name="form.middle_name" :label="__('Middle name')" wire:model="form.middle_name" />
                            <x-form.field name="form.last_name" :label="__('Last name')" required wire:model="form.last_name" />

                            <x-form.date name="form.dob" :value="$form['dob'] ?? ''" :label="__('Date of birth')" range="lifetime" required :helper="__('Cannot be a future date')" wire:model="form.dob" />
                            <x-form.field name="form.place_of_birth" :label="__('Place of birth')" wire:model="form.place_of_birth" />
                            <x-form.select name="form.blood_group" :label="__('Blood group')" :options="$options['blood_groups']" wire:model="form.blood_group" />

                            <x-form.radio-group name="form.gender" :label="__('Gender')" :options="$options['genders']" required wire:model="form.gender" />
                            <x-form.select name="form.nationality" :label="__('Nationality')" :options="$options['nationalities']" wire:model="form.nationality" />
                            <x-form.select name="form.category_code" :label="__('Category')" :options="$options['categories']" required :helper="__('Reported in UDISE+')" wire:model="form.category_code" />

                            <x-form.select name="form.religion_code" :label="__('Religion')" :options="$options['religions']" wire:model="form.religion_code" />
                            <x-form.select name="form.mother_tongue_code" :label="__('Mother tongue')" :options="$options['mother_tongues']" wire:model="form.mother_tongue_code" />
                            <x-form.field name="form.aadhaar" :label="__('Aadhaar number')" inputmode="numeric" maxlength="12" :helper="__('12 digits. Optional')" wire:model="form.aadhaar" />

                            <x-form.field name="form.identification_mark_1" :label="__('Identification mark 1')" wire:model="form.identification_mark_1" />
                            <x-form.field name="form.identification_mark_2" :label="__('Identification mark 2')" wire:model="form.identification_mark_2" />
                        </x-fieldset>

                        <x-fieldset :title="__('Statutory flags')" :note="__('These drive UDISE+ reporting and concessions. Getting one wrong is a reporting error, not a cosmetic one.')">
                            <div class="col-span-full flex flex-col gap-4 sm:flex-row sm:flex-wrap sm:gap-x-10">
                                <x-form.checkbox name="form.is_single_girl_child" :label="__('Single girl child')" wire:model="form.is_single_girl_child" />
                                <x-form.checkbox name="form.is_single_parent" :label="__('Child of a single parent')" wire:model="form.is_single_parent" />
                                <x-form.checkbox name="form.is_cwsn" :label="__('CWSN — child with special needs')" wire:model.live="form.is_cwsn" />
                            </div>

                            @if ($form['is_cwsn'] ?? false)
                                <x-form.field name="form.udid" :label="__('UDID number')" required :helper="__('Unique Disability ID. Attach the certificate on the Documents step')" wire:model="form.udid" />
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
                            :title="__('Parent already in this school?')"
                            :note="__('If the parents already have a child here, find them by their mobile number and link. The child joins their Parent ID, and the parents and address are copied into this form, so nothing is typed twice.')"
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
                                <x-button type="button" variant="ghost" wire:click="searchSiblings" wire:loading.attr="disabled" wire:target="searchSiblings">{{ __('Find') }}</x-button>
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
                                        <p class="text-sm text-ink-muted">{{ __('No parent found for this. Check the number, or fill the parents in below.') }}</p>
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
                                            <x-button type="button" variant="ghost-danger" size="sm" wire:click="unlinkSibling({{ $sibling->id }})">{{ __('Unlink') }}</x-button>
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

                        <x-fieldset :title="__('Father')" :columns="3">
                            <x-form.field name="form.father_name" :label="__('Full name')" required wire:model="form.father_name" />
                            <x-form.phone name="form.father_mobile" :label="__('Mobile number')" required :helper="__('Primary contact for fees and alerts')" wire:model="form.father_mobile" />
                            <x-form.field name="form.father_email" type="email" :label="__('Email address')" wire:model="form.father_email" />
                            <x-form.field name="form.father_occupation" :label="__('Occupation')" wire:model="form.father_occupation" />
                            <x-form.field name="form.father_annual_income" :label="__('Annual income (₹)')" inputmode="numeric" :helper="__('Needed for EWS and concession decisions')" wire:model="form.father_annual_income" />
                        </x-fieldset>

                        <x-fieldset :title="__('Mother')" :columns="3">
                            <x-form.field name="form.mother_name" :label="__('Full name')" required wire:model="form.mother_name" />
                            <x-form.phone name="form.mother_mobile" :label="__('Mobile number')" wire:model="form.mother_mobile" />
                            <x-form.field name="form.mother_email" type="email" :label="__('Email address')" wire:model="form.mother_email" />
                            <x-form.field name="form.mother_occupation" :label="__('Occupation')" wire:model="form.mother_occupation" />
                        </x-fieldset>
                    @endif

                    {{-- ------------------------------------------------------ 4 --}}
                    @if ($key === 'address')
                        <x-fieldset :title="__('Permanent address')" :columns="2">
                            <div class="sm:col-span-2">
                                <x-form.field name="form.permanent_address" :label="__('House / flat number and street')" required wire:model="form.permanent_address" />
                            </div>
                            <x-form.select name="form.permanent_state_code" :label="__('State')" :options="$options['states']" keyed required wire:model="form.permanent_state_code" />
                            <x-form.field name="form.permanent_district" :label="__('District')" required wire:model="form.permanent_district" />
                            <x-form.field name="form.permanent_city" :label="__('City / town / village')" required wire:model="form.permanent_city" />
                            <x-form.field name="form.permanent_pin" :label="__('PIN code')" inputmode="numeric" maxlength="6" required wire:model="form.permanent_pin" />
                        </x-fieldset>

                        <x-fieldset :title="__('Emergency contact')" :note="__('Someone reachable during school hours — this is the number called when a child is hurt and the parent does not pick up.')" :columns="3">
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
                                <x-form.select name="form.emergency_relationship" :label="__('Relationship')" :options="$options['relationships']" required wire:model="form.emergency_relationship" />
                                <x-form.phone name="form.emergency_mobile" :label="__('Mobile number')" required wire:model="form.emergency_mobile" />
                            @endif
                        </x-fieldset>
                    @endif

                    {{-- ------------------------------------------------------ 5 --}}
                    @if ($key === 'previous')
                        <x-fieldset
                            :title="__('Previous school')"
                            :note="$this->isTransfer()
                                ? __('Required, because this is a transfer admission.')
                                : __('Leave blank for a fresh admission into pre-primary.')"
                            :columns="2"
                        >
                            <x-form.field name="form.prev_school_name" :label="__('School name')" :required="$this->isTransfer()" wire:model="form.prev_school_name" />
                            <x-form.select name="form.prev_board_code" :label="__('Board')" :options="$options['boards']" keyed wire:model="form.prev_board_code" />
                            <x-form.select name="form.prev_class_id" :label="__('Last class attended')" :options="$options['prev_classes']" keyed wire:model="form.prev_class_id" />
                            <x-form.field name="form.tc_number" :label="__('TC number')" :required="$this->isTransfer()" wire:model="form.tc_number" />
                            <x-form.date name="form.tc_date" :value="$form['tc_date'] ?? ''" :label="__('TC date')" range="past" :helper="__('Date the previous school issued it')" wire:model="form.tc_date" />
                        </x-fieldset>
                    @endif

                    {{-- ------------------------------------------------------ 6 --}}
                    @if ($key === 'health')
                        <x-fieldset :title="__('Medical')" :note="__('Read by the school nurse and by whoever is with the child on a trip. Keep it factual and specific.')" :columns="2">
                            <x-form.field name="form.allergies" :label="__('Known allergies')" :helper="__('Food, medicine, insect stings')" wire:model="form.allergies" />
                            <x-form.field name="form.chronic_conditions" :label="__('Chronic conditions')" :helper="__('Asthma, epilepsy, diabetes')" wire:model="form.chronic_conditions" />
                        </x-fieldset>

                        <x-fieldset :title="__('Transport, concession and status')" :columns="3">
                            <x-form.checkbox name="form.needs_transport" :label="__('Requires school transport')" wire:model="form.needs_transport" />
                            <x-form.select name="form.concession_type_code" :label="__('Fee concession')" :options="$options['concessions']" keyed :placeholder="__('None')" wire:model="form.concession_type_code" />
                            <x-form.select name="form.status_code" :label="__('Status')" :options="$options['statuses']" keyed wire:model="form.status_code" />
                        </x-fieldset>
                    @endif

                    {{-- ------------------------------------------------------ 7 --}}
                    @if ($key === 'documents')
                        @if (! $this->isEditing())
                            <div class="border-l-[3px] border-l-warning bg-warning-fill px-6 py-4" role="status">
                                <p class="t-overline text-warning">{{ __('Save first') }}</p>
                                <p class="mt-2 max-w-3xl text-body leading-6 text-warning">
                                    {{ __('Documents attach to a student record, so admit the student first. You will land back here to upload.') }}
                                </p>
                            </div>
                        @else
                            <x-fieldset :title="__('Upload')" :note="__('Images of any type are converted to WebP and stored at least 25% smaller than the file you picked. PDFs are stored as they are. Everything goes to a private disk, reachable only through a short-lived signed link.')" :columns="2">
                                <x-form.select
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
                                        class="max-w-full text-body file:mr-3 file:border file:border-line-strong file:bg-transparent file:px-3 file:py-1.5 file:font-mono file:text-sm file:tracking-[0.04em] file:text-ink file:uppercase"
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
                                            :note="__('Images become WebP, at least 25% smaller, on upload')"
                                        />
                                    </div>
                                @endif

                                <div class="col-span-full">
                                    <x-button wire:click="storeDocument" wire:loading.attr="disabled" wire:target="storeDocument,uploads.file">
                                        <span wire:loading.remove wire:target="storeDocument">{{ __('Upload document') }}</span>
                                        <span wire:loading wire:target="storeDocument">{{ __('Converting…') }}</span>
                                    </x-button>
                                </div>
                            </x-fieldset>

                            <section class="flex flex-col gap-6">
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
                                                >
                                            @else
                                                <span class="t-overline grid h-16 w-16 shrink-0 place-items-center border border-line bg-surface-sunk text-ink-muted">
                                                    {{ strtoupper($document->extension) }}
                                                </span>
                                            @endif

                                            <div class="min-w-0">
                                            <p class="text-body text-ink">{{ $document->typeLabel() }}</p>
                                            <p class="font-mono text-sm tracking-[0.06em] break-all text-ink-muted">
                                                {{ $document->original_name }} &middot; {{ strtoupper($document->extension) }} &middot;
                                                {{ number_format($document->bytes / 1024, 0) }} KB
                                                @if ($document->reductionPercent() > 0)
                                                    <span class="text-success">({{ $document->reductionPercent() }}% {{ __('smaller') }})</span>
                                                @endif
                                            </p>
                                            </div>
                                        </div>
                                        <div class="flex shrink-0 gap-2">
                                            <x-button variant="ghost" size="sm" href="{{ $document->url() }}" target="_blank">{{ __('View') }}</x-button>
                                            <x-button variant="ghost-danger" size="sm" wire:click="removeDocument({{ $document->id }})" wire:confirm="{{ __('Remove this document from the record?') }}">{{ __('Remove') }}</x-button>
                                        </div>
                                    </div>
                                @empty
                                    <p class="py-6 text-body text-ink-muted">{{ __('Upload the birth certificate and address proof to begin.') }}</p>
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
                            <x-button type="button" variant="ghost" wire:click="previous" wire:loading.attr="disabled">{{ __('Back') }}</x-button>
                        @endif

                        @if ($step < count($steps))
                            {{-- On an edit, save from any step down here too, not only in the header. --}}
                            @if ($this->isEditing())
                                <x-button type="submit" variant="ghost" wire:loading.attr="disabled" wire:target="save">{{ __('Save changes') }}</x-button>
                            @endif
                            <x-button type="button" wire:click="next" wire:loading.attr="disabled" wire:target="next">{{ __('Continue') }}</x-button>
                        @else
                            <x-button type="submit" wire:loading.attr="disabled" wire:target="save">{{ $this->isEditing() ? __('Save changes') : __('Admit student') }}</x-button>
                        @endif
                    </div>
                </div>
            </form>
        </x-card>
    </div>
</div>

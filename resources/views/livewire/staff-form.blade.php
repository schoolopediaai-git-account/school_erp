@php $key = $this->currentKey(); @endphp

<div class="flex flex-col gap-10">
    <x-page-header
        :title="$this->isEditing() ? __('Edit staff') : __('Add staff')"
        :subtitle="$this->isEditing()
            ? __('Employee code :code. Changes are saved when you press Save.', ['code' => $staff->employee_code])
            : __('Field set follows CBSE and CISCE affiliation requirements. Required fields are marked and checked as you go.')"
    >
        <x-slot:actions>
            <x-button variant="ghost" size="sm" href="{{ route('staff.index') }}" wire:navigate>{{ __('Cancel') }}</x-button>

            {{-- One way forward on a phone while appointing somebody new; on an
                 edit, saving from any step is the point (standing rule). --}}
            <div @class(['hidden lg:block' => ! $this->isEditing()])>
                <x-button wire:click="save" wire:loading.attr="disabled" wire:target="save">
                    <span wire:loading.remove wire:target="save">{{ $this->isEditing() ? __('Save changes') : __('Add staff member') }}</span>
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
                    @if ($key === 'appointment')
                        <x-fieldset :title="__('Appointment')" :note="__('The employee code is issued by the system on save, never typed.')">
                            <x-form.field
                                name="employee_code_display"
                                :label="__('Employee code')"
                                :value="$employeeCode"
                                :helper="$this->isEditing() ? __('Issued on appointment and never changes') : __('Next in the series — assigned when you save')"
                                disabled
                            />

                            <x-form.date name="form.joined_on" :value="$form['joined_on'] ?? ''" :label="__('Date of joining')" range="session" required wire:model="form.joined_on" />

                            <x-form.select name="form.designation_code" :label="__('Designation')" :options="$options['designations']" required :helper="__('The post on the appointment letter')" wire:model="form.designation_code" />
                            <x-form.select name="form.department_code" :label="__('Department')" :options="$options['departments']" wire:model="form.department_code" />

                            <x-form.select name="form.employment_type_code" :label="__('Employment type')" :options="$options['employment_types']" required wire:model="form.employment_type_code" />
                            <x-form.select name="form.role_id" :label="__('Role in the system')" :options="$options['roles']" required :helper="__('Decides what they can open once they sign in')" wire:model="form.role_id" />

                            <x-form.select name="form.reports_to_id" :label="__('Reports to')" :options="$options['managers']" :placeholder="__('Nobody')" wire:model="form.reports_to_id" />
                            <x-form.checkbox name="form.is_teaching" :label="__('Teaching staff')" :helper="__('Counted in the pupil–teacher ratio reported to the board')" wire:model.live="form.is_teaching" />

                            <x-form.select name="form.status_code" :label="__('Status')" :options="$options['statuses']" keyed required wire:model.live="form.status_code" />

                            @unless ($this->isOnRoll())
                                <x-form.date name="form.left_on" :value="$form['left_on'] ?? ''" :label="__('Date of leaving')" range="past" required wire:model="form.left_on" />
                            @endunless
                        </x-fieldset>
                    @endif

                    {{-- ------------------------------------------------------ 2 --}}
                    @if ($key === 'person')
                        <x-fieldset :title="__('Personal details')" :note="__('Name must match the qualification certificates exactly — it is printed on the experience certificate and reported to the board.')" :columns="3">
                            <x-form.field name="form.first_name" :label="__('First name')" required wire:model="form.first_name" />
                            <x-form.field name="form.middle_name" :label="__('Middle name')" wire:model="form.middle_name" />
                            <x-form.field name="form.last_name" :label="__('Last name')" required wire:model="form.last_name" />

                            <x-form.date name="form.dob" :value="$form['dob'] ?? ''" :label="__('Date of birth')" range="lifetime" required :helper="__('Must be 18 or older')" wire:model="form.dob" />
                            <x-form.radio-group name="form.gender" :label="__('Gender')" :options="$options['genders']" required wire:model="form.gender" />
                            <x-form.select name="form.marital_status_code" :label="__('Marital status')" :options="$options['marital_statuses']" wire:model="form.marital_status_code" />

                            <x-form.field name="form.father_name" :label="__('Father’s name')" wire:model="form.father_name" />
                            <x-form.field name="form.spouse_name" :label="__('Spouse’s name')" wire:model="form.spouse_name" />
                            <x-form.select name="form.blood_group" :label="__('Blood group')" :options="$options['blood_groups']" wire:model="form.blood_group" />

                            <x-form.select name="form.category_code" :label="__('Category')" :options="$options['categories']" :helper="__('Reported in UDISE+')" wire:model="form.category_code" />
                            <x-form.select name="form.religion_code" :label="__('Religion')" :options="$options['religions']" wire:model="form.religion_code" />
                            <x-form.select name="form.nationality" :label="__('Nationality')" :options="$options['nationalities']" wire:model="form.nationality" />

                            <x-form.field name="form.aadhaar" :label="__('Aadhaar number')" inputmode="numeric" maxlength="12" :helper="__('12 digits')" wire:model="form.aadhaar" />
                            <x-form.field name="form.pan" :label="__('PAN')" maxlength="10" :helper="__('Needed for payroll — ABCDE1234F')" wire:model="form.pan" />
                        </x-fieldset>

                        <x-fieldset :title="__('Statutory flags')" :note="__('Ticking the box makes its identifier required — a flag with no number is a claim nobody can check.')">
                            <x-form.checkbox name="form.is_cwsn" :label="__('Person with disability (CWSN)')" wire:model.live="form.is_cwsn" />

                            @if ($form['is_cwsn'] ?? false)
                                <x-form.field name="form.udid" :label="__('UDID number')" required wire:model="form.udid" />
                            @endif
                        </x-fieldset>
                    @endif

                    {{-- ------------------------------------------------------ 3 --}}
                    @if ($key === 'contact')
                        <x-fieldset :title="__('Contact')" :columns="3">
                            <x-form.phone name="form.mobile" :label="__('Mobile number')" required :helper="__('Used for attendance and emergency alerts')" wire:model="form.mobile" />
                            <x-form.phone name="form.alternate_mobile" :label="__('Alternate number')" wire:model="form.alternate_mobile" />
                            <x-form.field name="form.email" type="email" :label="__('Email address')" wire:model="form.email" />
                        </x-fieldset>

                        <x-fieldset :title="__('Current address')" :note="__('Where they actually live — used for transport and for the police verification form.')">
                            <div class="sm:col-span-2">
                                <x-form.textarea name="form.current_address" :label="__('Address')" :rows="2" required wire:model="form.current_address" />
                            </div>
                            <x-form.field name="form.current_city" :label="__('City / town')" required wire:model="form.current_city" />
                            <x-form.field name="form.current_district" :label="__('District')" wire:model="form.current_district" />
                            <x-form.select name="form.current_state_code" :label="__('State')" :options="$options['states']" keyed required wire:model="form.current_state_code" />
                            <x-form.field name="form.current_pin" :label="__('PIN code')" inputmode="numeric" maxlength="6" required wire:model="form.current_pin" />
                        </x-fieldset>

                        <x-fieldset :title="__('Permanent address')" :note="__('Leave blank if it is the same as above.')">
                            <div class="sm:col-span-2">
                                <x-form.textarea name="form.permanent_address" :label="__('Address')" :rows="2" wire:model="form.permanent_address" />
                            </div>
                            <x-form.field name="form.permanent_city" :label="__('City / town')" wire:model="form.permanent_city" />
                            <x-form.field name="form.permanent_district" :label="__('District')" wire:model="form.permanent_district" />
                            <x-form.select name="form.permanent_state_code" :label="__('State')" :options="$options['states']" keyed wire:model="form.permanent_state_code" />
                            <x-form.field name="form.permanent_pin" :label="__('PIN code')" inputmode="numeric" maxlength="6" wire:model="form.permanent_pin" />
                        </x-fieldset>

                        {{-- Optional for staff; a name given needs its number (StaffRequest). --}}
                        <x-fieldset :title="__('Emergency contact')" :note="__('Optional. Somebody the school can reach if this person is taken ill on the premises — give a mobile number with the name.')" :columns="3">
                            <x-form.field name="form.emergency_name" :label="__('Name')" wire:model="form.emergency_name" />
                            <x-form.select name="form.emergency_relationship" :label="__('Relationship')" :options="$options['relationships']" wire:model="form.emergency_relationship" />
                            <x-form.phone name="form.emergency_mobile" :label="__('Mobile number')" wire:model="form.emergency_mobile" />
                        </x-fieldset>
                    @endif

                    {{-- ------------------------------------------------------ 4 --}}
                    @if ($key === 'qualification')
                        <x-fieldset :title="__('Qualification')" :note="__('The board asks for this at inspection, with the certificates to match — upload them on the Documents step.')">
                            <x-form.select name="form.highest_qualification_code" :label="__('Highest qualification')" :options="$options['qualifications']" required wire:model="form.highest_qualification_code" />
                            <x-form.field name="form.professional_qualification" :label="__('Professional qualification')" :helper="__('B.Ed, D.El.Ed, M.Ed, NTT')" wire:model="form.professional_qualification" />
                            <x-form.field name="form.specialisation" :label="__('Specialisation')" :helper="__('The subject of the degree')" wire:model="form.specialisation" />
                            <x-form.field name="form.experience_years" :label="__('Total experience (years)')" inputmode="decimal" :helper="__('Including service before this school')" wire:model="form.experience_years" />
                        </x-fieldset>

                        @if ($form['is_teaching'] ?? true)
                            <x-fieldset :title="__('Teaching')" :note="__('What this teacher takes. The timetable module will read from here when it lands.')">
                                <x-form.field name="form.subjects_taught" :label="__('Subjects')" required :helper="__('Comma separated — Mathematics, Science')" wire:model="form.subjects_taught" />
                                <x-form.field name="form.classes_taught" :label="__('Classes')" :helper="__('Comma separated — VI, VII, VIII')" wire:model="form.classes_taught" />
                            </x-fieldset>

                            <x-fieldset :title="__('Board requirements')" :note="__('CBSE expects TET or CTET for most teaching posts, and 50 hours of in-service training a year for every teacher.')">
                                <x-form.checkbox name="form.is_tet_qualified" :label="__('TET / CTET qualified')" wire:model.live="form.is_tet_qualified" />

                                @if ($form['is_tet_qualified'] ?? false)
                                    <x-form.field name="form.tet_roll_no" :label="__('TET / CTET roll number')" required wire:model="form.tet_roll_no" />
                                    <x-form.field name="form.tet_year" :label="__('Year passed')" inputmode="numeric" maxlength="4" wire:model="form.tet_year" />
                                @endif

                                <x-form.field name="form.training_hours" :label="__('Training hours this year')" inputmode="numeric" :helper="__('50 is the CBSE expectation')" wire:model="form.training_hours" />
                                <x-form.field name="form.teacher_code" :label="__('UDISE+ teacher code')" :helper="__('The staff equivalent of a student’s PEN')" wire:model="form.teacher_code" />
                            </x-fieldset>
                        @endif

                        <x-fieldset :title="__('Previous employment')" :note="__('The relieving letter and experience certificate go on the Documents step.')">
                            <x-form.field name="form.previous_employer" :label="__('Previous school or employer')" wire:model="form.previous_employer" />
                            <x-form.field name="form.previous_designation" :label="__('Previous designation')" wire:model="form.previous_designation" />
                        </x-fieldset>
                    @endif

                    {{-- ------------------------------------------------------ 5 --}}
                    @if ($key === 'statutory')
                        <x-fieldset :title="__('Provident fund and insurance')" :note="__('Payroll reads these when it lands. Leave them blank until the numbers are issued.')">
                            <x-form.field name="form.pf_uan" :label="__('PF UAN')" inputmode="numeric" maxlength="12" :helper="__('12 digits')" wire:model="form.pf_uan" />
                            <x-form.field name="form.esi_number" :label="__('ESI number')" wire:model="form.esi_number" />
                        </x-fieldset>

                        <x-fieldset :title="__('Bank account')" :note="__('Salary is paid here. A cancelled cheque or passbook page belongs on the Documents step.')">
                            <x-form.field name="form.bank_name" :label="__('Bank')" wire:model="form.bank_name" />
                            <x-form.field name="form.bank_account_no" :label="__('Account number')" wire:model="form.bank_account_no" />
                            <x-form.field name="form.bank_ifsc" :label="__('IFSC')" maxlength="11" :helper="__('HDFC0001234')" wire:model="form.bank_ifsc" />
                            <x-form.field name="form.gross_salary" :label="__('Gross monthly salary (₹)')" inputmode="decimal" :helper="__('As on the appointment letter')" wire:model="form.gross_salary" />
                        </x-fieldset>

                        <x-fieldset :title="__('Notes')" :columns="1">
                            <x-form.textarea name="form.notes" :label="__('Internal notes')" :rows="3" :helper="__('Seen by administrators only')" wire:model="form.notes" />
                        </x-fieldset>
                    @endif

                    {{-- ------------------------------------------------------ 6 --}}
                    @if ($key === 'documents')
                        @if (! $this->isEditing())
                            <div class="border-l-[3px] border-l-warning bg-warning-fill px-6 py-4" role="status">
                                <p class="t-overline text-warning">{{ __('Save first') }}</p>
                                <p class="mt-2 max-w-3xl text-body leading-6 text-warning">
                                    {{ __('Documents attach to a staff record, so add the person first. You will land back here to upload their file.') }}
                                </p>
                            </div>
                        @else
                            <x-fieldset
                                :title="__('Upload')"
                                :note="__('Images of any type are converted to WebP and stored at least 25% smaller than the file you picked. PDFs are stored as they are. Everything goes to a private disk, reachable only through the app.')"
                                :columns="2"
                            >
                                <x-form.select
                                    name="uploads.type"
                                    :label="__('Document type')"
                                    :options="$documentTypes"
                                    keyed
                                    wire:model.live="uploads.type"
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

                                {{-- Police verification and medical fitness expire, and
                                     a reminder cannot exist without the date. --}}
                                @if (in_array($uploads['type'] ?? '', $this->expiringTypes(), true))
                                    <x-form.date name="uploads.issued_on" :value="$uploads['issued_on'] ?? ''" :label="__('Issued on')" range="past" wire:model="uploads.issued_on" />
                                    <x-form.date name="uploads.expires_on" :value="$uploads['expires_on'] ?? ''" :label="__('Valid until')" range="future" :helper="__('You will be reminded before this date')" wire:model="uploads.expires_on" />
                                @endif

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
                                    <h3 class="t-title text-xl">{{ __('Personal file') }}</h3>
                                    <p class="text-sm leading-6 text-ink-muted">{{ trans_choice('{0}Nothing attached yet|{1}1 document|[2,*]:count documents', $documents->count(), ['count' => $documents->count()]) }}</p>
                                </div>

                                @forelse ($documents as $document)
                                    <div wire:key="doc-{{ $document->id }}" class="flex flex-col gap-3 border-b border-line-soft pb-4 sm:flex-row sm:items-center sm:justify-between">
                                        <div class="flex min-w-0 items-center gap-4">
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

                                                @if ($document->expires_on)
                                                    <p @class([
                                                        't-overline mt-1',
                                                        'text-error' => $document->hasExpired(),
                                                        'text-warning' => ! $document->hasExpired() && $document->expiresSoon(),
                                                        'text-ink-muted' => ! $document->hasExpired() && ! $document->expiresSoon(),
                                                    ])>
                                                        @if ($document->hasExpired())
                                                            {{ __('Expired :date', ['date' => $document->expires_on->format('d/m/Y')]) }}
                                                        @else
                                                            {{ __('Valid until :date', ['date' => $document->expires_on->format('d/m/Y')]) }}
                                                        @endif
                                                    </p>
                                                @endif
                                            </div>
                                        </div>

                                        <div class="flex shrink-0 gap-2">
                                            <x-button variant="ghost" size="sm" href="{{ $document->url() }}" target="_blank">{{ __('View') }}</x-button>
                                            <x-button variant="ghost-danger" size="sm" wire:click="removeDocument({{ $document->id }})" wire:confirm="{{ __('Remove this document from the record?') }}">{{ __('Remove') }}</x-button>
                                        </div>
                                    </div>
                                @empty
                                    <p class="py-6 text-body text-ink-muted">{{ __('Start with the photograph, the qualification certificates and the police verification.') }}</p>
                                @endforelse
                            </section>
                        @endif
                    @endif
                </div>

                <div class="sticky bottom-0 -mx-6 flex flex-col gap-3 border-t border-line-soft bg-surface-raised px-6 py-4 sm:flex-row sm:items-center sm:justify-between">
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
                            <x-button type="submit" wire:loading.attr="disabled" wire:target="save">{{ $this->isEditing() ? __('Save changes') : __('Add staff member') }}</x-button>
                        @endif
                    </div>
                </div>
            </form>
        </x-card>
    </div>
</div>

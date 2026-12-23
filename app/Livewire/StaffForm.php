<?php

namespace App\Livewire;

use App\Exceptions\DomainRefusal;
use App\Http\Requests\StaffRequest;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Concerns\PicksDistricts;
use App\Livewire\Concerns\TracksFormSteps;
use App\Models\Payroll\SalaryTemplate;
use App\Models\Payroll\StaffSalaryStructure;
use App\Models\Role;
use App\Models\Staff;
use App\Services\Payroll\SalaryCompanyRefused;
use App\Services\Payroll\SalarySetupService;
use App\Services\Payroll\StaffCompanyService;
use App\Services\StaffLoginService;
use App\Services\StaffService;
use App\Support\Auth\DefaultPassword;
use App\Support\Forms\PrefixedRules;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Payroll\Rupees;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Appoint a member of staff, or edit one. Same screen, same rules, same service.
 *
 * The component stays thin (ADR-002): it holds the form state, validates with
 * the FormRequest's rules, and hands the data to StaffService. It does not
 * touch a query builder and it does not calculate anything.
 *
 * Validation is the FormRequest's, run step by step. There is deliberately no
 * second rule set for the browser: one source, two moments.
 */
class StaffForm extends Component
{
    use InteractsWithToasts, PicksDistricts, TracksFormSteps, WithFileUploads;

    public ?Staff $staff = null;

    #[Url]
    public int $step = 1;

    /** @var array<string, mixed> */
    public array $form = [];

    /** Temporary uploads, keyed by document type. */
    public array $uploads = [];

    /** @var list<array{key: string, label: string, caption: string, fields: list<string>}> */
    public array $steps = [];

    /** A district being typed under "+ Add a district", by address. */
    public array $newDistrict = ['current' => '', 'permanent' => ''];

    public function mount(?Staff $staff = null): void
    {
        abort_unless(auth()->check(), 403);

        // Editing a record or appointing somebody is the page's Edit or Add
        // (Settings -> Permissions); the directory itself is only View.
        abort_unless(Gate::allows($staff?->exists ? 'staff.view:edit' : 'staff.view:add'), 403);

        $this->steps = self::stepDefinition();

        if (! $this->canSetSalary()) {
            $this->steps = array_values(array_filter($this->steps, fn (array $s) => $s['key'] !== 'salary'));
        }

        $this->step = max(1, min($this->step, count($this->steps)));

        $this->form = $staff?->exists ? $this->fromStaff($staff) : $this->blankForm();
        $this->staff = $staff?->exists ? $staff : null;
        $this->form += $this->salaryFields();
        $this->form += $this->companyFields();

        // After the record: the rules for a step know whose record it is.
        $this->settleSteps($this->staff !== null);
    }

    /** @return list<array{key: string, label: string, caption: string, fields: list<string>}> */
    public static function stepDefinition(): array
    {
        return [
            [
                'key' => 'appointment', 'label' => __('Appointment'), 'caption' => __('Post, department and role'),
                'fields' => ['employee_code', 'role_id', 'designation_code', 'department_code', 'employment_type_code', 'joined_on', 'status_code', 'left_on', 'leaving_reason', 'is_teaching', 'reports_to_id'],
            ],
            [
                'key' => 'person', 'label' => __('Personal'), 'caption' => __('Identity and statutory details'),
                'fields' => ['first_name', 'middle_name', 'last_name', 'dob', 'gender', 'blood_group', 'category_code', 'religion_code', 'nationality', 'marital_status_code', 'father_name', 'spouse_name', 'aadhaar', 'pan', 'is_cwsn', 'udid'],
            ],
            [
                'key' => 'contact', 'label' => __('Contact'), 'caption' => __('Address and emergency contact'),
                'fields' => ['mobile', 'alternate_mobile', 'email', 'current_address', 'current_city', 'current_state_code', 'current_district_id', 'current_pin', 'permanent_address', 'permanent_city', 'permanent_state_code', 'permanent_district_id', 'permanent_pin', 'emergency_name', 'emergency_relationship', 'emergency_mobile'],
            ],
            [
                'key' => 'qualification', 'label' => __('Qualification'), 'caption' => __('Degrees, TET and experience'),
                'fields' => ['highest_qualification_code', 'professional_qualification', 'specialisation', 'subjects_taught', 'classes_taught', 'experience_years', 'previous_employer', 'previous_designation', 'is_tet_qualified', 'tet_roll_no', 'tet_year', 'training_hours', 'teacher_code'],
            ],
            [
                'key' => 'statutory', 'label' => __('Statutory'), 'caption' => __('PF, ESI and bank'),
                'fields' => ['pf_uan', 'esi_number', 'bank_code', 'bank_account_no', 'bank_ifsc', 'notes'],
            ],
            // Payroll's: only a payroll.structure holder gets this step (mount()).
            [
                'key' => 'salary', 'label' => __('Salary'), 'caption' => __('Monthly salary and break-up'),
                'fields' => ['monthly_salary', 'salary_breakup', 'salary_template_id'],
            ],
            [
                'key' => 'documents', 'label' => __('Documents'), 'caption' => __('Photograph and personal file'),
                'fields' => [],
            ],
        ];
    }

    /** The Salary step's number, for links that open the form on it (a payroll.structure holder's numbering). */
    public static function salaryStep(): int
    {
        return array_search('salary', array_column(self::stepDefinition(), 'key'), true) + 1;
    }

    /**
     * What goes in a personal file - the school's own list (Settings -> Lists
     * -> Staff document types), which starts with what a CBSE or CISCE
     * inspection asks to see.
     *
     * @return array<string, string>
     */
    public static function documentTypes(): array
    {
        return app(LookupCatalogue::class)->options('staff_document_type');
    }

    /** The types that carry a date because they expire - police verification, medical fitness. */
    public static function expiringTypes(): array
    {
        return app(LookupCatalogue::class)->codesMappedTo('staff_document_type', 'EXPIRING');
    }

    /** Whether the chosen status still has the person on the roll. */
    public function isOnRoll(): bool
    {
        return in_array(
            app(LookupCatalogue::class)->mapsTo('staff_status', $this->form['status_code'] ?? ''),
            ['ACTIVE', 'ON_LEAVE', null],
            true,
        );
    }

    /** @return array<string, mixed> */
    private function blankForm(): array
    {
        return [
            'joined_on' => now()->toDateString(),
            'status_code' => app(LookupCatalogue::class)->firstMappedTo('staff_status', 'ACTIVE'),
            'nationality' => 'IN',
            'employment_type_code' => 'PERMANENT',
            'is_teaching' => true,
            'is_tet_qualified' => false,
            'is_cwsn' => false,
            'role_id' => Role::query()->where('code', 'teacher')->value('id'),
            'permanent_same' => true,
        ];
    }

    /** @return array<string, mixed> */
    private function fromStaff(Staff $staff): array
    {
        return array_merge(
            $staff->only([
                'employee_code', 'role_id', 'designation_code', 'department_code',
                'employment_type_code', 'status_code', 'is_teaching', 'reports_to_id',
                'first_name', 'middle_name', 'last_name', 'gender', 'blood_group',
                'category_code', 'religion_code', 'nationality', 'marital_status_code',
                'father_name', 'spouse_name', 'aadhaar', 'pan', 'is_cwsn', 'udid',
                'mobile', 'alternate_mobile', 'email',
                'current_address', 'current_city', 'current_district_id', 'current_state_code', 'current_pin',
                'permanent_address', 'permanent_city', 'permanent_district_id', 'permanent_state_code', 'permanent_pin',
                'emergency_name', 'emergency_relationship', 'emergency_mobile',
                'highest_qualification_code', 'professional_qualification', 'specialisation',
                'subjects_taught', 'classes_taught', 'experience_years',
                'previous_employer', 'previous_designation',
                'is_tet_qualified', 'tet_roll_no', 'tet_year', 'training_hours', 'teacher_code',
                'pf_uan', 'esi_number', 'bank_code', 'bank_account_no', 'bank_ifsc',
                'notes',
            ]),
            [
                'joined_on' => $staff->joined_on?->toDateString(),
                'left_on' => $staff->left_on?->toDateString(),
                'leaving_reason' => (string) $staff->leaving_reason,
                'dob' => $staff->dob?->toDateString(),
                'permanent_same' => self::permanentIsSame($staff),
            ],
        );
    }

    /** The address parts "Same as current address" copies across on save. */
    private const ADDRESS_PARTS = ['address', 'city', 'state_code', 'district_id', 'pin'];

    /**
     * Whether a saved record's permanent address is the current one - copied
     * when the tick was on, or left empty by an older record ("leave blank if
     * same"). Either way the tick opens ticked.
     */
    private static function permanentIsSame(Staff $staff): bool
    {
        $parts = collect(self::ADDRESS_PARTS);

        return $parts->every(fn ($part) => blank($staff->{'permanent_'.$part}))
            || $parts->every(fn ($part) => (string) $staff->{'permanent_'.$part} === (string) $staff->{'current_'.$part});
    }

    // ================================================================= salary

    /**
     * Whether this person may see and set salaries here. Payroll's own
     * ability (licence-gated with the Payroll module): without it the form
     * shows no salary at all and never writes one.
     */
    public function canSetSalary(): bool
    {
        return Gate::allows('payroll.structure');
    }

    /**
     * The salary block's starting values: the monthly figure in force when a
     * new one would start, and the template it follows, if any.
     *
     * @return array{monthly_salary: ?string, salary_breakup: bool, salary_template_id: ?int}
     */
    private function salaryFields(): array
    {
        $current = $this->currentSalary();

        return [
            'monthly_salary' => $current?->gross,
            'salary_breakup' => $current?->template_id !== null,
            'salary_template_id' => $current?->template_id,
        ];
    }

    /** The salary version a figure typed here would replace - the one in force on defaultSalaryFrom(). */
    public function currentSalary(): ?StaffSalaryStructure
    {
        if ($this->staff === null || ! $this->canSetSalary()) {
            return null;
        }

        $service = app(SalarySetupService::class);

        return $service->structureOn($this->staff, $service->defaultSalaryFrom($this->staff));
    }

    /**
     * A break-up made by hand on Salary setup (or pay by the hour): this form
     * shows it but does not change it, or one typed figure would wipe it.
     */
    public function salaryIsCustom(?StaffSalaryStructure $current): bool
    {
        return $current !== null
            && ($current->isHourly() || ($current->template_id === null && app(SalarySetupService::class)->hasBreakup($current)));
    }

    /** Unticking "Break up salary" forgets the template. */
    public function updatedFormSalaryBreakup(mixed $value): void
    {
        if (! $value) {
            $this->form['salary_template_id'] = null;
        }
    }

    /**
     * Save the typed monthly salary for $person when it says something new.
     * Runs inside the same transaction as the staff record, so a refusal
     * leaves nothing half saved.
     */
    private function saveSalary(Staff $person, bool $isNew): void
    {
        if (! $this->canSetSalary()) {
            return;
        }

        $monthly = $this->typedMonthly();

        if ($monthly === '') {
            return;
        }

        $service = app(SalarySetupService::class);
        $templateId = ! empty($this->form['salary_breakup']) && filled($this->form['salary_template_id'] ?? null)
            ? (int) $this->form['salary_template_id']
            : null;

        if (! $isNew) {
            $current = $service->structureOn($person, $service->defaultSalaryFrom($person));

            if ($this->salaryIsCustom($current)) {
                return;
            }

            if ($current !== null
                && Rupees::cmp($current->gross, $monthly) === 0
                && ($current->template_id === null ? null : (int) $current->template_id) === $templateId) {
                return;
            }
        }

        $service->saveMonthlySalary($person, $monthly, null, $templateId);
    }

    // ====================================================== salary company

    /** The salary's form keys that are Payroll's, never columns StaffService writes. */
    private const COMPANY_KEYS = ['salary_company_mode', 'salary_company_id', 'salary_company_shares'];

    /**
     * "Salary booked in" (multi-company plan §5.5) - only for a school with
     * more than one accounts company, and only for somebody who sets salaries.
     */
    public function showsSalaryCompany(): bool
    {
        return $this->canSetSalary() && app(StaffCompanyService::class)->multiCompany();
    }

    /** @return array{salary_company_mode: string, salary_company_id: string, salary_company_shares: list<array{company_id: string, percent: string}>} */
    private function companyFields(): array
    {
        $values = app(StaffCompanyService::class)->formValues($this->staff);

        return [
            'salary_company_mode' => $values['mode'],
            'salary_company_id' => $values['company_id'],
            'salary_company_shares' => $values['shares'],
        ];
    }

    public function addShareRow(): void
    {
        $this->form['salary_company_shares'][] = ['company_id' => '', 'percent' => ''];
    }

    public function removeShareRow(int $index): void
    {
        if (count($this->form['salary_company_shares'] ?? []) <= 2) {
            return;
        }

        unset($this->form['salary_company_shares'][$index]);
        $this->form['salary_company_shares'] = array_values($this->form['salary_company_shares']);
    }

    /** The percents typed so far, added up - shown under the rows. */
    public function shareTotal(): string
    {
        $total = '0.00';
        foreach ($this->form['salary_company_shares'] ?? [] as $row) {
            $percent = trim(str_replace(['%', ' ', ','], '', (string) ($row['percent'] ?? '')));
            if (is_numeric($percent)) {
                $total = bcadd($total, $percent, 2);
            }
        }

        return $total;
    }

    /**
     * Save where the salary is booked. Runs inside the staff record's
     * transaction, so a refusal leaves nothing half saved.
     */
    private function saveSalaryCompany(Staff $person): void
    {
        if (! $this->showsSalaryCompany()) {
            return;
        }

        app(StaffCompanyService::class)->save(
            $person,
            ($this->form['salary_company_mode'] ?? 'one') === 'split' ? 'split' : 'one',
            $this->form['salary_company_id'] ?? null,
            array_values($this->form['salary_company_shares'] ?? []),
        );
    }

    /** The service's field -> the form's: company_id, shares, shares.1.percent. */
    private static function companyErrorKey(?string $field): string
    {
        return match (true) {
            $field === 'company_id' => 'form.salary_company_id',
            $field !== null && str_starts_with($field, 'shares.') => 'form.salary_company_'.$field,
            default => 'form.salary_company_shares',
        };
    }

    /** The monthly figure as typed, without commas, spaces or the rupee sign. */
    private function typedMonthly(): string
    {
        return str_replace([',', '₹', ' '], '', trim((string) ($this->form['monthly_salary'] ?? '')));
    }

    /**
     * What the chosen template makes of the typed figure - shown under the
     * switch, worked out by the service, never here.
     *
     * @return array{rows: list<array{name: string, amount: string}>, unallocated: string, error: ?string}|null
     */
    public function salarySplit(): ?array
    {
        $templateId = $this->form['salary_template_id'] ?? null;
        $monthly = $this->typedMonthly();

        if (! $this->canSetSalary() || empty($this->form['salary_breakup']) || ! filled($templateId) || $monthly === '' || ! is_numeric($monthly)) {
            return null;
        }

        $template = SalaryTemplate::query()->with('lines.component')->find((int) $templateId);

        if ($template === null) {
            return null;
        }

        try {
            $split = app(SalarySetupService::class)->splitGross($template, $monthly);
        } catch (DomainRefusal $e) {
            return ['rows' => [], 'unallocated' => '0.00', 'error' => $e->getMessage()];
        }

        $names = $template->lines->mapWithKeys(fn ($line) => [(int) $line->component_id => (string) $line->component?->name])->all();
        $rows = [];

        foreach ($split['amounts'] as $componentId => $amount) {
            $rows[] = ['name' => $names[(int) $componentId] ?? '', 'amount' => (string) $amount];
        }

        return ['rows' => $rows, 'unallocated' => (string) $split['unallocated'], 'error' => null];
    }

    /** @return array<int, string> the active templates, plus the one this person is on if it was switched off */
    private function templateOptions(): array
    {
        if (! $this->canSetSalary()) {
            return [];
        }

        $options = app(SalarySetupService::class)->templates(true)->pluck('name', 'id')->all();
        $current = $this->form['salary_template_id'] ?? null;

        if (filled($current) && ! isset($options[(int) $current]) && ($name = SalaryTemplate::query()->whereKey((int) $current)->value('name'))) {
            $options[(int) $current] = __(':value (inactive)', ['value' => $name]);
        }

        return $options;
    }

    /** A new state clears the district chosen under the old one (PicksDistricts). */
    public function updatedForm(mixed $value, ?string $key = null): void
    {
        $this->stateChanged((string) $key);
    }

    /** @return list<string> */
    protected function districtAddresses(): array
    {
        return ['current', 'permanent'];
    }

    public function isEditing(): bool
    {
        return $this->staff !== null;
    }

    public function currentKey(): string
    {
        return $this->steps[$this->step - 1]['key'] ?? 'appointment';
    }

    /**
     * The code this appointment will carry. An existing record shows the one it
     * has; a new one shows what is coming, and says it is assigned on save.
     */
    public function employeeCode(): string
    {
        return $this->staff?->employee_code
            ?? app(StaffService::class)->previewNextEmployeeCode();
    }

    /** Rules for one step, keyed the way the form binds them. */
    private function rulesForStep(int $step): array
    {
        $all = StaffRequest::rulesFor($this->staff?->id, 'form.');
        $fields = $this->steps[$step - 1]['fields'] ?? [];
        $rules = [];

        foreach ($fields as $field) {
            if (isset($all[$field])) {
                $rules["form.{$field}"] = $all[$field];
            }
        }

        return $rules;
    }

    /** @return array<string, string> */
    private function prefixedMessages(): array
    {
        return PrefixedRules::messages(StaffRequest::messageSet());
    }

    /**
     * Every field gets a readable name, not only the ones the FormRequest
     * spells out - otherwise the clerk reads "The form.first name field is
     * required."
     *
     * @return array<string, string>
     */
    private function prefixedAttributes(): array
    {
        return PrefixedRules::attributes(
            StaffRequest::rulesFor($this->staff?->id),
            StaffRequest::attributeNames(),
        );
    }

    public function next(): void
    {
        $this->validate($this->rulesForStep($this->step), $this->prefixedMessages(), $this->prefixedAttributes());
        $this->markPassed($this->step);

        $this->step = min($this->step + 1, count($this->steps));
    }

    public function previous(): void
    {
        // Going back never validates - it would trap someone who opened the
        // wrong step and just wants out.
        $this->step = max(1, $this->step - 1);
    }

    public function goToStep(int $step): void
    {
        $step = max(1, min($step, count($this->steps)));

        // Jumping forward still has to pass the steps in between.
        if ($step > $this->step) {
            for ($i = $this->step; $i < $step; $i++) {
                $this->validate($this->rulesForStep($i), $this->prefixedMessages(), $this->prefixedAttributes());
                $this->markPassed($i);
            }
        }

        $this->step = $step;
    }

    public function save(StaffService $staff): void
    {
        if ($this->denies($this->staff ? 'staff.view:edit' : 'staff.view:add')) {
            return;
        }

        // Everything, not just this step: a jump could have skipped one.
        $rules = [];

        for ($i = 1; $i <= count($this->steps); $i++) {
            $rules += $this->rulesForStep($i);
        }

        try {
            $this->validate($rules, $this->prefixedMessages(), $this->prefixedAttributes());
        } catch (ValidationException $e) {
            $this->forgetFailedSteps(array_keys($e->validator->errors()->toArray()));
            $this->step = $this->firstStepWithError(array_keys($e->validator->errors()->toArray()));

            throw $e;
        }

        // The salary is Payroll's (SalarySetupService), never a column the
        // form writes: a user without payroll.structure cannot touch it.
        $data = Arr::except($this->form, ['gross_salary', 'monthly_salary', 'salary_breakup', 'salary_template_id', 'permanent_same', ...self::COMPANY_KEYS]);

        // "Same as current address" stores the current address as the
        // permanent one too, so reports never find it empty.
        if (! empty($this->form['permanent_same'])) {
            foreach (self::ADDRESS_PARTS as $part) {
                $data['permanent_'.$part] = $data['current_'.$part] ?? null;
            }
        }
        $isNew = $this->staff === null;

        try {
            $person = DB::transaction(function () use ($staff, $data, $isNew) {
                $person = $isNew
                    ? $staff->appoint($data, auth()->id())
                    : $staff->update($this->staff, $data, auth()->id());

                $this->saveSalary($person, $isNew);

                try {
                    $this->saveSalaryCompany($person);
                } catch (DomainRefusal $e) {
                    throw new SalaryCompanyRefused($e->getMessage(), $e->field);
                }

                return $person;
            });
        } catch (SalaryCompanyRefused $e) {
            $this->addError(self::companyErrorKey($e->field), $e->getMessage());
            $this->step = $this->firstStepWithError(['form.monthly_salary']);

            return;
        } catch (DomainRefusal $e) {
            $this->addError($e->field === 'template_id' ? 'form.salary_template_id' : 'form.monthly_salary', $e->getMessage());
            $this->step = $this->firstStepWithError(['form.monthly_salary']);

            return;
        }

        // A new person gets a login on the way in (StaffService::appoint);
        // the office is told which, so it can pass the password on.
        session()->flash('status', match (true) {
            $this->staff !== null => __(':name has been updated.', ['name' => $person->fullName()]),
            $person->user_id !== null => __(':name has been added as :code. They can sign in with :email and the password :password. They will be asked to choose a new password the first time.', [
                'name' => $person->fullName(),
                'code' => $person->employee_code,
                'email' => $person->user?->email,
                'password' => DefaultPassword::value(),
            ]),
            default => __(':name has been added as :code. No login was made: :reason', [
                'name' => $person->fullName(),
                'code' => $person->employee_code,
                'reason' => app(StaffLoginService::class)->whyNoDefaultLogin($person),
            ]),
        });

        $this->redirectRoute('staff.index', navigate: true);
    }

    /**
     * Attach a document. Everything goes through UploadHandler - images become
     * WebP at least 25% smaller, PDFs are stored as they are, and both land on
     * a private disk (8.7).
     *
     * Deliberately NOT called upload(): WithFileUploads puts its own upload()
     * on $wire, so wire:click="upload" calls Livewire's internal file-upload
     * API and dies in the browser with nothing on the server to show for it.
     */
    #[Can('staff.view:edit')]
    public function storeDocument(StaffService $staff): void
    {
        abort_unless($this->staff !== null, 400);

        $this->validate([
            'uploads.type' => ['required', Rule::in(app(LookupCatalogue::class)->codes('staff_document_type', activeOnly: true))],
            'uploads.file' => ['required', 'file', 'max:8192', 'mimes:jpg,jpeg,png,webp,gif,bmp,avif,pdf'],
            'uploads.issued_on' => ['nullable', 'date', 'before_or_equal:'.now()->toDateString()],
            'uploads.expires_on' => ['nullable', 'date', 'after:'.now()->subYears(5)->toDateString()],
        ], [
            'uploads.file.required' => __('Choose a file to upload.'),
            'uploads.file.max' => __('That file is larger than 8 MB.'),
            'uploads.file.mimes' => __('Upload an image or a PDF.'),
            'uploads.type.required' => __('Pick what this document is.'),
            'uploads.issued_on.before_or_equal' => __('A certificate cannot be issued in the future.'),
        ]);

        $document = $staff->attachDocument(
            $this->staff,
            $this->uploads['type'],
            $this->uploads['file'],
            auth()->id(),
            $this->uploads['issued_on'] ?? null,
            $this->uploads['expires_on'] ?? null,
        );

        $this->uploads = [];

        $this->toast(__('Uploaded :name — stored as :format, :percent% smaller.', [
            'name' => $document->original_name,
            'format' => strtoupper($document->extension),
            'percent' => $document->reductionPercent(),
        ]));
    }

    #[Can('staff.view:edit')]
    public function removeDocument(int $id, StaffService $staff): void
    {
        abort_unless($this->staff !== null, 400);

        $document = $this->staff->documents()->findOrFail($id);
        $name = $document->original_name;

        $staff->removeDocument($document);

        $this->toast(__('Removed :name.', ['name' => $name]));
    }

    /** Send the user to the step that actually has the problem. */
    private function firstStepWithError(array $keys): int
    {
        $fields = array_map(fn (string $key) => str_replace('form.', '', $key), $keys);

        foreach ($this->steps as $index => $step) {
            if (array_intersect($fields, $step['fields'])) {
                return $index + 1;
            }
        }

        return $this->step;
    }

    /** @return array<string, array<string|int, string>> */
    public function options(): array
    {
        $catalogue = app(LookupCatalogue::class);

        return [
            'roles' => Role::query()->forStaff()->ordered()->pluck('name', 'id')->all(),
            'designations' => $catalogue->options('designation'),
            'departments' => $catalogue->options('department'),
            'employment_types' => $catalogue->options('employment_type'),
            'qualifications' => $catalogue->options('qualification'),
            'marital_statuses' => $catalogue->options('marital_status'),
            'genders' => $catalogue->options('gender'),
            'blood_groups' => $catalogue->options('blood_group'),
            'categories' => $catalogue->options('category'),
            'religions' => $catalogue->options('religion'),
            'nationalities' => $catalogue->options('nationality'),
            'relationships' => $catalogue->options('relationship'),
            'statuses' => $this->listOptions('staff_status', 'status_code'),
            // Nobody reports to themselves, so the person being edited is not
            // in their own list.
            'managers' => Staff::query()
                ->active()
                ->when($this->staff, fn ($q) => $q->whereKeyNot($this->staff->id))
                ->orderBy('first_name')
                ->get()
                ->mapWithKeys(fn (Staff $s) => [$s->id => $s->fullName().' — '.$s->postLabel()])
                ->all(),
            'states' => $catalogue->options('state'),
            // The bank they hold stays pickable even if it was switched off.
            'banks' => $this->listOptions('bank', 'bank_code'),
        ];
    }

    /**
     * A list's active values, plus the one this person already holds if it
     * has been switched off since.
     *
     * @return array<string, string>
     */
    private function listOptions(string $type, string $field): array
    {
        $catalogue = app(LookupCatalogue::class);
        $options = $catalogue->options($type);
        $current = $this->form[$field] ?? null;

        if ($current && ! isset($options[$current]) && ($label = $catalogue->labelFor($type, $current))) {
            $options[$current] = __(':value (inactive)', ['value' => $label]);
        }

        return $options;
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        return view('livewire.staff-form', [
            'options' => $this->options(),
            'documentTypes' => self::documentTypes(),
            'documents' => $this->staff?->documents()->latest()->get() ?? collect(),
            'employeeCode' => $this->employeeCode(),
            'districts' => $this->allDistrictOptions(),
            'districtHelpers' => $this->districtHelpers($this->staff),
            'guide' => $this->guideSteps(),
            'canSetSalary' => $this->canSetSalary(),
            'salaryNow' => $current = $this->currentSalary(),
            'salaryCustom' => $this->salaryIsCustom($current),
            'salaryFrom' => $this->staff !== null && $this->canSetSalary() ? app(SalarySetupService::class)->defaultSalaryFrom($this->staff) : null,
            'salaryTemplates' => $this->templateOptions(),
            'salarySplit' => $this->salarySplit(),
            'showsSalaryCompany' => $showsCompany = $this->showsSalaryCompany(),
            'salaryCompanies' => $showsCompany ? app(StaffCompanyService::class)->companyOptions() : [],
        ]);
    }

    /**
     * The walk-through balloons for the step somebody is standing on - one
     * guide per step (staff-form-<key>), as the student form has. Each
     * balloon names a real thing on the page (`data-guide`); one whose thing
     * is not on screen (the Teaching boxes for non-teaching staff, the
     * header Save on a phone) is skipped.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        $editing = $this->isEditing();

        $save = $editing
            ? ['target' => '[data-guide="save"]', 'title' => __('Save changes'), 'body' => __('Saves what you changed on every step. You can press it from any step. Nothing is saved until you press it.')]
            : ['target' => '[data-guide="save"]', 'title' => __('Add staff member'), 'body' => __('Saves the new person and gives the employee code. It checks every step first. Nothing is saved until you press it.')];
        $back = ['target' => '[data-guide="back"]', 'title' => __('Back'), 'body' => __('Goes to the step before. What you typed stays.')];
        $continue = fn (string $next) => ['target' => '[data-guide="continue"]', 'title' => __('Continue'), 'body' => __('Checks this step and opens the next one, :next. A field with a red star must be filled first.', ['next' => $next])];

        $steps = match ($this->currentKey()) {
            'appointment' => [
                ['target' => '[data-guide="form-steps"]', 'title' => $editing ? __('Edit a staff member') : __('Six short steps'), 'body' => __('The form has six steps. This list shows where you are, and a tick means a step is done. Tap a step to go to it.')],
                ['target' => '[data-guide="appointment"]', 'title' => __('Post and joining'), 'body' => __('The employee code is given by the system, so you do not type it. Fill the date of joining, the designation and the employment type.')],
                ['target' => '[data-guide="role"]', 'title' => __('Role in the system'), 'body' => __('The role decides what this person can open after they sign in. A teacher gets Teacher, an accountant gets Accountant.')],
                ['target' => '[data-guide="teaching"]', 'title' => __('Teaching staff'), 'body' => __('Tick this for a teacher. Untick it for office, accounts and support staff.')],
                $continue(__('Personal')),
                $save,
                ['target' => '[data-guide="cancel"]', 'title' => __('Cancel'), 'body' => __('Goes back to the staff list without saving.')],
            ],
            'person' => [
                ['target' => '[data-guide="person"]', 'title' => __('Name as on the certificates'), 'body' => __('Type the name exactly as on the degree certificates. It is printed on the experience certificate. Fill the date of birth and gender too.')],
                ['target' => '[data-guide="flags"]', 'title' => __('Disability'), 'body' => __('Tick this only if it is true. A box for the number then appears, and it must be filled.')],
                $back,
                $continue(__('Contact')),
                $save,
            ],
            'contact' => [
                ['target' => '[data-guide="contact"]', 'title' => __('Phone and email'), 'body' => __('Type the 10-digit mobile number. School alerts go to this number.')],
                ['target' => '[data-guide="current-address"]', 'title' => __('Where they live now'), 'body' => __('Type the house and street. Pick the State first, then the District. Then type the city and the 6-digit PIN code.')],
                ['target' => '[data-guide="permanent-address"]', 'title' => __('Permanent address'), 'body' => __('Tick Same as current address when they live at their permanent home. Untick it to type a different permanent address.')],
                ['target' => '[data-guide="emergency"]', 'title' => __('Who to call'), 'body' => __('Someone the school can call if this person falls ill at school. If you type a name, type a mobile number too.')],
                $back,
                $continue(__('Qualification')),
                $save,
            ],
            'qualification' => [
                ['target' => '[data-guide="qualification"]', 'title' => __('Degrees'), 'body' => __('Pick the highest qualification. Add B.Ed or D.El.Ed and the total years of work.')],
                ['target' => '[data-guide="teaching-subjects"]', 'title' => __('What they teach'), 'body' => __('Type the subjects and the classes, with a comma between each, like Maths, Science.')],
                ['target' => '[data-guide="board-needs"]', 'title' => __('TET and training'), 'body' => __('Tick TET / CTET if the teacher has passed it, then type the roll number. Fill the training hours for this year.')],
                ['target' => '[data-guide="previous"]', 'title' => __('Last job'), 'body' => __('Fill the last school or office and the post held there. Leave it empty for a first job.')],
                $back,
                $continue(__('Statutory')),
                $save,
            ],
            'statutory' => [
                ['target' => '[data-guide="pf"]', 'title' => __('PF and ESI'), 'body' => __('Type the PF UAN and the ESI number if the person has them. Leave them empty until they are given.')],
                ['target' => '[data-guide="bank"]', 'title' => __('Bank account'), 'body' => __('The salary is paid into this account. Check the account number and the IFSC twice.')],
                ['target' => '[data-guide="notes"]', 'title' => __('Notes'), 'body' => __('Anything the office should remember. Only administrators see it.')],
                $back,
                $continue($this->canSetSalary() ? __('Salary') : __('Documents')),
                $save,
            ],
            'salary' => [
                ['target' => '[data-guide="salary"]', 'title' => __('Monthly salary'), 'body' => __('Type the salary for one month. Payroll pays it from the date shown under the box. Tick Break up salary only if the school splits it into parts like Basic and HRA.')],
                $back,
                $continue(__('Documents')),
                $save,
            ],
            default => $editing
                ? [
                    ['target' => '[data-guide="upload"]', 'title' => __('Upload a document'), 'body' => __('Pick the document type, then choose the file - a photo or a PDF. Photos are made smaller. All files are kept private.')],
                    ['target' => '[data-guide="upload-button"]', 'title' => __('Upload document'), 'body' => __('Saves the file to this person at once. It then shows in the list below.')],
                    ['target' => '[data-guide="attached"]', 'title' => __('Personal file'), 'body' => __('Every file this person has. View opens it. Remove takes it off after you say yes.')],
                    $back,
                    ['target' => '[data-guide="save-bottom"]', 'title' => __('Save changes'), 'body' => __('Saves what you changed on the other steps. Documents are saved when you upload them.')],
                ]
                : [
                    ['target' => '[data-guide="save-first"]', 'title' => __('Save first'), 'body' => __('Documents can be added only after the person is saved.')],
                    ['target' => '[data-guide="save-bottom"]', 'title' => __('Add staff member'), 'body' => __('Saves the new person and gives the employee code. You are then brought back to this step to upload the photo and documents.')],
                    $back,
                ],
        };

        return array_values(array_filter($steps));
    }
}

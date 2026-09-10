<?php

namespace App\Livewire;

use App\Http\Requests\StaffRequest;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Role;
use App\Models\Staff;
use App\Services\StaffService;
use App\Support\Forms\PrefixedRules;
use App\Support\Lookups\LookupCatalogue;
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
    use InteractsWithToasts, WithFileUploads;

    public ?Staff $staff = null;

    #[Url]
    public int $step = 1;

    /** @var array<string, mixed> */
    public array $form = [];

    /** Temporary uploads, keyed by document type. */
    public array $uploads = [];

    /** @var list<array{key: string, label: string, caption: string, fields: list<string>}> */
    public array $steps = [];

    public function mount(?Staff $staff = null): void
    {
        abort_unless(auth()->check(), 403);

        $this->steps = self::stepDefinition();
        $this->step = max(1, min($this->step, count($this->steps)));

        $this->form = $staff?->exists ? $this->fromStaff($staff) : $this->blankForm();
        $this->staff = $staff?->exists ? $staff : null;
    }

    /** @return list<array{key: string, label: string, caption: string, fields: list<string>}> */
    public static function stepDefinition(): array
    {
        return [
            [
                'key' => 'appointment', 'label' => __('Appointment'), 'caption' => __('Post, department and role'),
                'fields' => ['employee_code', 'role_id', 'designation_code', 'department_code', 'employment_type_code', 'joined_on', 'status', 'left_on', 'is_teaching', 'reports_to_id'],
            ],
            [
                'key' => 'person', 'label' => __('Personal'), 'caption' => __('Identity and statutory details'),
                'fields' => ['first_name', 'middle_name', 'last_name', 'dob', 'gender', 'blood_group', 'category_code', 'religion_code', 'nationality', 'marital_status_code', 'father_name', 'spouse_name', 'aadhaar', 'pan', 'is_cwsn', 'udid'],
            ],
            [
                'key' => 'contact', 'label' => __('Contact'), 'caption' => __('Address and emergency contact'),
                'fields' => ['mobile', 'alternate_mobile', 'email', 'current_address', 'current_city', 'current_district', 'current_state', 'current_pin', 'permanent_address', 'permanent_city', 'permanent_district', 'permanent_state', 'permanent_pin', 'emergency_name', 'emergency_relationship', 'emergency_mobile'],
            ],
            [
                'key' => 'qualification', 'label' => __('Qualification'), 'caption' => __('Degrees, TET and experience'),
                'fields' => ['highest_qualification_code', 'professional_qualification', 'specialisation', 'subjects_taught', 'classes_taught', 'experience_years', 'previous_employer', 'previous_designation', 'is_tet_qualified', 'tet_roll_no', 'tet_year', 'training_hours', 'teacher_code'],
            ],
            [
                'key' => 'statutory', 'label' => __('Statutory'), 'caption' => __('PF, ESI and bank'),
                'fields' => ['pf_uan', 'esi_number', 'bank_name', 'bank_account_no', 'bank_ifsc', 'gross_salary', 'notes'],
            ],
            [
                'key' => 'documents', 'label' => __('Documents'), 'caption' => __('Photograph and personal file'),
                'fields' => [],
            ],
        ];
    }

    /**
     * What a CBSE or CISCE inspection asks to see in a personal file. Police
     * verification and medical fitness carry dates because they expire.
     *
     * @return array<string, string>
     */
    public static function documentTypes(): array
    {
        return [
            'staff_photo' => __('Photograph'),
            'aadhaar' => __('Aadhaar card'),
            'pan' => __('PAN card'),
            'qualification_10' => __('Class X certificate'),
            'qualification_12' => __('Class XII certificate'),
            'qualification_graduation' => __('Graduation degree'),
            'qualification_post_graduation' => __('Post graduation degree'),
            'professional_degree' => __('B.Ed / professional degree'),
            'tet_certificate' => __('CTET / TET certificate'),
            'experience_certificate' => __('Experience certificate'),
            'relieving_letter' => __('Relieving letter from last school'),
            'appointment_letter' => __('Appointment letter, signed'),
            'police_verification' => __('Police verification'),
            'medical_fitness' => __('Medical fitness certificate'),
            'bank_proof' => __('Cancelled cheque / passbook'),
            'caste_certificate' => __('Caste certificate'),
            'disability_certificate' => __('Disability certificate'),
            'training_certificate' => __('In-service training certificate'),
            'other' => __('Other'),
        ];
    }

    /** The two the board asks for with a date on them. */
    public static function expiringTypes(): array
    {
        return ['police_verification', 'medical_fitness'];
    }

    /** @return array<string, mixed> */
    private function blankForm(): array
    {
        return [
            'joined_on' => now()->toDateString(),
            'status' => 'ACTIVE',
            'nationality' => 'IN',
            'employment_type_code' => 'PERMANENT',
            'is_teaching' => true,
            'is_tet_qualified' => false,
            'is_cwsn' => false,
            'role_id' => Role::query()->where('code', 'teacher')->value('id'),
        ];
    }

    /** @return array<string, mixed> */
    private function fromStaff(Staff $staff): array
    {
        return array_merge(
            $staff->only([
                'employee_code', 'role_id', 'designation_code', 'department_code',
                'employment_type_code', 'status', 'is_teaching', 'reports_to_id',
                'first_name', 'middle_name', 'last_name', 'gender', 'blood_group',
                'category_code', 'religion_code', 'nationality', 'marital_status_code',
                'father_name', 'spouse_name', 'aadhaar', 'pan', 'is_cwsn', 'udid',
                'mobile', 'alternate_mobile', 'email',
                'current_address', 'current_city', 'current_district', 'current_state', 'current_pin',
                'permanent_address', 'permanent_city', 'permanent_district', 'permanent_state', 'permanent_pin',
                'emergency_name', 'emergency_relationship', 'emergency_mobile',
                'highest_qualification_code', 'professional_qualification', 'specialisation',
                'subjects_taught', 'classes_taught', 'experience_years',
                'previous_employer', 'previous_designation',
                'is_tet_qualified', 'tet_roll_no', 'tet_year', 'training_hours', 'teacher_code',
                'pf_uan', 'esi_number', 'bank_name', 'bank_account_no', 'bank_ifsc',
                'gross_salary', 'notes',
            ]),
            [
                'joined_on' => $staff->joined_on?->toDateString(),
                'left_on' => $staff->left_on?->toDateString(),
                'dob' => $staff->dob?->toDateString(),
            ],
        );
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
            }
        }

        $this->step = $step;
    }

    public function save(StaffService $staff): void
    {
        // Everything, not just this step: a jump could have skipped one.
        $rules = [];

        for ($i = 1; $i <= count($this->steps); $i++) {
            $rules += $this->rulesForStep($i);
        }

        try {
            $this->validate($rules, $this->prefixedMessages(), $this->prefixedAttributes());
        } catch (ValidationException $e) {
            $this->step = $this->firstStepWithError(array_keys($e->validator->errors()->toArray()));

            throw $e;
        }

        $person = $this->staff
            ? $staff->update($this->staff, $this->form, auth()->id())
            : $staff->appoint($this->form, auth()->id());

        session()->flash('status', $this->staff
            ? __(':name has been updated.', ['name' => $person->fullName()])
            : __(':name has been added as :code.', ['name' => $person->fullName(), 'code' => $person->employee_code]));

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
    public function storeDocument(StaffService $staff): void
    {
        abort_unless($this->staff !== null, 400);

        $this->validate([
            'uploads.type' => ['required', 'string', 'max:40'],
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
            'statuses' => [
                'ACTIVE' => __('Active'),
                'ON_LEAVE' => __('On long leave'),
                'RESIGNED' => __('Resigned'),
                'RETIRED' => __('Retired'),
                'TERMINATED' => __('Terminated'),
            ],
            // Nobody reports to themselves, so the person being edited is not
            // in their own list.
            'managers' => Staff::query()
                ->active()
                ->when($this->staff, fn ($q) => $q->whereKeyNot($this->staff->id))
                ->orderBy('first_name')
                ->get()
                ->mapWithKeys(fn (Staff $s) => [$s->id => $s->fullName().' — '.$s->postLabel()])
                ->all(),
            'states' => array_combine(
                $s = ['Andhra Pradesh', 'Assam', 'Bihar', 'Chhattisgarh', 'Delhi', 'Goa', 'Gujarat', 'Haryana', 'Himachal Pradesh', 'Jharkhand', 'Karnataka', 'Kerala', 'Madhya Pradesh', 'Maharashtra', 'Odisha', 'Punjab', 'Rajasthan', 'Tamil Nadu', 'Telangana', 'Uttar Pradesh', 'Uttarakhand', 'West Bengal'],
                $s,
            ),
        ];
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        return view('livewire.staff-form', [
            'options' => $this->options(),
            'documentTypes' => self::documentTypes(),
            'documents' => $this->staff?->documents()->latest()->get() ?? collect(),
            'employeeCode' => $this->employeeCode(),
        ]);
    }
}

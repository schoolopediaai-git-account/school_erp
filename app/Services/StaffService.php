<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\ClassTeacher;
use App\Models\School;
use App\Models\Staff;
use App\Models\StaffDocument;
use App\Models\SubjectTeacher;
use App\Models\User;
use App\Support\Context\SchoolContext;
use App\Support\Files\UploadHandler;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The single source of truth for appointing and editing staff (ADR-002).
 *
 * The Livewire screen calls this. The future /api/v1/staff calls this. A bulk
 * import will call this. None of them re-implement any of it.
 */
class StaffService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly UploadHandler $uploads,
        private readonly StaffLoginService $logins,
    ) {}

    /**
     * Appoint somebody - and give them a login with the shared first password
     * and their role, when their record has an email (StaffLoginService::
     * makeDefaultLogin). Without one the person is still appointed; Staff ->
     * Staff logins shows them as needing an email.
     *
     * @param  array<string, mixed>  $data
     */
    public function appoint(array $data, ?int $userId = null): Staff
    {
        return DB::transaction(function () use ($data, $userId) {
            $code = trim((string) ($data['employee_code'] ?? ''));

            $staff = Staff::create($this->attributes($data) + [
                'employee_code' => $code !== '' ? $code : $this->nextEmployeeCode(),
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);

            $this->giveLogin($staff);

            return $staff->fresh() ?? $staff;
        });
    }

    /**
     * A newly added person's automatic login (form and import alike).
     *
     * @return string|null why none was made, or null when one was
     */
    public function giveLogin(Staff $staff): ?string
    {
        return $this->logins->makeDefaultLogin($staff);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Staff $staff, array $data, ?int $userId = null): Staff
    {
        return DB::transaction(function () use ($staff, $data, $userId) {
            $staff->update($this->attributes($data) + ['updated_by' => $userId]);

            return $staff->fresh();
        });
    }

    /**
     * Soft delete. A payslip, an experience certificate or a signed marksheet
     * may still need to resolve this person years from now.
     */
    public function delete(Staff $staff): void
    {
        if (($why = $this->removalBlocks([$staff->id])[$staff->id] ?? null) !== null) {
            throw new DomainRefusal(__(':name cannot be removed: :why. Take them off on Timetable setup first.', [
                'name' => $staff->fullName(), 'why' => $why,
            ]));
        }

        DB::transaction(fn () => $staff->delete());
    }

    /**
     * Why some of these people cannot be removed yet - they are a class
     * teacher or a subject teacher this session, and removing them would
     * leave a class with nobody answering for it (owner, 2026-10-31). Last
     * session's teachers can go: their rows stay for the old records.
     *
     * @param  iterable<int>  $ids
     * @return array<int, string> staff id => the reason, only for those who cannot go
     */
    public function removalBlocks(iterable $ids): array
    {
        $ids = collect($ids)->map(fn ($id) => (int) $id)->unique()->values()->all();
        $sessionId = $this->context->sessionId();

        if ($ids === [] || $sessionId === null) {
            return [];
        }

        $classTeachers = ClassTeacher::query()->where('academic_session_id', $sessionId)->whereIn('staff_id', $ids)->distinct()->pluck('staff_id')->all();
        $subjectTeachers = SubjectTeacher::query()->where('academic_session_id', $sessionId)->whereIn('staff_id', $ids)->distinct()->pluck('staff_id')->all();
        $blocks = [];

        foreach ($ids as $id) {
            $class = in_array($id, $classTeachers);
            $subject = in_array($id, $subjectTeachers);

            if ($class || $subject) {
                $blocks[$id] = match (true) {
                    $class && $subject => __('class teacher and subject teacher this session'),
                    $class => __('class teacher this session'),
                    default => __('subject teacher this session'),
                };
            }
        }

        return $blocks;
    }

    /** How a person leaves, as the Staff left box offers it (behaviour codes of staff_status). */
    public const LEAVING = ['RESIGNED', 'RETIRED', 'TERMINATED'];

    /**
     * The staff_status codes a Staff left box offers - every list entry that
     * works as Resigned, Retired or Terminated - code => the school's label.
     *
     * @return array<string, string>
     */
    public function leavingOptions(): array
    {
        $catalogue = app(LookupCatalogue::class);
        $codes = collect(self::LEAVING)->flatMap(fn (string $b) => $catalogue->codesMappedTo('staff_status', $b))->all();

        return array_intersect_key($catalogue->options('staff_status'), array_flip($codes));
    }

    /**
     * A member of staff has left (owner, 2026-12-12): resigned, retired or
     * terminated, on a day, for a reason. They go off the roll - payroll,
     * attendance and the lists that read Active leave them out - and their
     * login is blocked and signed out everywhere. Coming back is Edit record:
     * an on-roll status clears the date and the reason; the login is opened
     * again on Login access.
     */
    public function markLeft(Staff $staff, string $statusCode, string $leftOn, string $reason, User $by): Staff
    {
        if (! array_key_exists($statusCode, $this->leavingOptions())) {
            throw DomainRefusal::forField('leftStatus', __('Pick how they left.'));
        }

        $day = rescue(fn () => Carbon::createFromFormat('!Y-m-d', $leftOn), null, false);

        if (! $day || $day->toDateString() !== $leftOn) {
            throw DomainRefusal::forField('leftOn', __('Give a real date.'));
        }

        if ($leftOn > today()->toDateString()) {
            throw DomainRefusal::forField('leftOn', __('The date of leaving cannot be in the future.'));
        }

        if ($staff->joined_on && $leftOn < $staff->joined_on->toDateString()) {
            throw DomainRefusal::forField('leftOn', __('The date of leaving cannot be before they joined (:date).', ['date' => $staff->joined_on->format('d/m/Y')]));
        }

        $reason = trim(str_replace(["\r\n", "\r"], "\n", $reason));

        if (mb_strlen($reason) < 5) {
            throw DomainRefusal::forField('leftReason', __('Write why they left.'));
        }

        if (mb_strlen($reason) > 500) {
            throw DomainRefusal::forField('leftReason', __('Keep this under :n characters.', ['n' => 500]));
        }

        if ($staff->user_id !== null && $staff->user_id === $by->id) {
            throw new DomainRefusal(__('You cannot mark yourself as left.'));
        }

        return DB::transaction(function () use ($staff, $statusCode, $leftOn, $reason, $by) {
            $staff->update($this->attributes([
                'status_code' => $statusCode,
                'left_on' => $leftOn,
                'leaving_reason' => $reason,
            ]) + ['updated_by' => $by->id]);

            $login = $staff->user;

            if ($login instanceof User && ! $login->role?->isSuperAdmin() && $login->blocked_at === null) {
                app(LoginControlService::class)->block($login, __(':status on :date', [
                    'status' => $staff->statusLabel(),
                    'date' => Carbon::parse($leftOn)->format('d/m/Y'),
                ]), $by);
            }

            return $staff->fresh();
        });
    }

    public function restore(Staff $staff): void
    {
        DB::transaction(fn () => $staff->restore());
    }

    public function attachDocument(
        Staff $staff,
        string $type,
        UploadedFile $file,
        ?int $userId = null,
        ?string $issuedOn = null,
        ?string $expiresOn = null,
    ): StaffDocument {
        $stored = $this->uploads->store($file, "staff/{$staff->id}/documents");

        return StaffDocument::create($stored->toArray() + [
            'school_id' => $staff->school_id,
            'staff_id' => $staff->id,
            'type' => $type,
            'issued_on' => $issuedOn ?: null,
            'expires_on' => $expiresOn ?: null,
            'uploaded_by' => $userId,
        ]);
    }

    public function removeDocument(StaffDocument $document): void
    {
        // Soft delete: the record and its file stay, out of every list.
        $document->delete();
    }

    /**
     * The school's prefix, "MEM" for a member of staff, and a five-digit
     * running number: SPH-MEM-00001 - the admission number's prefix, so a
     * school's codes read as one family (School details). The number is one
     * more than the highest issued here under any prefix, so changing the
     * prefix carries the count on. Older shapes (EMP/2026/0007) are not
     * counted.
     *
     * A real DocumentNumberService with a row lock arrives with M01-16; this is
     * the same shape, so swapping it in is a one-line change.
     */
    public function nextEmployeeCode(bool $lock = true): string
    {
        // scope-exempt: numbering must see soft-deleted rows too, or a
        // cancelled appointment lets the next hire reuse its code.
        $query = Staff::withTrashed()
            ->where('employee_code', 'regexp', '^([A-Za-z0-9]+-)?'.School::STAFF_CODE_MARK.'-[0-9]+$')
            ->selectRaw("MAX(CAST(SUBSTRING_INDEX(employee_code, '-', -1) AS UNSIGNED)) AS last_number");

        $last = ($lock ? $query->lockForUpdate() : $query)->value('last_number');

        return School::staffCodeFor($this->context->school()?->admission_prefix, ((int) $last) + 1);
    }

    /** For showing on the form: the same code, without taking a lock. */
    public function previewNextEmployeeCode(): string
    {
        return $this->nextEmployeeCode(false);
    }

    /**
     * The columns a save writes, from what was given - only the keys present,
     * so a partial record (the Excel import's) touches nothing else - with the
     * status and leaving date kept in agreement.
     *
     * The gross salary is never written from here, even when given: payroll
     * reads the salary versions, and SalarySetupService keeps the record's
     * figure equal to them. A save without it never clears it.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function attributes(array $data): array
    {
        $columns = [
            'role_id', 'designation_code', 'department_code', 'employment_type_code',
            'joined_on', 'left_on', 'leaving_reason', 'status_code', 'reports_to_id',
            // Older callers name only the behaviour ('status' => 'ACTIVE'); the
            // model finds the school's value for it (HasLookups).
            'status',
            'first_name', 'middle_name', 'last_name', 'dob', 'gender', 'blood_group',
            'category_code', 'religion_code', 'nationality', 'marital_status_code',
            'father_name', 'spouse_name', 'aadhaar', 'pan', 'udid',
            'mobile', 'alternate_mobile', 'email',
            'current_address', 'current_city', 'current_district', 'current_district_id', 'current_state_code', 'current_pin',
            'permanent_address', 'permanent_city', 'permanent_district', 'permanent_district_id', 'permanent_state_code', 'permanent_pin',
            'emergency_name', 'emergency_relationship', 'emergency_mobile',
            'highest_qualification_code', 'professional_qualification', 'specialisation',
            'subjects_taught', 'classes_taught', 'experience_years',
            'previous_employer', 'previous_designation',
            'tet_roll_no', 'tet_year', 'training_hours', 'teacher_code',
            'pf_uan', 'esi_number', 'bank_code', 'bank_account_no', 'bank_ifsc',
            'notes',
            // Not gross_salary: a salary is saved through SalarySetupService::
            // saveMonthlySalary(), which keeps that column as payroll's copy.
        ];

        $attributes = [];

        foreach ($columns as $column) {
            if (array_key_exists($column, $data)) {
                $attributes[$column] = $data[$column] === '' ? null : $data[$column];
            }
        }

        foreach (['is_teaching', 'is_tet_qualified', 'is_cwsn'] as $flag) {
            if (array_key_exists($flag, $data)) {
                $attributes[$flag] = (bool) $data[$flag];
            }
        }

        // A person who has left has a leaving date, and a person who has one
        // has left. Two answers to one question is how a payroll pays a
        // teacher who resigned in March.
        $catalogue = app(LookupCatalogue::class);
        $behaviour = isset($attributes['status_code'])
            ? $catalogue->mapsTo('staff_status', $attributes['status_code'])
            : ($attributes['status'] ?? null);

        if (! empty($attributes['left_on']) && $behaviour === 'ACTIVE') {
            unset($attributes['status_code']);
            $attributes['status'] = 'RESIGNED';
            $behaviour = 'RESIGNED';
        }

        if ($behaviour === 'ACTIVE') {
            $attributes['left_on'] = null;
        }

        // Back on the roll (Active or On long leave): the reason they left goes too.
        if (in_array($behaviour, ['ACTIVE', 'ON_LEAVE'], true)) {
            $attributes['leaving_reason'] = null;
        }

        return $attributes;
    }
}

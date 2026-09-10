<?php

namespace App\Services;

use App\Models\Staff;
use App\Models\StaffDocument;
use App\Support\Context\SchoolContext;
use App\Support\Files\UploadHandler;
use Illuminate\Http\UploadedFile;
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
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function appoint(array $data, ?int $userId = null): Staff
    {
        return DB::transaction(function () use ($data, $userId) {
            $code = trim((string) ($data['employee_code'] ?? ''));

            return Staff::create($this->attributes($data) + [
                'employee_code' => $code !== '' ? $code : $this->nextEmployeeCode(),
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);
        });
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
        DB::transaction(fn () => $staff->delete());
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
        DB::transaction(function () use ($document) {
            $this->uploads->delete($document->path, $document->disk);
            $document->delete();
        });
    }

    /**
     * Employee codes run per school, per joining year: EMP/2026/0007.
     *
     * A real DocumentNumberService with a row lock arrives with M01-16; this is
     * the same shape, so swapping it in is a one-line change.
     */
    public function nextEmployeeCode(?int $year = null, bool $lock = true): string
    {
        $year ??= (int) now()->format('Y');
        $prefix = "EMP/{$year}/";

        // scope-exempt: numbering must see soft-deleted rows too, or a
        // cancelled appointment lets the next hire reuse its code.
        $query = Staff::withTrashed()
            ->where('employee_code', 'like', "{$prefix}%")
            // Longest first, then highest: plain string ordering puts 9999
            // above 10000 and the school starts reusing codes.
            ->orderByRaw('LENGTH(employee_code) DESC, employee_code DESC');

        $last = $lock ? $query->lockForUpdate()->value('employee_code') : $query->value('employee_code');

        $sequence = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;

        return $prefix.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
    }

    /** For showing on the form: the same code, without taking a lock. */
    public function previewNextEmployeeCode(): string
    {
        return $this->nextEmployeeCode(null, false);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        $columns = [
            'role_id', 'designation_code', 'department_code', 'employment_type_code',
            'joined_on', 'left_on', 'status', 'reports_to_id',
            'first_name', 'middle_name', 'last_name', 'dob', 'gender', 'blood_group',
            'category_code', 'religion_code', 'nationality', 'marital_status_code',
            'father_name', 'spouse_name', 'aadhaar', 'pan', 'udid',
            'mobile', 'alternate_mobile', 'email',
            'current_address', 'current_city', 'current_district', 'current_state', 'current_pin',
            'permanent_address', 'permanent_city', 'permanent_district', 'permanent_state', 'permanent_pin',
            'emergency_name', 'emergency_relationship', 'emergency_mobile',
            'highest_qualification_code', 'professional_qualification', 'specialisation',
            'subjects_taught', 'classes_taught', 'experience_years',
            'previous_employer', 'previous_designation',
            'tet_roll_no', 'tet_year', 'training_hours', 'teacher_code',
            'pf_uan', 'esi_number', 'bank_name', 'bank_account_no', 'bank_ifsc', 'gross_salary',
            'notes',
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
        if (! empty($attributes['left_on']) && ($attributes['status'] ?? null) === 'ACTIVE') {
            $attributes['status'] = 'RESIGNED';
        }

        if (($attributes['status'] ?? null) === 'ACTIVE') {
            $attributes['left_on'] = null;
        }

        return $attributes;
    }
}

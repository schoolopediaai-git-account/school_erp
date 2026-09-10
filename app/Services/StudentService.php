<?php

namespace App\Services;

use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Support\Context\SchoolContext;
use App\Support\Files\UploadHandler;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * The single source of truth for admitting and editing a student (ADR-002).
 *
 * The Livewire screen calls this. The future POST /api/v1/students calls this.
 * A bulk import will call this. None of them re-implement any of it.
 */
class StudentService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly UploadHandler $uploads,
    ) {}

    /**
     * Admit a student: the record, their enrolment for the session, and their
     * guardians, all or nothing.
     *
     * @param  array<string, mixed>  $data
     */
    public function admit(array $data, ?int $userId = null): Student
    {
        return DB::transaction(function () use ($data, $userId) {
            $student = Student::create($this->studentAttributes($data) + [
                'admission_no' => $this->nextAdmissionNumber(),
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);

            $this->syncEnrollment($student, $data);
            $this->syncGuardians($student, $data);

            return $student->fresh(['currentEnrollment', 'guardians']);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Student $student, array $data, ?int $userId = null): Student
    {
        return DB::transaction(function () use ($student, $data, $userId) {
            $student->update($this->studentAttributes($data) + ['updated_by' => $userId]);

            $this->syncEnrollment($student, $data);
            $this->syncGuardians($student, $data);

            return $student->fresh(['currentEnrollment', 'guardians']);
        });
    }

    /**
     * Soft delete. The record stays because a transfer certificate, a receipt
     * or a marksheet may still need to resolve this student years from now.
     */
    public function delete(Student $student): void
    {
        DB::transaction(fn () => $student->delete());
    }

    public function restore(Student $student): void
    {
        DB::transaction(fn () => $student->restore());
    }

    public function attachDocument(Student $student, string $type, UploadedFile $file, ?int $userId = null): StudentDocument
    {
        $stored = $this->uploads->store($file, "students/{$student->id}/documents");

        return StudentDocument::create($stored->toArray() + [
            'school_id' => $student->school_id,
            'student_id' => $student->id,
            'type' => $type,
            'uploaded_by' => $userId,
        ]);
    }

    public function removeDocument(StudentDocument $document): void
    {
        DB::transaction(function () use ($document) {
            $this->uploads->delete($document->path, $document->disk);
            $document->delete();
        });
    }

    /**
     * What the next admission number will be, without taking a lock.
     *
     * For showing on the form only. Two clerks admitting at once would both be
     * shown the same number and the second would get the next one - which is
     * why the number on screen says it is assigned on save, and why the write
     * path below does its own locked read.
     */
    public function previewNextAdmissionNumber(): string
    {
        return $this->buildAdmissionNumber(false);
    }

    /**
     * Per (school, session, series), taken inside the caller's transaction.
     * A real DocumentNumberService with a row lock arrives with M01-16; this is
     * the same shape so swapping it in is a one-line change.
     */
    public function nextAdmissionNumber(): string
    {
        return $this->buildAdmissionNumber(true);
    }

    private function buildAdmissionNumber(bool $lock): string
    {
        $year = $this->context->session()?->starts_on?->format('Y') ?? now()->format('Y');

        // scope-exempt: numbering must see soft-deleted rows too, or a cancelled
        // admission would let the next student reuse its number.
        $query = Student::withTrashed()
            ->where('admission_no', 'like', "{$year}/%")
            // Longest first, then highest: plain string ordering puts 2026/9999
            // above 2026/10000, and the school would start reusing numbers on
            // the ten-thousandth admission.
            ->orderByRaw('LENGTH(admission_no) DESC, admission_no DESC');

        $last = $lock ? $query->lockForUpdate()->value('admission_no') : $query->value('admission_no');

        $sequence = $last ? ((int) substr($last, strlen($year) + 1)) + 1 : 1;

        return $year.'/'.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function studentAttributes(array $data): array
    {
        $columns = [
            'admission_date', 'admission_type', 'first_name', 'middle_name', 'last_name', 'dob',
            'gender', 'place_of_birth', 'blood_group', 'nationality', 'religion_code',
            'category_code', 'mother_tongue_code', 'aadhaar', 'identification_mark_1',
            'identification_mark_2', 'apaar_id', 'pen', 'board_reg_no',
            'is_rte', 'is_single_girl_child', 'is_single_parent', 'is_cwsn', 'udid',
            'permanent_address', 'permanent_city', 'permanent_district', 'permanent_state',
            'permanent_pin', 'emergency_name', 'emergency_relationship', 'emergency_mobile',
            'prev_school_name', 'prev_board_code', 'prev_class_code', 'tc_number', 'tc_date',
            'allergies', 'chronic_conditions', 'needs_transport', 'concession_type', 'status',
        ];

        $attributes = [];

        foreach ($columns as $column) {
            if (array_key_exists($column, $data)) {
                $attributes[$column] = $data[$column] === '' ? null : $data[$column];
            }
        }

        foreach (['is_rte', 'is_single_girl_child', 'is_single_parent', 'is_cwsn', 'needs_transport'] as $flag) {
            $attributes[$flag] = (bool) ($data[$flag] ?? false);
        }

        return $attributes;
    }

    /** @param array<string, mixed> $data */
    private function syncEnrollment(Student $student, array $data): void
    {
        $sessionId = $this->context->sessionId();

        if ($sessionId === null) {
            return;
        }

        Enrollment::updateOrCreate(
            ['academic_session_id' => $sessionId, 'student_id' => $student->id],
            [
                'school_id' => $student->school_id,
                'school_class_id' => $data['school_class_id'] ?? null,
                'section_id' => $data['section_id'] ?? null,
                'stream_code' => $data['stream_code'] ?? null,
                'roll_no' => $data['roll_no'] ?? null,
                'house' => $data['house'] ?? null,
                'status' => 'ACTIVE',
            ],
        );
    }

    /** @param array<string, mixed> $data */
    private function syncGuardians(Student $student, array $data): void
    {
        foreach (['FATHER' => 'father', 'MOTHER' => 'mother'] as $relationship => $prefix) {
            $name = trim((string) ($data["{$prefix}_name"] ?? ''));

            if ($name === '') {
                $student->guardians()->where('relationship', $relationship)->delete();

                continue;
            }

            Guardian::updateOrCreate(
                ['student_id' => $student->id, 'relationship' => $relationship],
                [
                    'school_id' => $student->school_id,
                    'name' => $name,
                    'mobile' => $data["{$prefix}_mobile"] ?? null,
                    'email' => $data["{$prefix}_email"] ?? null,
                    'qualification' => $data["{$prefix}_qualification"] ?? null,
                    'occupation' => $data["{$prefix}_occupation"] ?? null,
                    'organisation' => $data["{$prefix}_organisation"] ?? null,
                    'annual_income' => $data["{$prefix}_annual_income"] ?? null,
                    'aadhaar' => $data["{$prefix}_aadhaar"] ?? null,
                    'is_primary_contact' => $relationship === 'FATHER',
                ],
            );
        }
    }
}

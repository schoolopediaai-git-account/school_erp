<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Enrollment;
use App\Models\Family;
use App\Models\Guardian;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Support\Context\SchoolContext;
use App\Support\Files\UploadHandler;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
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
            $this->syncSiblings($student, $data);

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
            $this->syncSiblings($student, $data);

            return $student->fresh(['currentEnrollment', 'guardians']);
        });
    }

    /**
     * Students who may be this child's brother or sister: those whose father,
     * mother or emergency contact has this mobile number, or - for anything
     * shorter than a mobile number - whose name or admission number matches.
     *
     * @return Collection<int, Student>
     */
    public function findSiblings(string $term, ?int $exceptId = null): Collection
    {
        $term = trim($term);
        $digits = (string) preg_replace('/\D/', '', $term);

        if (strlen($digits) >= 10) {
            // Whatever was typed around it (+91, spaces), the last ten digits
            // are the number the form stores.
            $mobile = substr($digits, -10);
            $query = Student::query()->where(fn ($q) => $q
                ->whereHas('guardians', fn ($g) => $g->where('mobile', $mobile))
                ->orWhere('emergency_mobile', $mobile));
        } elseif (mb_strlen($term) >= 3) {
            $query = Student::query()->search($term);
        } else {
            return collect();
        }

        return $query
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))
            ->with(['currentEnrollment.schoolClass', 'currentEnrollment.section', 'father', 'mother', 'familyMembers'])
            ->orderBy('first_name')
            ->limit(10)
            ->get();
    }

    /**
     * What a brother or sister already on the register brings to a new
     * admission, in the form's own keys: both parents and the home address.
     * The emergency contact comes too - it is the same household.
     *
     * @return array<string, string|null>
     */
    public function detailsFromSibling(Student $sibling): array
    {
        $sibling->loadMissing(['father', 'mother']);

        $details = [];

        foreach (['father' => $sibling->father, 'mother' => $sibling->mother] as $prefix => $parent) {
            foreach (['name', 'mobile', 'email', 'occupation', 'annual_income'] as $field) {
                $details["{$prefix}_{$field}"] = $parent?->{$field};
            }
        }

        foreach ([
            'permanent_address', 'permanent_city', 'permanent_district', 'permanent_state_code', 'permanent_pin',
            'emergency_name', 'emergency_relationship', 'emergency_mobile',
        ] as $field) {
            $details[$field] = $sibling->{$field};
        }

        return array_map(fn ($value) => $value === null ? null : (string) $value, $details);
    }

    /**
     * Make these students this child's brothers and sisters - exactly these:
     * anyone who was in the family and is not in the list is no longer linked.
     * Linking to a child who already has siblings brings that whole family in,
     * so a household is only ever one family.
     *
     * @param  array<int, int|string>  $siblingIds
     */
    public function linkSiblings(Student $student, array $siblingIds): void
    {
        $ids = collect($siblingIds)->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0 && $id !== $student->id)
            ->unique()->values();

        $siblings = Student::query()->whereKey($ids)->get();

        if ($siblings->count() !== $ids->count()) {
            throw DomainRefusal::forField('sibling_ids', __('A linked brother or sister is no longer on the register. Search again and relink.'));
        }

        DB::transaction(function () use ($student, $siblings) {
            $touched = $siblings->pluck('family_id')->push($student->family_id)->filter()->unique()->values();
            $members = $siblings->pluck('id')->push($student->id);

            if ($siblings->isNotEmpty()) {
                $familyId = $student->family_id
                    ?? $siblings->pluck('family_id')->filter()->first()
                    ?? Family::create(['school_id' => $student->school_id])->id;

                Student::query()->whereKey($members)->update(['family_id' => $familyId]);
                $touched->push($familyId);
            } else {
                Student::query()->whereKey($student->id)->update(['family_id' => null]);
            }

            // Whoever was in one of these families and was left off the list.
            Student::query()->whereIn('family_id', $touched)->whereKeyNot($members)->update(['family_id' => null]);

            // A family of one is not a family. Deleting it clears the last
            // child's link too (nullOnDelete).
            foreach ($touched->unique() as $familyId) {
                if (Student::query()->where('family_id', $familyId)->count() < 2) {
                    Family::query()->whereKey($familyId)->delete();
                }
            }

            $student->refresh();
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
     * One series per school, taken inside the caller's transaction.
     * A real DocumentNumberService with a row lock arrives with M01-16; this is
     * the same shape so swapping it in is a one-line change.
     */
    public function nextAdmissionNumber(): string
    {
        return $this->buildAdmissionNumber(true);
    }

    /**
     * The school's prefix, a hyphen, and a five-digit running number:
     * SPH-00001. The number is one more than the highest this school has
     * issued, whatever prefix that one carried - so changing the prefix on
     * School details carries the count on (SPH-00041, then NEW-00042) rather
     * than starting again at 00001. Numbers in any other shape (an old
     * register's 2026/0001) are not counted.
     */
    private function buildAdmissionNumber(bool $lock): string
    {
        $school = $this->context->school();

        // scope-exempt: numbering must see soft-deleted rows too, or a cancelled
        // admission would let the next student reuse its number.
        $query = Student::withTrashed()
            ->where('admission_no', 'regexp', '^([A-Za-z0-9]+-)?[0-9]+$')
            ->selectRaw("MAX(CAST(SUBSTRING_INDEX(admission_no, '-', -1) AS UNSIGNED)) AS last_number");

        $last = ($lock ? $query->lockForUpdate() : $query)->value('last_number');

        return $school
            ? $school->admissionNumberSample(((int) $last) + 1)
            : str_pad((string) (((int) $last) + 1), School::ADMISSION_DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function studentAttributes(array $data): array
    {
        $columns = [
            'admission_date', 'admission_type_code', 'first_name', 'middle_name', 'last_name', 'dob',
            'gender', 'place_of_birth', 'blood_group', 'nationality', 'religion_code',
            'category_code', 'mother_tongue_code', 'aadhaar', 'identification_mark_1',
            'identification_mark_2', 'apaar_id', 'pen', 'board_reg_no',
            'is_rte', 'is_single_girl_child', 'is_single_parent', 'is_cwsn', 'udid',
            'permanent_address', 'permanent_city', 'permanent_district', 'permanent_state_code',
            'permanent_pin', 'emergency_name', 'emergency_relationship', 'emergency_mobile',
            'prev_school_name', 'prev_board_code', 'prev_class_id', 'tc_number', 'tc_date',
            'allergies', 'chronic_conditions', 'needs_transport', 'concession_type_code', 'status_code',
            // Older callers name the behaviour only ('status' => 'ACTIVE');
            // the model finds the school's value for it (HasLookups).
            'admission_type', 'status',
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
                'stream_code' => ($data['stream_code'] ?? null) ?: null,
                'roll_no' => $data['roll_no'] ?? null,
                'house_code' => ($data['house_code'] ?? null) ?: null,
                'status' => 'ACTIVE',
            ],
        );
    }

    /**
     * Only when the caller says who the siblings are: an update that does not
     * mention them leaves the family alone.
     *
     * @param  array<string, mixed>  $data
     */
    private function syncSiblings(Student $student, array $data): void
    {
        if (array_key_exists('sibling_ids', $data)) {
            $this->linkSiblings($student, (array) $data['sibling_ids']);
        }
    }

    /** @param array<string, mixed> $data */
    private function syncGuardians(Student $student, array $data): void
    {
        foreach (['FATHER' => 'father', 'MOTHER' => 'mother'] as $relationship => $prefix) {
            $name = trim((string) ($data["{$prefix}_name"] ?? ''));

            if ($name === '') {
                $student->guardians()->where('relationship_id', app(LookupCatalogue::class)->id('relationship', $relationship))->delete();

                continue;
            }

            Guardian::updateOrCreate(
                ['student_id' => $student->id, 'relationship_id' => app(LookupCatalogue::class)->id('relationship', $relationship)],
                [
                    'relationship' => $relationship,
                    'school_id' => $student->school_id,
                    'name' => $name,
                    'mobile' => $data["{$prefix}_mobile"] ?? null,
                    'email' => $data["{$prefix}_email"] ?? null,
                    'qualification_code' => ($data["{$prefix}_qualification_code"] ?? null) ?: null,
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

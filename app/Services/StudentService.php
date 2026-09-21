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
            // Family first: the parents belong to it, not to the child.
            $this->syncSiblings($student, $data);
            $this->syncGuardians($student->refresh(), $data);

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
            // Family first: the parents belong to it, not to the child.
            $this->syncSiblings($student, $data);
            $this->syncGuardians($student->refresh(), $data);

            return $student->fresh(['currentEnrollment', 'guardians']);
        });
    }

    /**
     * Parents who may already have a child here: the families of students
     * whose father, mother or emergency contact has this mobile number, or -
     * for anything shorter than a mobile number - whose name, admission number
     * or Parent ID matches. One result per family, with every child in it.
     *
     * @return Collection<int, Family>
     */
    public function findFamilies(string $term): Collection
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
            $query = Student::query()->where(fn ($q) => $q
                ->search($term)
                ->orWhereHas('family', fn ($f) => $f->where('code', $term)));
        } else {
            return collect();
        }

        $familyIds = $query->whereNotNull('family_id')->limit(50)->pluck('family_id')->unique();

        return Family::query()
            ->whereKey($familyIds)
            ->with(['students' => fn ($q) => $q->with(['currentEnrollment.schoolClass', 'currentEnrollment.section', 'father', 'mother'])->orderBy('id')])
            ->orderBy('id')
            ->limit(10)
            ->get();
    }

    /**
     * What a family already on the register brings to a new admission, in
     * the form's own keys: both parents and the home address, from the child
     * admitted last. The emergency contact comes too - it is the same household.
     *
     * @return array<string, string|null>
     */
    public function detailsFromFamily(Family $family): array
    {
        $child = $family->latestChild();

        return $child ? $this->detailsFromSibling($child) : [];
    }

    /**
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
     * Make these students this child's brothers and sisters - exactly these -
     * under one Parent ID. The family kept is the oldest one involved, so a
     * Parent ID the office already knows does not change when a younger child
     * joins. Anyone who was in the family and is left off the list gets a
     * family of their own again.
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
            $members = $siblings->pluck('id')->push($student->id);
            $touched = $siblings->pluck('family_id')->push($student->family_id)->filter()->unique()->values();

            if ($siblings->isNotEmpty()) {
                $familyId = $touched->min() ?? $this->newFamily($student->school_id)->id;
            } elseif ($student->family_id && ! Student::query()->where('family_id', $student->family_id)->whereKeyNot($student->id)->exists()) {
                // On their own already: their Parent ID stays.
                $familyId = $student->family_id;
            } else {
                // Leaving a family on their own: the parents go with them, as
                // a copy the new family now keeps for itself.
                $familyId = $this->newFamily($student->school_id)->id;
                $this->copyGuardians($student->family_id, $familyId);
            }

            Student::query()->whereKey($members)->update(['family_id' => $familyId]);

            // Whoever was in this child's family and was left off the list is
            // on their own again, under a Parent ID of their own, with a copy
            // of the parents. A child who leaves their family on their own (no
            // siblings sent) is the one who moves: the brothers and sisters
            // keep the Parent ID they had.
            if ($siblings->isNotEmpty()) {
                Student::query()->whereIn('family_id', $touched)->whereKeyNot($members)->get(['id', 'family_id'])
                    ->each(function (Student $left) use ($student) {
                        $newId = $this->newFamily($student->school_id)->id;
                        $this->copyGuardians($left->family_id, $newId);
                        Student::query()->whereKey($left->id)->update(['family_id' => $newId]);
                    });
            }

            // A family nobody belongs to any more. scope-exempt: a removed
            // student still holds their family, so they are counted too.
            foreach ($touched->push($familyId)->unique() as $id) {
                if (! DB::table('students')->where('family_id', $id)->exists()) {
                    Family::query()->whereKey($id)->delete();
                }
            }

            $student->refresh();
        });
    }

    /** The parents of one family, copied to another that has none of its own. */
    private function copyGuardians(?int $fromFamilyId, int $toFamilyId): void
    {
        if (! $fromFamilyId) {
            return;
        }

        Guardian::query()->where('family_id', $fromFamilyId)->get()
            ->each(fn (Guardian $guardian) => $guardian->replicate()->fill(['family_id' => $toFamilyId])->save());
    }

    /**
     * A new family with the next Parent ID: the school's prefix, PAR and a
     * running number - SPH-PAR-00001. Taken under a lock inside the caller's
     * transaction, like the admission number.
     */
    public function newFamily(int $schoolId): Family
    {
        $last = Family::query()
            ->where('code', 'regexp', '^([A-Za-z0-9]+-)?'.School::PARENT_CODE_MARK.'-[0-9]+$')
            ->selectRaw("MAX(CAST(SUBSTRING_INDEX(code, '-', -1) AS UNSIGNED)) AS last_number")
            ->lockForUpdate()
            ->value('last_number');

        return Family::create([
            'school_id' => $schoolId,
            'code' => School::parentCodeFor($this->context->school()?->admission_prefix, ((int) $last) + 1),
        ]);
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
     * When the caller says who the siblings are, exactly those; otherwise the
     * family is left alone - except that a child with no Parent ID yet gets
     * one of their own.
     *
     * @param  array<string, mixed>  $data
     */
    private function syncSiblings(Student $student, array $data): void
    {
        if (array_key_exists('sibling_ids', $data)) {
            $this->linkSiblings($student, (array) $data['sibling_ids']);
        } elseif (! $student->family_id) {
            // Every child has a Parent ID, even the first of a family.
            $student->update(['family_id' => $this->newFamily($student->school_id)->id]);
        }
    }

    /**
     * The family's father and mother, from the form. They are the family's -
     * every brother and sister reads the same two rows - so what is typed here
     * is what all of them show.
     *
     * Only what the caller sends is written: a field left out keeps its value
     * (the form does not ask for Aadhaar or qualification, and must not wipe
     * them for every child), and a parent is removed only when their name is
     * sent empty.
     *
     * @param  array<string, mixed>  $data
     */
    private function syncGuardians(Student $student, array $data): void
    {
        if ($student->family_id) {
            $this->writeParents($student->family_id, $student->school_id, $student->id, $data);
        }
    }

    /**
     * Change a family's parents - and, when sent, the home address - from the
     * Parents page, for every child at once.
     *
     * A child whose emergency contact was one of these parents keeps calling
     * the same person: their emergency name and number follow the change.
     *
     * @param  array<string, mixed>  $data  father_*, mother_*, permanent_*
     */
    public function updateFamily(Family $family, array $data, ?int $userId = null): Family
    {
        return DB::transaction(function () use ($family, $data, $userId) {
            $family->loadMissing(['father', 'mother', 'students']);
            $before = ['father' => $family->father?->only(['name', 'mobile']), 'mother' => $family->mother?->only(['name', 'mobile'])];

            $this->writeParents($family->id, $family->school_id, $family->latestChild()?->id, $data);
            $family->unsetRelation('father')->unsetRelation('mother')->load(['father', 'mother']);

            $address = array_intersect_key($data, array_flip([
                'permanent_address', 'permanent_city', 'permanent_district', 'permanent_state_code', 'permanent_pin',
            ]));

            foreach ($family->students as $child) {
                $changes = array_map(fn ($value) => $value === '' ? null : $value, $address);

                foreach ($before as $role => $old) {
                    $now = $family->{$role};

                    if ($old && $now && $child->emergency_mobile === $old['mobile'] && $child->emergency_name === $old['name']) {
                        $changes['emergency_name'] = $now->name;
                        $changes['emergency_mobile'] = $now->mobile;
                    }
                }

                if ($changes !== []) {
                    $child->update($changes + ['updated_by' => $userId]);
                }
            }

            return $family->fresh(['father', 'mother', 'students']);
        });
    }

    /**
     * A parent's photograph, for the whole family. Goes through the same
     * handler as every other upload - an image becomes WebP on the private
     * disk - and replaces the one before it.
     */
    public function setParentPhoto(Family $family, string $relationship, UploadedFile $file): Guardian
    {
        $guardian = $this->parentOf($family, $relationship);
        $stored = $this->uploads->store($file, "families/{$family->id}/photos");
        $old = $guardian->hasPhoto() ? [$guardian->photo_path, $guardian->photo_disk] : null;

        $guardian->update(['photo_disk' => $stored->disk, 'photo_path' => $stored->path]);

        if ($old) {
            $this->uploads->delete($old[0], $old[1]);
        }

        return $guardian;
    }

    public function removeParentPhoto(Family $family, string $relationship): void
    {
        $guardian = $this->parentOf($family, $relationship);

        if ($guardian->hasPhoto()) {
            $this->uploads->delete($guardian->photo_path, $guardian->photo_disk);
            $guardian->update(['photo_disk' => null, 'photo_path' => null]);
        }
    }

    private function parentOf(Family $family, string $relationship): Guardian
    {
        $guardian = Guardian::query()->where([
            'family_id' => $family->id,
            'relationship_id' => app(LookupCatalogue::class)->id('relationship', $relationship),
        ])->first();

        if (! $guardian) {
            throw new DomainRefusal(__('Save the parent\'s name first, then add their photograph.'));
        }

        return $guardian;
    }

    /**
     * The family's father and mother, written once for every child in it.
     *
     * Only what the caller sends is written: a field left out keeps its value
     * (the student form does not ask for Aadhaar or qualification, and must
     * not wipe them for every child), and a parent is removed only when their
     * name is sent empty.
     *
     * @param  array<string, mixed>  $data
     */
    private function writeParents(int $familyId, int $schoolId, ?int $studentId, array $data): void
    {
        $fields = ['mobile', 'email', 'occupation', 'organisation', 'annual_income', 'aadhaar'];

        foreach (['FATHER' => 'father', 'MOTHER' => 'mother'] as $relationship => $prefix) {
            if (! array_key_exists("{$prefix}_name", $data)) {
                continue;
            }

            $relationshipId = app(LookupCatalogue::class)->id('relationship', $relationship);
            $name = trim((string) $data["{$prefix}_name"]);

            if ($name === '') {
                Guardian::query()->where(['family_id' => $familyId, 'relationship_id' => $relationshipId])->delete();

                continue;
            }

            $attributes = [
                'relationship' => $relationship,
                'school_id' => $schoolId,
                'name' => $name,
                'is_primary_contact' => $relationship === 'FATHER',
            ];

            foreach ($fields as $field) {
                if (array_key_exists("{$prefix}_{$field}", $data)) {
                    $value = $data["{$prefix}_{$field}"];
                    $attributes[$field] = $value === '' ? null : $value;
                }
            }

            if (array_key_exists("{$prefix}_qualification_code", $data)) {
                $attributes['qualification_code'] = $data["{$prefix}_qualification_code"] ?: null;
            }

            $guardian = Guardian::query()->firstOrNew(['family_id' => $familyId, 'relationship_id' => $relationshipId]);
            $guardian->student_id ??= $studentId;
            $guardian->fill($attributes)->save();
        }
    }
}

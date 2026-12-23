<?php

namespace App\Services;

use App\Events\StudentRteChanged;
use App\Exceptions\DomainRefusal;
use App\Http\Requests\StudentRequest;
use App\Models\Enrollment;
use App\Models\Family;
use App\Models\FeeHead;
use App\Models\Guardian;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Support\Context\SchoolContext;
use App\Support\Files\StoredFile;
use App\Support\Files\UploadHandler;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Insidedigit\ErpLicence\License;

/**
 * The single source of truth for admitting and editing a student (ADR-002).
 *
 * The Livewire screen calls this. The future POST /api/v1/students calls this.
 * A bulk import will call this. None of them re-implement any of it.
 */
class StudentService
{
    /** What the student's own row takes from a caller, codes for vocabularies. */
    private const STUDENT_COLUMNS = [
        'admission_date', 'admission_type_code', 'first_name', 'middle_name', 'last_name', 'dob',
        'gender', 'place_of_birth', 'blood_group', 'nationality', 'religion_code',
        'category_code', 'mother_tongue_code', 'aadhaar', 'identification_mark_1',
        'identification_mark_2', 'apaar_id', 'pen', 'board_reg_no', 'board_code',
        'is_rte', 'is_single_girl_child', 'is_single_parent', 'is_cwsn', 'udid',
        'permanent_address', 'permanent_city', 'permanent_district', 'permanent_district_id', 'permanent_state_code',
        'permanent_pin',
        // Where the child lives now; ticked "same as permanent", the model
        // copies the permanent address over these at save (Student::booted).
        'current_same_as_permanent', 'current_address', 'current_city', 'current_district_id',
        'current_state_code', 'current_pin',
        'emergency_name', 'emergency_relationship', 'emergency_mobile',
        'prev_school_name', 'prev_board_code', 'prev_class_id', 'tc_number', 'tc_date',
        'allergies', 'chronic_conditions', 'needs_transport', 'concession_type_code', 'status_code',
        // Older callers name the behaviour only ('status' => 'ACTIVE');
        // the model finds the school's value for it (HasLookups).
        'admission_type', 'status',
        // The accounts company picked by hand (manual mode, multi-company
        // plan §4.1); sent only by the form in that mode.
        'account_company_id',
    ];

    public function __construct(
        private readonly SchoolContext $context,
        private readonly UploadHandler $uploads,
        private readonly License $license,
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
            // The number first: its locked read is what makes a second
            // admission at the same moment wait, so the licence's student
            // limit below is counted by one clerk at a time.
            $admissionNo = $this->nextAdmissionNumber();
            $this->ensureRoomForAStudent();

            $attributes = $this->studentAttributes($data);
            // No board chosen: the school's main board.
            $attributes['board_code'] = ($attributes['board_code'] ?? null) ?: $this->context->school()?->board;

            $student = Student::create($attributes + [
                'admission_no' => $admissionNo,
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
     * $withEnrollment false leaves this session's enrolment untouched - for
     * Students -> Bulk edit when no class detail of the row changed, so a
     * closed session's roll is never written (as quickUpdate()).
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Student $student, array $data, ?int $userId = null, bool $withEnrollment = true): Student
    {
        return $this->save($student, $data, $userId, $withEnrollment);
    }

    /**
     * The whole form, saved. An admission number sent and different from the
     * one held is changed first, in the same transaction - so a refused number
     * refuses the whole save. Not sent, or sent empty, it is left alone.
     *
     * $withEnrollment false leaves this session's enrolment untouched - for a
     * quick edit that changed nothing on it, so a closed session's roll, or a
     * student not in a class this session, is never written.
     *
     * @param  array<string, mixed>  $data
     */
    private function save(Student $student, array $data, ?int $userId, bool $withEnrollment): Student
    {
        $admittedBefore = $student->admission_date?->toDateString();
        $boardBefore = $student->board_id;
        // Multi-company (plan §5.4): the accounts company before this save.
        $companyBefore = app(StudentCompanyChangeService::class)->companyIdOf($student);

        $saved = DB::transaction(function () use ($student, $data, $userId, $withEnrollment, $companyBefore) {
            $number = trim((string) ($data['admission_no'] ?? ''));

            if ($number !== '' && $number !== $student->admission_no) {
                $this->changeAdmissionNumber($student, $number, $userId);
            }

            $student->update($this->studentAttributes($data) + ['updated_by' => $userId]);
            $this->announceRteChange($student);

            if ($withEnrollment) {
                $this->syncEnrollment($student, $data);
            }

            // Family first: the parents belong to it, not to the child.
            $this->syncSiblings($student, $data);
            $this->syncGuardians($student->refresh(), $data);

            // A new board / company: logged, receipts moved by the rule -
            // refused with the save when a month is locked.
            app(StudentCompanyChangeService::class)->afterSave($student, $companyBefore, StudentCompanyChangeService::OTHER, $userId);

            return $student->fresh(['currentEnrollment', 'guardians']);
        });

        $this->rebillIfAdmissionMoved($saved, $admittedBefore, $boardBefore);

        return $saved;
    }

    /**
     * Give a student another admission number (owner, 2026-10-10 - until then
     * it never changed after admission).
     *
     * Taken under the same lock admission numbering takes, so a clerk changing
     * a number and another admitting a child at that moment cannot both end up
     * with it; the database's unique key on (school, admission number) is the
     * last word either way. Removed students count: their number stays theirs.
     *
     * What follows the change, and what does not:
     *  - Everything that looks a student up reads the student row - lists,
     *    search, Collect fees, the ID card and its barcode, the library member
     *    ID, admit cards, report cards, exports and the API. They all show the
     *    new number from this moment, including a fee receipt printed again
     *    (receipts keep no copy of it).
     *  - What was issued keeps the number it was issued with, on purpose: an
     *    issued transfer certificate and a character certificate keep their
     *    snapshot, so a reprint matches the paper the parent already holds.
     *  - The activity log keeps its old lines as written, and records this
     *    change (old and new number) like any other edit.
     *  - Numbering continues from the highest numeric part held in the
     *    school's own series (PREFIX-00042 or plain digits) - so a number
     *    changed to a higher one in that shape moves the next admission on
     *    from it (SPH-00500 -> the next child is SPH-00501). A number in any
     *    other shape (2026/0001) is not counted.
     *
     * Unchanged, nothing is written.
     *
     * @throws DomainRefusal on a blank, badly shaped or already-held number
     */
    public function changeAdmissionNumber(Student $student, string $number, ?int $userId = null): Student
    {
        $number = trim($number);

        if ($number === $student->admission_no) {
            return $student;
        }

        if ($number === '') {
            throw DomainRefusal::forField('admission_no', __('Enter the admission number.'));
        }

        if (mb_strlen($number) > 30) {
            throw DomainRefusal::forField('admission_no', __('Keep the admission number to 30 characters.'));
        }

        if (! preg_match(StudentRequest::ADMISSION_NO_PATTERN, $number)) {
            throw DomainRefusal::forField('admission_no', __('Use letters, numbers, - and / only.'));
        }

        return DB::transaction(function () use ($student, $number, $userId) {
            // The numbering lock: an admission at this moment waits for this
            // change, and this change waits for it.
            $this->lastAdmissionSequence(lock: true);

            // scope-exempt: a removed student still holds their number.
            $holder = Student::withTrashed()
                ->where('school_id', $student->school_id)
                ->where('admission_no', $number)
                ->whereKeyNot($student->id)
                ->lockForUpdate()
                ->first(['id', 'deleted_at']);

            if ($holder) {
                throw $this->numberTaken($number, $holder->trashed());
            }

            try {
                $student->update(['admission_no' => $number, 'updated_by' => $userId]);
            } catch (UniqueConstraintViolationException) {
                throw $this->numberTaken($number, false);
            }

            return $student;
        });
    }

    private function numberTaken(string $number, bool $removed): DomainRefusal
    {
        return DomainRefusal::forField('admission_no', $removed
            ? __('Admission number :value belongs to a removed student. Restore that student, or pick another number.', ['value' => $number])
            : __('Another student already has admission number :value.', ['value' => $number]));
    }

    /**
     * Change some of what the Students list shows, in place - and nothing
     * else (owner, 2026-10-10).
     *
     * Only the keys sent among StudentRequest::QUICK_FIELDS are taken; a key
     * left out keeps its value. The rest of the record is filled in from the
     * student as saved (formData) and the whole goes through the same save as
     * Edit - so marking RTE moves the fees, a new class re-enrols, and the
     * father's name and mobile are the family's: every brother and sister
     * shows the change, and a student whose emergency contact was the father
     * keeps calling him, as on Edit.
     *
     * The enrolment is written only when its class, section or roll number
     * actually changes, and then not in a closed session.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException with the field keys, unprefixed
     * @throws DomainRefusal
     */
    public function quickUpdate(Student $student, array $data, ?int $userId = null): Student
    {
        $quick = array_intersect_key($data, array_flip(StudentRequest::QUICK_FIELDS));

        if (array_key_exists('admission_no', $quick)) {
            $quick['admission_no'] = trim((string) $quick['admission_no']);
        }

        Validator::make(
            $quick,
            array_intersect_key(StudentRequest::quickRules($student), $quick),
            StudentRequest::messagesFor() + StudentRequest::admissionNoMessages(),
            StudentRequest::attributeNames(),
        )->validate();

        $current = $this->formData($student);
        $quick = array_map(fn ($value) => $value === '' ? null : $value, $quick);

        $enrolmentChanged = array_filter(
            array_intersect_key($quick, array_flip(['school_class_id', 'section_id', 'roll_no'])),
            fn ($value, $key) => (string) $value !== (string) ($current[$key] ?? ''),
            ARRAY_FILTER_USE_BOTH,
        ) !== [];

        if ($enrolmentChanged) {
            $this->assertEnrollmentEditable($student, $current, $quick);
        }

        // A number with nobody's name against it is not a parent - and saved
        // with no name, the form's rule would read it as "remove the father".
        if (array_key_exists('father_mobile', $quick) && trim((string) ($quick['father_name'] ?? $current['father_name'] ?? '')) === '') {
            throw DomainRefusal::forField('father_name', __('There is no father on this student’s record yet. Enter his name with the mobile number.'));
        }

        if (array_key_exists('mother_mobile', $quick) && trim((string) ($quick['mother_name'] ?? $current['mother_name'] ?? '')) === '') {
            throw DomainRefusal::forField('mother_name', __('There is no mother on this student’s record yet. Enter her name with the mobile number.'));
        }

        $payload = StudentRequest::withEmergencyFromParent(array_merge($current, $quick));
        // The family is left as it is: a quick edit does not link or unlink.
        unset($payload['sibling_ids']);

        return $this->save($student, $payload, $userId, withEnrollment: $enrolmentChanged);
    }

    /**
     * A class, section or roll number change is for this session's open roll,
     * and the section must be one the class runs - the rule on its own only
     * checks that the section exists.
     *
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $quick
     */
    public function assertEnrollmentEditable(Student $student, array $current, array $quick): void
    {
        $session = $this->context->session();

        if (! $session) {
            throw new DomainRefusal(__('Pick a session first.'));
        }

        if ($session->isClosed()) {
            throw new DomainRefusal(__('The :session session is closed. Its classes and roll numbers cannot be changed now.', ['session' => $session->name]));
        }

        $classId = (int) ($quick['school_class_id'] ?? $current['school_class_id'] ?? 0);
        $sectionId = array_key_exists('section_id', $quick) ? $quick['section_id'] : ($current['section_id'] ?? null);

        if (! $classId) {
            throw DomainRefusal::forField('school_class_id', __(':name is not in any class this session. Pick a class.', ['name' => $student->fullName()]));
        }

        if ($sectionId && ! DB::table('school_class_section')->where([
            'academic_session_id' => $session->id,
            'school_class_id' => $classId,
            'section_id' => (int) $sectionId,
            'is_active' => true,
        ])->exists()) {
            throw DomainRefusal::forField('section_id', __('That section is not in this class. Pick one of the class\'s own sections.'));
        }
    }

    /**
     * The student as the Edit form loads them, in its own keys: the record,
     * this session's enrolment, the family's father and mother, who the
     * emergency contact is, and the brothers and sisters. Sent back to
     * update() unchanged, it changes nothing.
     *
     * @return array<string, mixed>
     */
    public function formData(Student $student): array
    {
        $student->loadMissing(['currentEnrollment', 'father', 'mother']);

        return array_merge(
            $student->only([
                'admission_no', 'admission_date', 'admission_type_code', 'first_name', 'middle_name', 'last_name', 'dob',
                'gender', 'place_of_birth', 'blood_group', 'nationality', 'religion_code', 'category_code',
                'mother_tongue_code', 'aadhaar', 'identification_mark_1', 'identification_mark_2',
                'apaar_id', 'pen', 'board_reg_no', 'board_code', 'is_rte', 'is_single_girl_child',
                'is_single_parent', 'is_cwsn', 'udid', 'permanent_address', 'permanent_city',
                'permanent_district_id', 'permanent_state_code', 'permanent_pin',
                'current_same_as_permanent', 'current_address', 'current_city', 'current_district_id',
                'current_state_code', 'current_pin', 'emergency_name',
                'emergency_relationship', 'emergency_mobile', 'prev_school_name', 'prev_board_code',
                'prev_class_id', 'tc_number', 'tc_date', 'allergies', 'chronic_conditions',
                'needs_transport', 'concession_type_code', 'status_code',
            ]),
            [
                'admission_date' => $student->admission_date?->toDateString(),
                'dob' => $student->dob?->toDateString(),
                'tc_date' => $student->tc_date?->toDateString(),
                'school_class_id' => $student->currentEnrollment?->school_class_id,
                'section_id' => $student->currentEnrollment?->section_id,
                'stream_id' => $student->currentEnrollment?->stream_id,
                'stream_code' => $student->currentEnrollment?->stream_code,
                'roll_no' => $student->currentEnrollment?->roll_no,
                'house_code' => $student->currentEnrollment?->house_code,
                'father_name' => $student->father?->name,
                'father_mobile' => $student->father?->mobile,
                'father_email' => $student->father?->email,
                'father_occupation' => $student->father?->occupation,
                'father_annual_income' => $student->father?->annual_income,
                'mother_name' => $student->mother?->name,
                'mother_mobile' => $student->mother?->mobile,
                'mother_email' => $student->mother?->email,
                'mother_occupation' => $student->mother?->occupation,
                'emergency_source' => $this->emergencySourceFor($student),
                'sibling_ids' => $student->siblings()->pluck('id')->all(),
            ],
        );
    }

    /**
     * Which choice a saved record was made with: the parent whose name and
     * mobile the contact carries, otherwise someone else. Nothing stored yet
     * starts on the father, as a new admission does.
     */
    private function emergencySourceFor(Student $student): string
    {
        foreach (['FATHER' => $student->father, 'MOTHER' => $student->mother] as $source => $parent) {
            if ($parent && $student->emergency_mobile
                && $parent->mobile === $student->emergency_mobile
                && $parent->name === $student->emergency_name) {
                return $source;
            }
        }

        return $student->emergency_mobile ? 'OTHER' : 'FATHER';
    }

    /**
     * Marked RTE or taken off it: the fee module moves the covered fees to
     * the government's claim or back to the parent, inside this save's
     * transaction - so a save it cannot finish (a month locked in accounts)
     * is refused whole, with the reason (RteService, design §5.10).
     */
    private function announceRteChange(Student $student): void
    {
        if ($student->wasChanged('is_rte')) {
            event(new StudentRteChanged((int) $student->id, (bool) $student->is_rte));
        }
    }

    /**
     * What the last save did to the student's fees, for the screen to say -
     * null when the admission date did not move or nothing changed.
     *
     * @var array{added: float, added_lines: int, removed: float, removed_lines: int, kept_paid: list<string>}|null
     */
    public ?array $lastRebill = null;

    /**
     * A corrected admission date changes what the student owes: admitted
     * last year, they owe the months before the date first typed in; moved
     * later, they no longer owe the ones before it. Their bills follow.
     *
     * So does a new board, while any fee head is kept to one board (owner,
     * 2026-12-08): moved off CBSE, the unpaid CBSE registration fee goes;
     * moved onto it, it is billed (FeeHead::appliesTo).
     */
    private function rebillIfAdmissionMoved(Student $student, ?string $admittedBefore, mixed $boardBefore): void
    {
        $this->lastRebill = null;

        $dateMoved = $student->admission_date?->toDateString() !== $admittedBefore;
        $boardMoved = $this->boardMovedForFees($student, $boardBefore);

        if (! $dateMoved && ! $boardMoved) {
            return;
        }

        $result = app(FeeLedgerService::class)->rebillForAdmissionChange(
            $student,
            $dateMoved
                ? sprintf('Admission date changed from %s to %s', $admittedBefore ?? 'none', $student->admission_date?->toDateString() ?? 'none')
                : sprintf('Board changed to %s', $student->lookupLabel('board_code') ?? 'none'),
        );

        if ($result['added_lines'] + $result['removed_lines'] > 0 || $result['kept_paid'] !== []) {
            $this->lastRebill = $result;
        }
    }

    /** Did the student's board change while a fee head is kept to one board? */
    private function boardMovedForFees(Student $student, mixed $boardBefore): bool
    {
        return (int) ($boardBefore ?? 0) !== (int) ($student->board_id ?? 0)
            && FeeHead::query()->whereNotNull('board_id')->exists();
    }

    /**
     * Fill in some of a student's details and touch nothing else - the gaps
     * Students -> Incomplete data finds, one at a time.
     *
     * Not update(): that one is the whole form, so a key left out is read as
     * "cleared" - a flag becomes false and the class goes blank. Here a key
     * left out is simply not changed.
     *
     * Takes the student's own columns (codes for a vocabulary, as the form
     * sends them), roll_no and house_code on the enrolment of the session
     * being worked in, and a parent's mobile or email - father_mobile,
     * mother_mobile, father_email, mother_email, or parent_email for whichever
     * parent the family has, the father first. A parent's details are the
     * family's, so every brother and sister has them from this moment.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateDetails(Student $student, array $data, ?int $userId = null): Student
    {
        return DB::transaction(function () use ($student, $data, $userId) {
            $own = array_map(
                fn ($value) => $value === '' ? null : $value,
                array_intersect_key($data, array_flip(self::STUDENT_COLUMNS)),
            );

            if ($own !== []) {
                // Multi-company (plan §5.4): a new board / company is logged.
                $companyBefore = app(StudentCompanyChangeService::class)->companyIdOf($student);
                $boardBefore = $student->board_id;
                $student->update($own + ['updated_by' => $userId]);
                $this->announceRteChange($student);
                app(StudentCompanyChangeService::class)->afterSave($student, $companyBefore, StudentCompanyChangeService::OTHER, $userId);

                // A fee head kept to one board follows the new board.
                if ($this->boardMovedForFees($student, $boardBefore)) {
                    app(FeeLedgerService::class)->rebillForAdmissionChange($student, sprintf('Board changed to %s', $student->lookupLabel('board_code') ?? 'none'));
                }
            }

            $enrolment = array_intersect_key($data, array_flip(['roll_no', 'house_code']));

            if ($enrolment !== []) {
                $this->updateEnrollmentDetails($student, $enrolment);
            }

            if (array_key_exists('parent_email', $data)) {
                $student->loadMissing(['father', 'mother']);
                $data[($student->father || ! $student->mother ? 'father' : 'mother').'_email'] = $data['parent_email'];
                unset($data['parent_email']);
            }

            foreach (['father' => 'FATHER', 'mother' => 'MOTHER'] as $prefix => $relationship) {
                $contact = array_intersect_key($data, array_flip(["{$prefix}_mobile", "{$prefix}_email"]));

                if ($contact === []) {
                    continue;
                }

                $parent = $student->family_id ? Guardian::query()->where([
                    'family_id' => $student->family_id,
                    'relationship_id' => app(LookupCatalogue::class)->id('relationship', $relationship),
                ])->first() : null;

                // A number with nobody's name against it is not a parent.
                if (! $parent) {
                    throw DomainRefusal::forField("{$prefix}_mobile", $prefix === 'father'
                        ? __('There is no father on this student’s record yet. Add him on the Parents page first.')
                        : __('There is no mother on this student’s record yet. Add her on the Parents page first.'));
                }

                $this->writeParents($student->family_id, $student->school_id, $student->id, ["{$prefix}_name" => $parent->name] + $contact);

                if ($own === []) {
                    // The change is the family's, but it was made on this
                    // student's page: their record says who made it.
                    $student->update(['updated_by' => $userId]);
                }
            }

            return $student->fresh(['currentEnrollment', 'guardians']);
        });
    }

    /**
     * Roll number and house, on this session's enrolment only. A closed
     * session's roll is history, and does not change.
     *
     * @param  array<string, mixed>  $data  roll_no, house_code
     */
    private function updateEnrollmentDetails(Student $student, array $data): void
    {
        $session = $this->context->session();
        $enrollment = $session
            ? Enrollment::query()->where(['academic_session_id' => $session->id, 'student_id' => $student->id])->first()
            : null;

        if (! $enrollment) {
            throw new DomainRefusal(__(':name is not in any class this session.', ['name' => $student->fullName()]));
        }

        if ($session->isClosed()) {
            throw new DomainRefusal(__('The :session session is closed. Its roll numbers and houses cannot be changed now.', ['session' => $session->name]));
        }

        $enrollment->update(array_map(fn ($value) => $value === '' ? null : $value, $data));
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
            'permanent_address', 'permanent_city', 'permanent_district', 'permanent_district_id', 'permanent_state_code', 'permanent_pin',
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
            throw DomainRefusal::forField('sibling_ids', __('A linked brother or sister is not in the school any more. Search again and link again.'));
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
        DB::transaction(function () use ($student) {
            // Back on the roll counts against the licence like an admission.
            if ($student->status === 'ACTIVE') {
                $this->ensureRoomForAStudent();
            }

            $student->restore();
        });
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

    /**
     * A file already stored through UploadHandler - an admission
     * application's document - copied onto the student's record. A copy, not
     * a move: the application keeps its own, so either record can be read
     * on its own for as long as it is kept.
     */
    public function attachStoredDocument(Student $student, string $type, StoredFile $source, ?int $userId = null): StudentDocument
    {
        $stored = $this->copyStored($source, "students/{$student->id}/documents");

        return StudentDocument::create($stored->toArray() + [
            'school_id' => $student->school_id,
            'student_id' => $student->id,
            'type' => $type,
            'uploaded_by' => $userId,
        ]);
    }

    /**
     * A parent's photograph from a file already stored - an admission
     * application's - copied to the family, where the Parents page reads it.
     */
    public function setParentPhotoFromStored(Family $family, string $relationship, StoredFile $source): Guardian
    {
        $guardian = $this->parentOf($family, $relationship);
        $stored = $this->copyStored($source, "families/{$family->id}/photos");
        $guardian->update(['photo_disk' => $stored->disk, 'photo_path' => $stored->path]);

        return $guardian;
    }

    /** @throws DomainRefusal when the file is no longer on disk */
    private function copyStored(StoredFile $source, string $directory): StoredFile
    {
        $disk = Storage::disk($source->disk);

        if (! $disk->exists($source->path)) {
            throw new DomainRefusal(__('The file :name could not be found. Upload it again.', ['name' => $source->originalName]));
        }

        $path = trim($directory, '/').'/'.Str::ulid()->toBase32().'.'.$source->extension;
        $disk->put($path, (string) $disk->get($source->path));

        return new StoredFile(
            disk: $source->disk,
            path: $path,
            mime: $source->mime,
            extension: $source->extension,
            bytes: $source->bytes,
            originalName: $source->originalName,
            originalBytes: $source->originalBytes,
            originalMime: $source->originalMime,
            width: $source->width,
            height: $source->height,
        );
    }

    public function removeDocument(StudentDocument $document): void
    {
        // Soft delete: the record and its file stay, out of every list.
        $document->delete();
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
        $last = $this->lastAdmissionSequence($lock);

        return $school
            ? $school->admissionNumberSample($last + 1)
            : str_pad((string) ($last + 1), School::ADMISSION_DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * The highest running number the school has issued. Locked, it is also
     * the numbering lock: an admission and a changed admission number both
     * take it, so they happen one at a time.
     */
    private function lastAdmissionSequence(bool $lock): int
    {
        // scope-exempt: numbering must see soft-deleted rows too, or a cancelled
        // admission would let the next student reuse its number.
        $query = Student::withTrashed()
            ->where('admission_no', 'regexp', '^([A-Za-z0-9]+-)?[0-9]+$')
            ->selectRaw("MAX(CAST(SUBSTRING_INDEX(admission_no, '-', -1) AS UNSIGNED)) AS last_number");

        return (int) ($lock ? $query->lockForUpdate() : $query)->value('last_number');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function studentAttributes(array $data): array
    {
        $attributes = [];

        foreach (self::STUDENT_COLUMNS as $column) {
            if (array_key_exists($column, $data)) {
                $attributes[$column] = $data[$column] === '' ? null : $data[$column];
            }
        }

        foreach (['is_rte', 'is_single_girl_child', 'is_single_parent', 'is_cwsn', 'needs_transport'] as $flag) {
            $attributes[$flag] = (bool) ($data[$flag] ?? false);
        }

        // Left out, the record keeps what it has (new: ticked) - an older
        // caller that never heard of the current address must not untick it.
        if (array_key_exists('current_same_as_permanent', $attributes)) {
            $attributes['current_same_as_permanent'] = filter_var($attributes['current_same_as_permanent'] ?? true, FILTER_VALIDATE_BOOL);
        }

        return $attributes;
    }

    /** @param array<string, mixed> $data */
    private function syncEnrollment(Student $student, array $data): void
    {
        // An approved admission application names the session it applied
        // for, which may be next year's rather than the one being worked in.
        $sessionId = ($data['academic_session_id'] ?? null) ?: $this->context->sessionId();

        if ($sessionId === null) {
            return;
        }

        $enrollment = Enrollment::updateOrCreate(
            ['academic_session_id' => $sessionId, 'student_id' => $student->id],
            [
                'school_id' => $student->school_id,
                'school_class_id' => $data['school_class_id'] ?? null,
                'section_id' => $data['section_id'] ?? null,
                'stream_id' => $this->streamId($data),
                'roll_no' => $data['roll_no'] ?? null,
                'house_code' => ($data['house_code'] ?? null) ?: null,
                'status' => 'ACTIVE',
            ],
        );

        // Admitted into a class, or moved into another, in the session being
        // worked in: the fee groups linked to that class are given at once,
        // inside this transaction (owner, 2026-10-13). A class with no linked
        // group changes nothing; nothing is taken off for the class left.
        $classChanged = $enrollment->wasRecentlyCreated || $enrollment->wasChanged('school_class_id');
        $session = $this->context->session();

        // A fee chart chosen for the old class does not follow the student:
        // in the new class they start on its main chart (owner, 2026-11-01).
        if ($classChanged && $enrollment->fee_chart_id !== null) {
            $enrollment->forceFill(['fee_chart_id' => null])->save();
        }

        if ($classChanged && $enrollment->school_class_id !== null && $session !== null && (int) $session->id === (int) $sessionId) {
            app(FeeGroupService::class)->giveClassGroups($student, $session);
        }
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
                'permanent_address', 'permanent_city', 'permanent_district', 'permanent_district_id', 'permanent_state_code', 'permanent_pin',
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
        // The photograph it replaces stays on disk: nothing a page removes
        // leaves the school's storage.
        $guardian->update(['photo_disk' => $stored->disk, 'photo_path' => $stored->path]);

        return $guardian;
    }

    public function removeParentPhoto(Family $family, string $relationship): void
    {
        $guardian = $this->parentOf($family, $relationship);

        // Unlinked, not erased: the file stays on disk.
        if ($guardian->hasPhoto()) {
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
                // Through the model, not a query delete: the removal is then
                // in the activity log (Students -> Student change log).
                // A removed parent's login goes with them: a login with no child
                // behind it is a door into nothing (owner, 2026-12-08).
                Guardian::query()->where(['family_id' => $familyId, 'relationship_id' => $relationshipId])
                    ->get()->each(function (Guardian $parent) {
                        if ($parent->user_id) {
                            app(GuardianLoginService::class)->revoke($parent);
                        }

                        $parent->delete();
                    });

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
            $this->followParentLogin($guardian, $prefix);
        }
    }

    /**
     * A parent who signs in keeps one name and one email: their login
     * follows the record, from whichever page changed it - Edit student,
     * Quick edit, Parents or Bulk edit (owner, 2026-12-08). An email emptied
     * on the record leaves the login's as it was; an email another login
     * already holds refuses the save, under that parent's email.
     */
    private function followParentLogin(Guardian $guardian, string $prefix): void
    {
        if (! $guardian->user_id || ! $guardian->wasChanged(['name', 'email'])) {
            return;
        }

        $login = $guardian->user;

        // A member of staff's own login, linked to this parent: it keeps the
        // name and email Staff gave it.
        if ($login === null || $login->staff !== null) {
            return;
        }

        $email = filled($guardian->email) ? (string) $guardian->email : (string) $login->email;

        try {
            app(GuardianLoginService::class)->update($guardian, $email);
        } catch (DomainRefusal) {
            throw DomainRefusal::forField("{$prefix}_email", __('Another login already uses this email. Use a different email for this parent.'));
        }
    }

    /**
     * The licence's student limit, as the refusal the screens toast and the
     * API returns as a 422. Asked inside the caller's transaction, after the
     * lock that numbers the admission, so two clerks admitting at once cannot
     * both take the last place.
     *
     * @throws DomainRefusal
     */
    /**
     * The stream to save on the enrollment, as the lookup row's id: the form
     * sends `stream_id`; the API and the import sheet may still send
     * `stream_code`, which is turned into the id here.
     */
    private function streamId(array $data): ?int
    {
        if (array_key_exists('stream_id', $data)) {
            return ($data['stream_id'] ?? null) ? (int) $data['stream_id'] : null;
        }

        $code = ($data['stream_code'] ?? null) ?: null;

        return $code === null ? null : app(LookupCatalogue::class)->id('stream', (string) $code);
    }

    private function ensureRoomForAStudent(): void
    {
        if (($refusal = $this->license->studentLimitRefusal()) !== null) {
            throw new DomainRefusal($refusal);
        }
    }
}

<?php

namespace App\Services;

use App\Exceptions\RowNotImported;
use App\Jobs\ImportStudents;
use App\Models\Accounts\AccountCompany;
use App\Models\Enrollment;
use App\Models\Family;
use App\Models\Guardian;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\SheetImportChange;
use App\Models\Student;
use App\Models\StudentImport;
use App\Models\User;
use App\Services\Imports\SheetImporter;
use App\Support\Content\Words;
use App\Support\Imports\LookupMatcher;
use App\Support\Imports\SameNameMatch;
use App\Support\Imports\Sheet;
use App\Support\Imports\SheetExport;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Queue\WebQueueRunner;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Insidedigit\ErpLicence\License;

/**
 * Students -> Import: the student export's own sheet, read back onto the
 * register (ADR-002 - the screen and the queue job both come here). The
 * upload, the chunks and the "Not imported" workbook are SheetImporter's;
 * this says what a student row means.
 *
 * The owner's rules, in the order they bite:
 *
 * - **A value from a list must be on the list.** Class, section, Parent ID and
 *   every lookup (gender, category, state...) must match a row by its name or
 *   its code. A value that does not keeps the whole row out, into the "Not
 *   imported" workbook with the reason - a student filed under a class that
 *   does not exist is worse than one not filed yet.
 * - **A blank never blocks.** No column is required. On a student already on
 *   the register a blank cell leaves what is there alone; on a new one it is
 *   simply not set.
 * - **Admission no decides who.** One already on the register is that
 *   student, updated; a new one admits a student under that number.
 * - **No admission number: the name decides who.** A blank Admission no looks
 *   for the student by name (SameNameMatch), dropping anybody whose date of
 *   birth, gender or father's name says otherwise. Exactly one found is that
 *   student, updated; none found admits a student under the next number in
 *   the series; several found - and not told apart by the class this session
 *   or the father's mobile - keeps the row out, asking for the Admission no.
 *   A sheet filled in by hand and uploaded twice then never puts everybody
 *   on twice.
 *
 * Why not StudentService::admit()/update(): the form sends the whole record,
 * so its save treats a missing field as "cleared" (flags go false, a missing
 * class empties the enrolment, an empty parent name removes the parent). The
 * import only ever knows part of a record, so it makes its own narrower
 * writes - through the same model, lookups and family numbering.
 */
class StudentImportService extends SheetImporter
{
    /**
     * What each of the export's columns is, by its English heading.
     *
     * [kind, target, lookup type]. Kinds: admission_no, text, date, flag,
     * lookup, board, mobile, class, section, enrol_text, enrol_lookup, family,
     * parent (target father.name), money, ignore.
     */
    #[Words]
    private const COLUMNS = [
        'Admission no' => ['admission_no'],
        'Admission date' => ['date', 'admission_date'],
        'Admission type' => ['lookup', 'admission_type_code', 'admission_type'],
        'Status' => ['lookup', 'status_code', 'student_status'],
        'Class' => ['class'],
        'Section' => ['section'],
        'Roll no' => ['enrol_text', 'roll_no'],
        'Stream' => ['enrol_lookup', 'stream_code', 'stream'],
        'House' => ['enrol_lookup', 'house_code', 'house'],
        'First name' => ['text', 'first_name'],
        'Middle name' => ['text', 'middle_name'],
        'Last name' => ['text', 'last_name'],
        'Date of birth' => ['date', 'dob'],
        'Gender' => ['lookup', 'gender', 'gender'],
        'Blood group' => ['lookup', 'blood_group', 'blood_group'],
        'Category' => ['lookup', 'category_code', 'category'],
        'Religion' => ['lookup', 'religion_code', 'religion'],
        'Mother tongue' => ['lookup', 'mother_tongue_code', 'mother_tongue'],
        'Nationality' => ['lookup', 'nationality', 'nationality'],
        'Place of birth' => ['text', 'place_of_birth'],
        // Masked on the way out, so it can only ever come back as asterisks.
        'Aadhaar (masked)' => ['ignore'],
        'APAAR ID' => ['text', 'apaar_id'],
        'PEN' => ['text', 'pen'],
        // One of the boards the school offers (School details). A blank cell
        // stays blank - no board is filled in for it (owner, 2026-10-29).
        'Board' => ['board', 'board_code'],
        // Manual mode only (multi-company plan §4.1): the accounts company by
        // its name or short name; one not on the list rejects the row.
        'School / Company' => ['company', 'account_company_id'],
        'Board registration no' => ['text', 'board_reg_no'],
        'Identification mark 1' => ['text', 'identification_mark_1'],
        'Identification mark 2' => ['text', 'identification_mark_2'],
        'RTE' => ['flag', 'is_rte'],
        'Single girl child' => ['flag', 'is_single_girl_child'],
        'Single parent' => ['flag', 'is_single_parent'],
        'CWSN' => ['flag', 'is_cwsn'],
        'UDISE' => ['text', 'udid'],
        'UDID' => ['text', 'udid'], // older sheets, before the column was renamed UDISE
        'Address' => ['text', 'permanent_address'],
        'City / town' => ['text', 'permanent_city'],
        'District' => ['text', 'permanent_district'],
        'State' => ['lookup', 'permanent_state_code', 'state'],
        'PIN code' => ['text', 'permanent_pin'],
        'Emergency contact' => ['text', 'emergency_name'],
        'Emergency relationship' => ['lookup', 'emergency_relationship', 'relationship'],
        'Emergency mobile' => ['mobile', 'emergency_mobile'],
        'Parent ID' => ['family'],
        'Father name' => ['parent', 'father.name'],
        'Father mobile' => ['parent', 'father.mobile'],
        'Father email' => ['parent', 'father.email'],
        'Father occupation' => ['parent', 'father.occupation'],
        'Father annual income' => ['parent', 'father.annual_income'],
        'Mother name' => ['parent', 'mother.name'],
        'Mother mobile' => ['parent', 'mother.mobile'],
        'Mother email' => ['parent', 'mother.email'],
        'Mother occupation' => ['parent', 'mother.occupation'],
        // Worked out from the Parent ID; a list of names cannot be written back.
        'Brothers and sisters' => ['ignore'],
        'Previous school' => ['text', 'prev_school_name'],
        'Previous board' => ['lookup', 'prev_board_code', 'board'],
        'TC number' => ['text', 'tc_number'],
        'TC date' => ['date', 'tc_date'],
        'Allergies' => ['text', 'allergies'],
        'Chronic conditions' => ['text', 'chronic_conditions'],
        'School transport' => ['flag', 'needs_transport'],
        'Fee concession' => ['lookup', 'concession_type_code', 'concession_type'],
    ];

    /** @var array<string, int>|null normalised class name or code => id */
    private ?array $classIndex = null;

    /** @var array<int, array<string, int>> class id => normalised section name => id */
    private array $sectionIndex = [];

    /** @var array<int, string> class id => name, for a reason */
    private array $classNames = [];

    /** @var array<string, int>|null normalised company name / short name => id (active companies) */
    private ?array $companyIndex = null;

    /** An active accounts company by its name or short name; null when none is called so. */
    private function companyIdNamed(string $value): ?int
    {
        if ($this->companyIndex === null) {
            $this->companyIndex = [];

            foreach (AccountCompany::query()->active()->orderBy('id')->get(['id', 'name', 'short_name']) as $company) {
                $this->companyIndex[Sheet::normal((string) $company->name)] ??= (int) $company->id;

                if (filled($company->short_name)) {
                    $this->companyIndex[Sheet::normal((string) $company->short_name)] ??= (int) $company->id;
                }
            }
        }

        return $this->companyIndex[Sheet::normal($value)] ?? null;
    }

    /** @var list<string>|null codes of the boards the school offers */
    private ?array $offeredBoards = null;

    private readonly LookupMatcher $lookups;

    public function __construct(
        private readonly StudentService $students,
        private readonly StudentExportService $studentExport,
        private readonly LookupCatalogue $catalogue,
        private readonly License $license,
    ) {
        $this->lookups = new LookupMatcher($catalogue);
    }

    /**
     * Take an uploaded sheet and queue the import. The classes and sections
     * on it are read against this session. $onProgress as begin() says.
     *
     * @param  (callable(int, ?int=, ?string=): void)|null  $onProgress
     */
    public function start(UploadedFile $file, User $user, ?int $sessionId, ?callable $onProgress = null): StudentImport
    {
        $import = $this->begin($file, $user, ['academic_session_id' => $sessionId], $onProgress);
        assert($import instanceof StudentImport);

        return $import;
    }

    protected function export(): SheetExport
    {
        // With the Board column: the import enters the board, though the
        // Students page's export no longer shows it.
        return $this->studentExport->forImport();
    }

    protected function changeRegister(): ?string
    {
        return SheetImportChange::STUDENTS;
    }

    /** @param  Student  $record */
    protected function snapshot(Model $record): array
    {
        return $this->studentExport->forImport()->cellsOf($record);
    }

    /** @param  Student  $record */
    protected function whoOf(Model $record): ?string
    {
        return trim($record->fullName().' ('.$record->admission_no.')');
    }

    protected function importModel(): string
    {
        return StudentImport::class;
    }

    protected function dispatchRun(int $importId): void
    {
        ImportStudents::dispatch($importId)->onQueue(self::QUEUE)->onConnection(WebQueueRunner::connection());
    }

    protected function folder(): string
    {
        return 'imports/students';
    }

    protected function sheetName(): string
    {
        return __('Students');
    }

    protected function templateName(): string
    {
        return 'students-import-template.xlsx';
    }

    protected function noHeadingsMessage(string $headings): string
    {
        return __('None of the headings in the first row are the student export\'s. The first row must name the columns - :headings and so on. Start from the blank template or an export.', [
            'headings' => $headings,
        ]);
    }

    protected function noRowsMessage(): string
    {
        return __('That sheet has headings but no students under them.');
    }

    protected function columnFor(string $label): ?string
    {
        return self::COLUMNS[$label][1] ?? null;
    }

    protected function nameColumns(): array
    {
        return ['First name', 'Middle name', 'Last name'];
    }

    protected function codeColumn(): ?string
    {
        return 'Admission no';
    }

    protected function columnKind(string $label): ?string
    {
        return self::COLUMNS[$label][0] ?? null;
    }

    protected function recordsWithCode(Model $import, string $code): Builder
    {
        // scope-exempt: withTrashed() only, so a person removed since is still found; the school is pinned.
        return Student::withTrashed()->where('school_id', $import->school_id)->where('admission_no', $code);
    }

    protected function allRecords(Model $import): Builder
    {
        // scope-exempt: withTrashed() only, so a person removed since is still found; the school is pinned.
        return Student::withTrashed()->where('school_id', $import->school_id);
    }

    /**
     * Check a row, then write it. Nothing is written until every value on it
     * has been found - one wrong value keeps the whole row out.
     *
     * @param  StudentImport  $import
     * @param  list<string>  $headings
     * @param  array<int, string>  $columns
     * @param  list<mixed>  $cells
     * @return 'created'|'updated'
     */
    protected function saveRow(Model $import, array $headings, array $columns, array $cells): string
    {
        $problems = [];
        $attributes = [];
        $enrolment = [];
        $parents = ['father' => [], 'mother' => []];
        $admissionNo = null;
        $classId = null;
        $section = null;
        $family = null;
        $board = null;

        foreach ($columns as $position => $label) {
            $raw = $cells[$position] ?? null;
            $value = Sheet::text($raw);

            if ($value === null) {
                continue;
            }

            $heading = $headings[$position] ?? __($label);
            $spec = self::COLUMNS[$label] ?? ['ignore'];

            switch ($spec[0]) {
                case 'admission_no':
                    $admissionNo = $value;
                    break;

                case 'text':
                    $attributes[$spec[1]] = $value;
                    break;

                case 'mobile':
                    $attributes[$spec[1]] = Sheet::mobile($value);
                    break;

                case 'date':
                    $date = Sheet::date($raw);

                    if ($date === null) {
                        $problems[] = __(':column ":value" is not a date. Write it as dd/mm/yyyy.', ['column' => $heading, 'value' => $value]);
                    } else {
                        $attributes[$spec[1]] = $date;
                    }
                    break;

                case 'flag':
                    // Anything that is not a clear yes or no is read as blank.
                    $flag = Sheet::flag($raw);

                    if ($flag !== null) {
                        $attributes[$spec[1]] = $flag;
                    }
                    break;

                case 'lookup':
                case 'enrol_lookup':
                    $code = $this->lookups->code($spec[2], $value);

                    if ($code === null) {
                        $problems[] = $this->lookups->notOnList($heading, $value, $spec[2]);
                    } elseif ($spec[0] === 'lookup') {
                        $attributes[$spec[1]] = $code;
                    } else {
                        $enrolment[$spec[1]] = $code;
                    }
                    break;

                case 'company':
                    $companyId = $this->companyIdNamed($value);

                    if ($companyId === null) {
                        $problems[] = __(':column ":value" is not one of the schools in Accounts → Setup → Companies.', ['column' => $heading, 'value' => $value]);
                    } else {
                        $attributes['account_company_id'] = $companyId;
                    }
                    break;

                case 'board':
                    $code = $this->lookups->code('board', $value);

                    if ($code === null) {
                        $problems[] = $this->lookups->notOnList($heading, $value, 'board');
                    } else {
                        $board = ['heading' => $heading, 'value' => $value, 'code' => $code];
                    }
                    break;

                case 'enrol_text':
                    $enrolment[$spec[1]] = $value;
                    break;

                case 'class':
                    $classId = $this->classId($value);

                    if ($classId === null) {
                        $problems[] = __(':column ":value" is not a class of this school.', ['column' => $heading, 'value' => $value]);
                    }
                    break;

                case 'section':
                    $section = ['heading' => $heading, 'value' => $value];
                    break;

                case 'family':
                    $family = Family::query()->where('school_id', $import->school_id)->where('code', $value)->first();

                    if ($family === null) {
                        $problems[] = __(':column ":value" is not a Parent ID on the register.', ['column' => $heading, 'value' => $value]);
                    }
                    break;

                case 'parent':
                    [$who, $field] = explode('.', $spec[1]);

                    if ($field === 'mobile') {
                        $value = Sheet::mobile($value);
                    }

                    if ($field === 'annual_income') {
                        $amount = Sheet::money($raw);

                        if ($amount === null) {
                            $problems[] = __(':column ":value" is not a number.', ['column' => $heading, 'value' => $value]);
                            break;
                        }

                        $value = $amount;
                    }

                    $parents[$who][$field] = $value;
                    break;
            }
        }

        // Who this row is: the student with this admission number - or, with
        // no number, the one student with this name - or nobody yet. A removed student's number stays theirs (the numbering counts
        // removed rows too), so it is refused rather than reused.
        $student = null;

        if ($admissionNo !== null) {
            // scope-exempt: withTrashed() only, to find a removed student's number; the school is pinned below.
            $student = Student::withTrashed()->where('school_id', $import->school_id)->where('admission_no', $admissionNo)->first();

            if ($student?->trashed()) {
                $problems[] = __('Admission no ":value" belongs to a student who was removed from the register.', ['value' => $admissionNo]);
            }
        } else {
            // No admission number on the row: the student already on the
            // register with this name, when exactly one fits (sameNameStudents).
            $name = SameNameMatch::name($attributes['first_name'] ?? null, $attributes['middle_name'] ?? null, $attributes['last_name'] ?? null);
            $matches = $this->sameNameStudents($import, $name, $attributes, $parents['father'], $classId);
            $student = $matches->count() === 1 ? $matches->first() : null;

            if ($matches->count() > 1) {
                $problems[] = __(':name matches :count students already on the register. Fill in their Admission no on this row so the right one is updated.', [
                    'name' => trim(implode(' ', array_filter([$attributes['first_name'] ?? null, $attributes['middle_name'] ?? null, $attributes['last_name'] ?? null]))),
                    'count' => $matches->count(),
                ]);
            }
        }

        // The board must be one the school offers - or the one this student
        // is already on, as on the form (StudentRequest::boardCodesFor).
        if ($board !== null) {
            if (in_array($board['code'], $this->offeredBoards($import), true) || $board['code'] === $student?->board_code) {
                $attributes['board_code'] = $board['code'];
            } else {
                $problems[] = __(':column ":value" is not one of this school\'s boards (System → School details).', [
                    'column' => $board['heading'], 'value' => $board['value'],
                ]);
            }
        }

        $current = $student && $import->academic_session_id
            ? Enrollment::query()->where('academic_session_id', $import->academic_session_id)->where('student_id', $student->id)->first()
            : null;

        // A section is a section of a class: the row's class, or - with the
        // Class cell blank - the class the student is already in. A class
        // that was itself not found has said so already.
        $sectionId = null;
        $classWasWrong = $classId === null && $this->filled($columns, $cells, 'Class');

        if ($section !== null && ! $classWasWrong) {
            $forClass = $classId ?? $current?->school_class_id;

            if ($forClass === null) {
                $problems[] = __(':column ":value" needs a class - fill in the Class column.', ['column' => $section['heading'], 'value' => $section['value']]);
            } else {
                $sectionId = $this->sectionsOf($forClass)[Sheet::normal($section['value'])] ?? null;

                if ($sectionId === null) {
                    $problems[] = __(':column ":value" is not a section of :class.', [
                        'column' => $section['heading'], 'value' => $section['value'], 'class' => $this->classNames[$forClass] ?? '',
                    ]);
                }
            }
        }

        if ($problems !== []) {
            throw new RowNotImported(implode("\n", $problems));
        }

        $userId = $import->user_id;
        $this->rowIsAbout($student);

        if ($student) {
            if ($attributes !== []) {
                // A new board / company is logged and its receipts treated by
                // the school's rule (multi-company plan §5.4).
                $changes = app(StudentCompanyChangeService::class);
                $companyBefore = $changes->companyIdOf($student);
                $student->fill($attributes + ['updated_by' => $userId])->save();
                $changes->afterSave($student, $companyBefore, StudentCompanyChangeService::IMPORT, $userId);
            }
            $outcome = 'updated';
        } else {
            // A new student is one more on the roll: past the licence's
            // limit the row is not imported, and says why (Support\License).
            // Every row after it meets the same answer, so the import stops
            // at the limit rather than halfway through a family.
            if (($refusal = $this->license->studentLimitRefusal()) !== null) {
                throw new RowNotImported($refusal);
            }

            $student = Student::create($attributes + [
                'school_id' => $import->school_id,
                'admission_no' => $admissionNo ?? $this->students->nextAdmissionNumber(),
                // The register cannot hold a student without these two, and a
                // blank cell must not keep them off it.
                'first_name' => $attributes['first_name'] ?? '',
                'last_name' => $attributes['last_name'] ?? '',
                'admission_date' => $attributes['admission_date'] ?? now()->toDateString(),
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);
            $outcome = 'created';
        }

        $this->rowSaved($student);

        $this->writeEnrolment($import, $student, $current, $classId, $sectionId, $enrolment);
        $familyId = $this->writeFamily($student, $family);
        $this->writeParents($familyId, $student, $parents);

        return $outcome;
    }

    /**
     * Only what the sheet gives: a class, a section, a roll number, a stream,
     * a house. A new student always gets an enrolment for the session, with
     * or without a class, so they are on this year's register.
     *
     * @param  array<string, string>  $given
     */
    private function writeEnrolment(StudentImport $import, Student $student, ?Enrollment $current, ?int $classId, ?int $sectionId, array $given): void
    {
        if ($import->academic_session_id === null) {
            return;
        }

        if ($classId !== null) {
            $given['school_class_id'] = $classId;

            // A new class without a section: the old section stays only if
            // the new class runs it too.
            if ($sectionId === null && $current?->section_id && ! in_array($current->section_id, $this->sectionsOf($classId), true)) {
                $given['section_id'] = null;
            }
        }

        if ($sectionId !== null) {
            $given['section_id'] = $sectionId;
        }

        if ($current === null) {
            Enrollment::create($given + [
                'school_id' => $student->school_id,
                'academic_session_id' => $import->academic_session_id,
                'student_id' => $student->id,
                'status' => 'ACTIVE',
            ]);

            return;
        }

        if ($given !== []) {
            $current->fill($given)->save();
        }
    }

    /**
     * The Parent ID on the sheet, when there is one: the student joins that
     * family. A family left with nobody in it goes, as when a brother or
     * sister is unlinked on the form. With no Parent ID, a student who has no
     * family yet gets one of their own.
     */
    private function writeFamily(Student $student, ?Family $family): int
    {
        if ($family === null) {
            if (! $student->family_id) {
                $student->forceFill(['family_id' => $this->students->newFamily($student->school_id)->id])->save();
            }

            return (int) $student->family_id;
        }

        $old = $student->family_id;

        if ($old !== $family->id) {
            $student->forceFill(['family_id' => $family->id])->save();

            // scope-exempt: a removed student still holds their family, so they are counted too.
            if ($old && ! DB::table('students')->where('family_id', $old)->exists()) {
                Family::query()->whereKey($old)->delete();
            }
        }

        return $family->id;
    }

    /**
     * The family's father and mother, from the sheet. Only what is filled in
     * is written: a blank name never removes a parent, and a parent the
     * family does not have yet is added only when the sheet names them.
     *
     * @param  array{father: array<string, mixed>, mother: array<string, mixed>}  $parents
     */
    private function writeParents(int $familyId, Student $student, array $parents): void
    {
        foreach (['FATHER' => 'father', 'MOTHER' => 'mother'] as $relationship => $key) {
            $given = $parents[$key];

            if ($given === []) {
                continue;
            }

            $relationshipId = $this->catalogue->id('relationship', $relationship);
            $guardian = Guardian::query()->where(['family_id' => $familyId, 'relationship_id' => $relationshipId])->first();

            if ($guardian === null) {
                if (! isset($given['name'])) {
                    continue;
                }

                $guardian = new Guardian([
                    'school_id' => $student->school_id,
                    'family_id' => $familyId,
                    'student_id' => $student->id,
                    'relationship' => $relationship,
                    'is_primary_contact' => $relationship === 'FATHER',
                ]);
            }

            $guardian->fill($given)->save();
        }
    }

    /**
     * Who a row without an Admission no is (SameNameMatch has the steps).
     * Students on the register with the row's name, less anybody whose date
     * of birth, gender or father's name (the family's father) is filled in on
     * both sides and different. When that leaves several, the one in the
     * row's class this session, then the one whose father has the row's
     * father mobile, is picked.
     *
     * Returns the students still left: none (the row is somebody new), one
     * (the row is them) or several (nobody can tell which - the row stays out).
     *
     * @param  array<string, mixed>  $attributes  the row's student values, by column
     * @param  array<string, mixed>  $father  the row's father values (name, mobile...)
     * @return EloquentCollection<int, Student>
     */
    private function sameNameStudents(StudentImport $import, string $name, array $attributes, array $father, ?int $classId): EloquentCollection
    {
        $query = Student::query()->where('school_id', $import->school_id)->with('father');

        $students = SameNameMatch::candidates($query, $name, fn (Student $student) => $student->fullName())
            ->reject(fn (Student $student) => SameNameMatch::differs($attributes['dob'] ?? null, $student->dob)
                || SameNameMatch::differs($attributes['gender'] ?? null, $student->gender)
                || SameNameMatch::differs($father['name'] ?? null, $student->father?->name))
            ->values();

        if ($students->count() < 2) {
            return $students;
        }

        $inClass = $classId !== null && $import->academic_session_id !== null
            ? Enrollment::query()
                ->where('academic_session_id', $import->academic_session_id)
                ->where('school_class_id', $classId)
                ->whereIn('student_id', $students->modelKeys())
                ->pluck('student_id')->all()
            : [];

        $picked = SameNameMatch::pick($students, [
            fn (Student $student) => in_array($student->id, $inClass, true),
            fn (Student $student) => SameNameMatch::same($father['mobile'] ?? null, $student->father?->mobile),
        ]);

        return $picked !== null ? new EloquentCollection([$picked]) : $students;
    }

    private function classId(string $value): ?int
    {
        if ($this->classIndex === null) {
            $this->classIndex = [];

            $classes = SchoolClass::query()->with('sections')->get();

            // Names first, so a class named like another's code is found by name.
            foreach ($classes as $class) {
                $this->classIndex[Sheet::normal((string) $class->name)] ??= $class->id;
                $this->classNames[$class->id] = (string) $class->name;
                $this->sectionIndex[$class->id] = $class->sections
                    ->mapWithKeys(fn ($section) => [Sheet::normal((string) $section->name) => $section->id])->all();
            }

            foreach ($classes as $class) {
                $this->classIndex[Sheet::normal((string) $class->code)] ??= $class->id;
            }
        }

        return $this->classIndex[Sheet::normal($value)] ?? null;
    }

    /** @return list<string> */
    private function offeredBoards(StudentImport $import): array
    {
        return $this->offeredBoards ??= School::query()->find($import->school_id)?->offeredBoardCodes() ?? [];
    }

    /** @return array<string, int> normalised section name => id, for one class */
    private function sectionsOf(int $classId): array
    {
        if ($this->classIndex === null) {
            $this->classId('');
        }

        return $this->sectionIndex[$classId] ?? [];
    }
}

<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Exceptions\RowNotImported;
use App\Jobs\ImportStaff;
use App\Models\Role;
use App\Models\SheetImportChange;
use App\Models\Staff;
use App\Models\StaffImport;
use App\Models\User;
use App\Services\Imports\SheetImporter;
use App\Services\Payroll\SalarySetupService;
use App\Support\Content\Words;
use App\Support\Imports\LookupMatcher;
use App\Support\Imports\SameNameMatch;
use App\Support\Imports\Sheet;
use App\Support\Imports\SheetExport;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Payroll\Rupees;
use App\Support\Queue\WebQueueRunner;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;

/**
 * Staff -> Import: the staff export's own sheet, read back onto the directory
 * (ADR-002 - the screen and the queue job both come here). The upload, the
 * chunks and the "Not imported" workbook are SheetImporter's; this says what
 * a staff row means.
 *
 * The owner's rules, as for students:
 *
 * - **A value from a list must be on the list.** Designation, department,
 *   status and every other lookup, the role in the system and the person they
 *   report to must match by name or code. A value that does not keeps the
 *   whole row out, into the "Not imported" workbook with the reason.
 * - **A blank never blocks.** No column is required. On a person already on
 *   the directory a blank cell leaves what is there alone; on a new one it is
 *   simply not set.
 * - **Employee code decides who.** One already on the directory is that
 *   person, updated; a new one appoints a person under that code.
 * - **No code: the name decides who.** A blank Employee code looks for the
 *   person by name (SameNameMatch), dropping anybody whose date of birth or
 *   father's name says otherwise. Exactly one found is that person, updated;
 *   none found appoints a person under the next code in the series
 *   (StaffService); several found - and not told apart by mobile, email or
 *   date of joining - keeps the row out, asking for the code. A sheet filled
 *   in by hand and uploaded twice then never puts everybody on twice.
 *
 * Writes go through StaffService: an update is StaffService::update() with
 * only the columns the sheet filled in (it touches nothing else); a new
 * person is created from StaffService::attributes(), which keeps the status
 * and the leaving date in agreement exactly as the form does.
 *
 * The gross monthly salary is payroll's (SalarySetupService::saveMonthlySalary):
 * when the person who uploaded the sheet may set salaries, it becomes the
 * person's salary from the usual date - the whole of it as Basic, or split
 * through the template they are already on. Otherwise it is only kept on the
 * record, and only for somebody payroll has no salary for yet.
 */
class StaffImportService extends SheetImporter
{
    /**
     * What each of the export's columns is, by its English heading.
     *
     * [kind, target, list or bounds]. Kinds: code, text, mobile, email, date,
     * flag, lookup, money, number (target, [min, max, decimals]), role,
     * reports_to, ignore.
     */
    #[Words]
    private const COLUMNS = [
        'Employee code' => ['code', 'employee_code'],
        'Date of joining' => ['date', 'joined_on'],
        'Designation' => ['lookup', 'designation_code', 'designation'],
        'Department' => ['lookup', 'department_code', 'department'],
        'Employment type' => ['lookup', 'employment_type_code', 'employment_type'],
        'Role in the system' => ['role', 'role_id'],
        'Reports to' => ['reports_to', 'reports_to_id'],
        'Teaching staff' => ['flag', 'is_teaching'],
        'Status' => ['lookup', 'status_code', 'staff_status'],
        'Date of leaving' => ['date', 'left_on'],
        'First name' => ['text', 'first_name'],
        'Middle name' => ['text', 'middle_name'],
        'Last name' => ['text', 'last_name'],
        'Date of birth' => ['date', 'dob'],
        'Gender' => ['lookup', 'gender', 'gender'],
        'Marital status' => ['lookup', 'marital_status_code', 'marital_status'],
        'Father name' => ['text', 'father_name'],
        'Spouse name' => ['text', 'spouse_name'],
        'Blood group' => ['lookup', 'blood_group', 'blood_group'],
        'Category' => ['lookup', 'category_code', 'category'],
        'Religion' => ['lookup', 'religion_code', 'religion'],
        'Nationality' => ['lookup', 'nationality', 'nationality'],
        // Masked on the way out, so they can only ever come back as X's.
        'Aadhaar (masked)' => ['ignore'],
        'PAN (masked)' => ['ignore'],
        'CWSN' => ['flag', 'is_cwsn'],
        'UDISE' => ['text', 'udid'],
        'UDID' => ['text', 'udid'], // older sheets, before the column was renamed UDISE
        'Mobile' => ['mobile', 'mobile'],
        'Alternate mobile' => ['mobile', 'alternate_mobile'],
        'Email' => ['email', 'email'],
        'Current address' => ['text', 'current_address'],
        'Current city / town' => ['text', 'current_city'],
        'Current district' => ['text', 'current_district'],
        'Current state' => ['lookup', 'current_state_code', 'state'],
        'Current PIN code' => ['text', 'current_pin'],
        'Permanent address' => ['text', 'permanent_address'],
        'Permanent city / town' => ['text', 'permanent_city'],
        'Permanent district' => ['text', 'permanent_district'],
        'Permanent state' => ['lookup', 'permanent_state_code', 'state'],
        'Permanent PIN code' => ['text', 'permanent_pin'],
        'Emergency contact' => ['text', 'emergency_name'],
        'Emergency relationship' => ['lookup', 'emergency_relationship', 'relationship'],
        'Emergency mobile' => ['mobile', 'emergency_mobile'],
        'Highest qualification' => ['lookup', 'highest_qualification_code', 'qualification'],
        'Professional qualification' => ['text', 'professional_qualification'],
        'Specialisation' => ['text', 'specialisation'],
        'Subjects taught' => ['text', 'subjects_taught'],
        'Classes taught' => ['text', 'classes_taught'],
        'Experience (years)' => ['number', 'experience_years', [0, 99.9, 1]],
        'Previous employer' => ['text', 'previous_employer'],
        'Previous designation' => ['text', 'previous_designation'],
        'TET / CTET qualified' => ['flag', 'is_tet_qualified'],
        'TET / CTET roll no' => ['text', 'tet_roll_no'],
        'TET / CTET year' => ['number', 'tet_year', [1950, 2100, 0]],
        'Training hours this year' => ['number', 'training_hours', [0, 65535, 0]],
        'UDISE+ teacher code' => ['text', 'teacher_code'],
        'PF UAN' => ['text', 'pf_uan'],
        'ESI number' => ['text', 'esi_number'],
        'Bank' => ['lookup', 'bank_code', 'bank'],
        'Bank account no (masked)' => ['ignore'],
        'IFSC' => ['text', 'bank_ifsc'],
        'Gross monthly salary' => ['money', 'gross_salary'],
        'Notes' => ['text', 'notes'],
        // Set on Timetable setup and on Login access, not on the staff form.
        'Subjects on the timetable' => ['ignore'],
        'Login email' => ['ignore'],
        'Login role' => ['ignore'],
    ];

    private readonly LookupMatcher $lookups;

    /** @var array<string, int>|null normalised role name or code => id */
    private ?array $roleIndex = null;

    /** @var array<int, bool> importing user id => may set salaries (payroll.structure) */
    private array $setsSalaries = [];

    public function __construct(
        private readonly StaffService $staff,
        private readonly StaffExportService $staffExport,
        private readonly SalarySetupService $salaries,
        LookupCatalogue $catalogue,
    ) {
        $this->lookups = new LookupMatcher($catalogue);
    }

    /**
     * Take an uploaded sheet and queue the import. $onProgress as begin() says.
     *
     * @param  (callable(int, ?int=, ?string=): void)|null  $onProgress
     */
    public function start(UploadedFile $file, User $user, ?callable $onProgress = null): StaffImport
    {
        $import = $this->begin($file, $user, [], $onProgress);
        assert($import instanceof StaffImport);

        return $import;
    }

    /** @return list<string> the English headings the import never writes back */
    public static function readOnlyLabels(): array
    {
        return array_keys(array_filter(self::COLUMNS, fn (array $spec) => $spec[0] === 'ignore'));
    }

    protected function export(): SheetExport
    {
        return $this->staffExport;
    }

    protected function changeRegister(): ?string
    {
        return SheetImportChange::STAFF;
    }

    /** @param  Staff  $record */
    protected function snapshot(Model $record): array
    {
        return $this->staffExport->cellsOf($record);
    }

    /** @param  Staff  $record */
    protected function whoOf(Model $record): ?string
    {
        return StaffExportService::personCell($record);
    }

    protected function importModel(): string
    {
        return StaffImport::class;
    }

    protected function dispatchRun(int $importId): void
    {
        ImportStaff::dispatch($importId)->onQueue(self::QUEUE)->onConnection(WebQueueRunner::connection());
    }

    protected function folder(): string
    {
        return 'imports/staff';
    }

    protected function sheetName(): string
    {
        return __('Staff');
    }

    protected function templateName(): string
    {
        return 'staff-import-template.xlsx';
    }

    protected function noHeadingsMessage(string $headings): string
    {
        return __('None of the headings in the first row are the staff export\'s. The first row must name the columns - :headings and so on. Start from the blank template or an export.', [
            'headings' => $headings,
        ]);
    }

    protected function noRowsMessage(): string
    {
        return __('That sheet has headings but no staff under them.');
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
        return 'Employee code';
    }

    protected function columnKind(string $label): ?string
    {
        return self::COLUMNS[$label][0] ?? null;
    }

    protected function recordsWithCode(Model $import, string $code): Builder
    {
        // scope-exempt: withTrashed() only, so a person removed since is still found; the school is pinned.
        return Staff::withTrashed()->where('school_id', $import->school_id)->where('employee_code', $code);
    }

    protected function allRecords(Model $import): Builder
    {
        // scope-exempt: withTrashed() only, so a person removed since is still found; the school is pinned.
        return Staff::withTrashed()->where('school_id', $import->school_id);
    }

    /**
     * @param  StaffImport  $import
     * @param  list<string>  $headings
     * @param  array<int, string>  $columns
     * @param  list<mixed>  $cells
     * @return 'created'|'updated'
     */
    protected function saveRow(Model $import, array $headings, array $columns, array $cells): string
    {
        $problems = [];
        $data = [];
        $code = null;
        $reportsTo = null;

        foreach ($columns as $position => $label) {
            $raw = $cells[$position] ?? null;
            $value = Sheet::text($raw);

            if ($value === null) {
                continue;
            }

            $heading = $headings[$position] ?? __($label);
            $spec = self::COLUMNS[$label] ?? ['ignore'];

            switch ($spec[0]) {
                case 'code':
                    $code = $value;
                    break;

                case 'text':
                    $data[$spec[1]] = $value;
                    break;

                case 'mobile':
                    $data[$spec[1]] = Sheet::mobile($value);
                    break;

                case 'email':
                    if (filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                        $problems[] = __(':column ":value" is not an email address.', ['column' => $heading, 'value' => $value]);
                    } else {
                        $data[$spec[1]] = $value;
                    }
                    break;

                case 'date':
                    $date = Sheet::date($raw);

                    if ($date === null) {
                        $problems[] = __(':column ":value" is not a date. Write it as dd/mm/yyyy.', ['column' => $heading, 'value' => $value]);
                    } else {
                        $data[$spec[1]] = $date;
                    }
                    break;

                case 'flag':
                    // Anything that is not a clear yes or no is read as blank.
                    $flag = Sheet::flag($raw);

                    if ($flag !== null) {
                        $data[$spec[1]] = $flag;
                    }
                    break;

                case 'lookup':
                    $found = $this->lookups->code($spec[2], $value);

                    if ($found === null) {
                        $problems[] = $this->lookups->notOnList($heading, $value, $spec[2]);
                    } else {
                        $data[$spec[1]] = $found;
                    }
                    break;

                case 'money':
                    $amount = Sheet::money($raw);

                    if ($amount === null) {
                        $problems[] = __(':column ":value" is not a number.', ['column' => $heading, 'value' => $value]);
                    } else {
                        $data[$spec[1]] = $amount;
                    }
                    break;

                case 'number':
                    [$min, $max, $decimals] = $spec[2];
                    $number = Sheet::number($raw, $min, $max, $decimals);

                    if ($number === null) {
                        $problems[] = $decimals > 0
                            ? __(':column ":value" is not a number from :min to :max, with at most one decimal place.', ['column' => $heading, 'value' => $value, 'min' => $min, 'max' => $max])
                            : __(':column ":value" is not a whole number from :min to :max.', ['column' => $heading, 'value' => $value, 'min' => $min, 'max' => $max]);
                    } else {
                        $data[$spec[1]] = $number;
                    }
                    break;

                case 'role':
                    $roleId = $this->roleId($value);

                    if ($roleId === null) {
                        $problems[] = __(':column ":value" is not a staff role on Settings → Roles.', ['column' => $heading, 'value' => $value]);
                    } else {
                        $data[$spec[1]] = $roleId;
                    }
                    break;

                case 'reports_to':
                    $reportsTo = $this->reportsTo($value);

                    if ($reportsTo === null) {
                        $problems[] = __(':column ":value" is not an employee code on the staff directory.', ['column' => $heading, 'value' => $value]);
                    } else {
                        $data[$spec[1]] = $reportsTo->id;
                    }
                    break;
            }
        }

        // Who this row is: the person with this employee code - or, with no
        // code, the one person with this name - or nobody yet.
        // A removed person's code stays theirs (the numbering counts removed
        // rows too), so it is refused rather than reused.
        $person = null;

        if ($code !== null) {
            // scope-exempt: withTrashed() only, to find a removed person's code; the school is pinned below.
            $person = Staff::withTrashed()->where('school_id', $import->school_id)->where('employee_code', $code)->first();

            if ($person?->trashed()) {
                $problems[] = __('Employee code ":value" belongs to a member of staff who was removed from the directory.', ['value' => $code]);
            }
        } else {
            // No code on the row: the person already on the directory with
            // this name, when exactly one fits (sameNamePeople).
            $name = SameNameMatch::name($data['first_name'] ?? null, $data['middle_name'] ?? null, $data['last_name'] ?? null);
            $matches = $this->sameNamePeople($name, $data);
            $person = $matches->count() === 1 ? $matches->first() : null;

            if ($matches->count() > 1) {
                $problems[] = __(':name matches :count people already on the staff list. Fill in their Employee code on this row so the right one is updated.', [
                    'name' => trim(implode(' ', array_filter([$data['first_name'] ?? null, $data['middle_name'] ?? null, $data['last_name'] ?? null]))),
                    'count' => $matches->count(),
                ]);
            }
        }

        if ($person !== null && $reportsTo !== null && $reportsTo->id === $person->id) {
            $problems[] = __('Reports to: :name cannot report to themselves.', ['name' => $person->fullName() ?: $code]);
        }

        if ($problems !== []) {
            throw new RowNotImported(implode("\n", $problems));
        }

        // A leaving date with no status on the sheet: the person has left,
        // as the form has it - StaffService turns an active status with a
        // leaving date into Resigned.
        if (isset($data['left_on']) && ! isset($data['status_code']) && ($person === null || $person->status === 'ACTIVE')) {
            $data['status'] = 'ACTIVE';
        }

        $userId = $import->user_id;

        // The salary is saved on its own, after the person (saveSalary).
        $salary = $data['gross_salary'] ?? null;
        unset($data['gross_salary']);

        $this->rowIsAbout($person);

        if ($person !== null) {
            if ($data !== []) {
                $this->staff->update($person, $data, $userId);
            }

            if ($salary !== null) {
                $this->saveSalary($person->fresh() ?? $person, (string) $salary, $import);
            }

            return 'updated';
        }

        $person = Staff::create($this->staff->attributes($data) + [
            'school_id' => $import->school_id,
            'employee_code' => $code ?? $this->staff->nextEmployeeCode(),
            // The directory cannot hold a person without these, and a blank
            // cell must not keep them off it. Joining defaults to today, as
            // on the form.
            'first_name' => '',
            'last_name' => '',
            'mobile' => '',
            'joined_on' => now()->toDateString(),
            'created_by' => $userId,
            'updated_by' => $userId,
        ]);
        $this->rowSaved($person);

        if ($salary !== null) {
            $this->saveSalary($person, (string) $salary, $import);
        }

        // A new person gets a login, as on the form (StaffService::giveLogin).
        // One that cannot be made - no email, no role - never keeps the
        // person out; it is only counted, inside this row's own transaction
        // so a row read twice is never counted twice.
        $counter = $this->staff->giveLogin($person) === null ? 'logins_made_count' : 'logins_skipped_count';
        // scope-exempt: the import's own row, found by id.
        $import->newQuery()->withoutGlobalScopes()->whereKey($import->getKey())->increment($counter);

        return 'created';
    }

    /**
     * A row's gross monthly salary. With payroll.structure it is the person's
     * salary from SalarySetupService::defaultSalaryFrom() - nothing is written
     * when it is already their salary, and somebody on a template keeps it
     * (the amount is split through it). A salary made up by hand, line by
     * line, is never flattened from a sheet: the row stays out.
     *
     * Without that permission the figure only goes on the record, and only
     * for somebody payroll has no salary for - so the record never disagrees
     * with what is paid.
     *
     * @throws RowNotImported
     */
    private function saveSalary(Staff $person, string $amount, StaffImport $import): void
    {
        if (Rupees::isZero($amount)) {
            return;
        }

        $heading = __('Gross monthly salary');

        if (! $this->setsSalaries($import->user_id)) {
            if (! $person->salaryStructures()->exists()) {
                Staff::query()->whereKey($person->id)->toBase()->update(['gross_salary' => Rupees::money($amount)]);
            }

            return;
        }

        $from = $this->salaries->defaultSalaryFrom($person);
        $current = $this->salaries->structureOn($person, $from);

        if ($current !== null && Rupees::cmp($current->gross, $amount) === 0) {
            return;
        }

        if ($current !== null && $current->template_id === null && $this->salaries->hasBreakup($current)) {
            throw new RowNotImported(__(':column: :name has a salary made up of several parts. Change it on Payroll → Salary setup.', [
                'column' => $heading, 'name' => $person->fullName() ?: $person->employee_code,
            ]));
        }

        try {
            $this->salaries->saveMonthlySalary($person, $amount, $from, $current?->template_id);
        } catch (DomainRefusal $refusal) {
            throw new RowNotImported(__(':column: :message', ['column' => $heading, 'message' => $refusal->getMessage()]));
        }
    }

    private function setsSalaries(?int $userId): bool
    {
        if ($userId === null) {
            return false;
        }

        return $this->setsSalaries[$userId] ??= (bool) User::query()->find($userId)?->can('payroll.structure');
    }

    /**
     * Who a row without an Employee code is (SameNameMatch has the steps).
     * Staff on the directory with the row's name, less anybody whose date of
     * birth or father's name is filled in on both sides and different. When
     * that leaves several, the same mobile, then the same email, then the
     * same date of joining picks one.
     *
     * Returns the people still left: none (the row is somebody new), one (the
     * row is them) or several (nobody can tell which - the row stays out).
     *
     * @param  array<string, mixed>  $data  the row's values, by column
     * @return EloquentCollection<int, Staff>
     */
    private function sameNamePeople(string $name, array $data): EloquentCollection
    {
        $people = SameNameMatch::candidates(Staff::query(), $name, fn (Staff $staff) => $staff->fullName())
            ->reject(fn (Staff $staff) => SameNameMatch::differs($data['dob'] ?? null, $staff->dob)
                || SameNameMatch::differs($data['father_name'] ?? null, $staff->father_name))
            ->values();

        if ($people->count() < 2) {
            return $people;
        }

        $picked = SameNameMatch::pick($people, [
            fn (Staff $staff) => SameNameMatch::same($data['mobile'] ?? null, $staff->mobile),
            fn (Staff $staff) => SameNameMatch::same($data['email'] ?? null, $staff->email),
            fn (Staff $staff) => SameNameMatch::same($data['joined_on'] ?? null, $staff->joined_on),
        ]);

        return $picked !== null ? new EloquentCollection([$picked]) : $people;
    }

    /** A staff role (Role::forStaff) by its name or its code. */
    private function roleId(string $value): ?int
    {
        if ($this->roleIndex === null) {
            $roles = Role::query()->forStaff()->get(['id', 'code', 'name']);
            $this->roleIndex = [];

            // Names first, so a role named like another's code is found by name.
            foreach ($roles as $role) {
                $this->roleIndex[Sheet::normal((string) $role->name)] ??= (int) $role->id;
            }

            foreach ($roles as $role) {
                $this->roleIndex[Sheet::normal((string) $role->code)] ??= (int) $role->id;
            }
        }

        return $this->roleIndex[Sheet::normal($value)] ?? null;
    }

    /**
     * The person a "Reports to" cell names: the export writes "Name (code)";
     * a code on its own is read too. Only somebody still on the directory.
     */
    private function reportsTo(string $value): ?Staff
    {
        $code = preg_match('/\(([^()]+)\)\s*$/u', $value, $m) ? trim($m[1]) : $value;

        return Staff::query()->where('employee_code', $code)->first();
    }
}

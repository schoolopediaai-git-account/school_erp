<?php

namespace App\Services;

use App\Models\Staff;
use App\Models\Subject;
use App\Services\Payroll\SalarySetupService;
use App\Support\Imports\HasSheetColumns;
use App\Support\Imports\Sheet;
use App\Support\Imports\SheetExport;
use App\Support\Privacy\Mask;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The staff directory as an Excel workbook: every detail of each person on
 * the staff form - appointment, personal, contact, qualification, PF, ESI,
 * bank and salary - one row per person.
 *
 * Streamed row by row (Support\Imports\Sheet). Aadhaar, PAN and the bank
 * account number are masked, as on every screen read over a shared desk
 * (Support\Privacy\Mask). Passwords, documents and photographs are never in
 * it. The last three columns - the subjects on the timetable and the login -
 * are for reading only; the import does not write them back.
 *
 * The gross monthly salary is payroll's figure in force today - the same one
 * the staff list and Incomplete data read - and is in the workbook only for somebody who may see
 * payroll (payroll.view). With nobody signed in - the import's queue worker
 * reading the headings back - it is kept, so a sheet with it still reads.
 */
class StaffExportService implements SheetExport
{
    use HasSheetColumns;

    /** Staff fetched per database round trip. */
    private const CHUNK = 200;

    /** @var array<int, string> staff id => payroll's monthly gross today, for the rows being written */
    private array $monthly = [];

    public function __construct(private readonly SalarySetupService $salaries) {}

    /** @param  Builder<Staff>  $staff  already filtered the way the list is */
    public function download(Builder $staff, string $fileName): StreamedResponse
    {
        return Sheet::download($fileName, __('Staff'), $this->headings(), $this->rows($staff));
    }

    /**
     * One row per person, in the order of headings().
     *
     * @param  Builder<Staff>  $staff
     * @return \Generator<int, list<string|int|float|null>>
     */
    public function rows(Builder $staff): \Generator
    {
        $query = (clone $staff)->with(['role', 'reportsTo', 'user.role', 'canTeach']);
        $columns = array_values($this->columns());

        // One query for every salary on the sheet, not one per row.
        $this->monthly = $this->showsSalary()
            ? $this->salaries->monthlySalaries((clone $staff)->reorder()->pluck('staff.id'))
            : [];

        // lazy(), not lazyById(): the rows come in the list's own order (the
        // headings' sort), and paging by id under another order skips rows.
        foreach ($query->lazy(self::CHUNK) as $person) {
            yield array_map(fn (callable $cell) => $cell($person), $columns);
        }
    }

    /**
     * One person's row, heading => cell - what an import compares before and
     * after it saves them (StaffImportService::snapshot()).
     *
     * @return array<string, string|int|float|null>
     */
    public function cellsOf(Staff $person): array
    {
        $this->monthly = $this->showsSalary() ? $this->salaries->monthlySalaries([$person->id]) : [];

        return array_map(fn (callable $cell) => $cell($person), $this->columns());
    }

    /**
     * How a person is named in a "Reports to" cell - the name, and the
     * employee code the import finds them by.
     */
    public static function personCell(Staff $person): string
    {
        return trim($person->fullName().' ('.$person->employee_code.')');
    }

    /** Salaries are for Payroll's eyes only (owner, 2026-10-29). */
    private function showsSalary(): bool
    {
        $user = auth()->user();

        return $user === null || $user->can('payroll.view');
    }

    /**
     * Heading => how to read it off a member of staff. One list, so the
     * header and the cells can never drift apart.
     *
     * @return array<string, callable(Staff): (string|int|float|null)>
     */
    protected function columns(): array
    {
        $date = fn ($value) => $value?->format('d/m/Y');
        $yes = fn (bool $value) => $value ? __('Yes') : __('No');
        $number = fn ($value) => $value !== null ? (float) $value : null;

        $columns = [
            // Appointment
            __('Employee code') => fn (Staff $s) => $s->employee_code,
            __('Date of joining') => fn (Staff $s) => $date($s->joined_on),
            __('Designation') => fn (Staff $s) => $s->lookupLabel('designation_code'),
            __('Department') => fn (Staff $s) => $s->lookupLabel('department_code'),
            __('Employment type') => fn (Staff $s) => $s->lookupLabel('employment_type_code'),
            __('Role in the system') => fn (Staff $s) => $s->role?->name,
            __('Reports to') => fn (Staff $s) => $s->reportsTo ? self::personCell($s->reportsTo) : null,
            __('Teaching staff') => fn (Staff $s) => $yes((bool) $s->is_teaching),
            __('Status') => fn (Staff $s) => $s->statusLabel(),
            __('Date of leaving') => fn (Staff $s) => $date($s->left_on),
            // Personal
            __('First name') => fn (Staff $s) => $s->first_name,
            __('Middle name') => fn (Staff $s) => $s->middle_name,
            __('Last name') => fn (Staff $s) => $s->last_name,
            __('Date of birth') => fn (Staff $s) => $date($s->dob),
            __('Gender') => fn (Staff $s) => $s->lookupLabel('gender'),
            __('Marital status') => fn (Staff $s) => $s->lookupLabel('marital_status_code'),
            __('Father name') => fn (Staff $s) => $s->father_name,
            __('Spouse name') => fn (Staff $s) => $s->spouse_name,
            __('Blood group') => fn (Staff $s) => $s->lookupLabel('blood_group'),
            __('Category') => fn (Staff $s) => $s->lookupLabel('category_code'),
            __('Religion') => fn (Staff $s) => $s->lookupLabel('religion_code'),
            __('Nationality') => fn (Staff $s) => $s->lookupLabel('nationality'),
            __('Aadhaar (masked)') => fn (Staff $s) => Mask::aadhaar($s->aadhaar),
            __('PAN (masked)') => fn (Staff $s) => Mask::pan($s->pan),
            __('CWSN') => fn (Staff $s) => $yes((bool) $s->is_cwsn),
            __('UDISE') => fn (Staff $s) => $s->udid,
            // Contact
            __('Mobile') => fn (Staff $s) => $s->mobile ?: null,
            __('Alternate mobile') => fn (Staff $s) => $s->alternate_mobile,
            __('Email') => fn (Staff $s) => $s->email,
            __('Current address') => fn (Staff $s) => $s->current_address,
            __('Current city / town') => fn (Staff $s) => $s->current_city,
            __('Current district') => fn (Staff $s) => $s->current_district,
            __('Current state') => fn (Staff $s) => $s->lookupLabel('current_state_code'),
            __('Current PIN code') => fn (Staff $s) => $s->current_pin,
            __('Permanent address') => fn (Staff $s) => $s->permanent_address,
            __('Permanent city / town') => fn (Staff $s) => $s->permanent_city,
            __('Permanent district') => fn (Staff $s) => $s->permanent_district,
            __('Permanent state') => fn (Staff $s) => $s->lookupLabel('permanent_state_code'),
            __('Permanent PIN code') => fn (Staff $s) => $s->permanent_pin,
            __('Emergency contact') => fn (Staff $s) => $s->emergency_name,
            __('Emergency relationship') => fn (Staff $s) => $s->lookupLabel('emergency_relationship'),
            __('Emergency mobile') => fn (Staff $s) => $s->emergency_mobile,
            // Qualification and experience
            __('Highest qualification') => fn (Staff $s) => $s->lookupLabel('highest_qualification_code'),
            __('Professional qualification') => fn (Staff $s) => $s->professional_qualification,
            __('Specialisation') => fn (Staff $s) => $s->specialisation,
            __('Subjects taught') => fn (Staff $s) => $s->subjects_taught,
            __('Classes taught') => fn (Staff $s) => $s->classes_taught,
            __('Experience (years)') => fn (Staff $s) => $number($s->experience_years),
            __('Previous employer') => fn (Staff $s) => $s->previous_employer,
            __('Previous designation') => fn (Staff $s) => $s->previous_designation,
            __('TET / CTET qualified') => fn (Staff $s) => $yes((bool) $s->is_tet_qualified),
            __('TET / CTET roll no') => fn (Staff $s) => $s->tet_roll_no,
            __('TET / CTET year') => fn (Staff $s) => $s->tet_year,
            __('Training hours this year') => fn (Staff $s) => $s->training_hours,
            __('UDISE+ teacher code') => fn (Staff $s) => $s->teacher_code,
            // PF, ESI, bank and pay
            __('PF UAN') => fn (Staff $s) => $s->pf_uan,
            __('ESI number') => fn (Staff $s) => $s->esi_number,
            __('Bank') => fn (Staff $s) => $s->lookupLabel('bank_code'),
            __('Bank account no (masked)') => fn (Staff $s) => Mask::account($s->bank_account_no),
            __('IFSC') => fn (Staff $s) => $s->bank_ifsc,
            // Payroll's figure only, as the staff list and Incomplete data read it:
            // a record figure with no salary version is not a salary yet.
            __('Gross monthly salary') => fn (Staff $s) => $number($this->monthly[$s->id] ?? null),
            __('Notes') => fn (Staff $s) => $s->notes,
            // For reading only: set on Timetable setup and on Login access.
            __('Subjects on the timetable') => fn (Staff $s) => $s->canTeach
                ->map(fn (Subject $subject) => $subject->name)
                ->sort()->implode(', ') ?: null,
            __('Login email') => fn (Staff $s) => $s->user?->email,
            __('Login role') => fn (Staff $s) => $s->user?->role?->name,
        ];

        if (! $this->showsSalary()) {
            unset($columns[__('Gross monthly salary')]);
        }

        return $columns;
    }
}

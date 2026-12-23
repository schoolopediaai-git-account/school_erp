<?php

namespace App\Services;

use App\Models\Accounts\AccountCompany;
use App\Models\Student;
use App\Services\Accounts\StudentCompanyResolver;
use App\Support\Imports\HasSheetColumns;
use App\Support\Imports\Sheet;
use App\Support\Imports\SheetExport;
use App\Support\Privacy\Mask;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The student register as an Excel workbook: every detail of each student,
 * their class this session, their Parent ID and both parents - one row per
 * student.
 *
 * Streamed row by row (Support\Imports\Sheet), so a school of a few thousand
 * never holds the whole register in memory. Aadhaar is masked, as on every
 * screen that is read over a shared desk (Support\Privacy\Mask); nothing on
 * payroll or fees.
 */
class StudentExportService implements SheetExport
{
    use HasSheetColumns;

    /** Students fetched per database round trip. */
    private const CHUNK = 200;

    /**
     * Whether this is the import's sheet (forImport()). Only that sheet has
     * the hand-picked School / Company column. The Board column is on both:
     * the board is never shown on screens or prints, but the Students export
     * carries it (owner, 2026-12-06).
     */
    private bool $forImport = false;

    /** @var array<int, string>|null company id => name, read once */
    private ?array $companyNames = null;

    private function companyName(Student $student): ?string
    {
        if ($student->account_company_id === null) {
            return null;
        }

        $this->companyNames ??= AccountCompany::query()->pluck('name', 'id')->map(fn ($n) => (string) $n)->all();

        return $this->companyNames[(int) $student->account_company_id] ?? null;
    }

    /** The same sheet for StudentImportService. */
    public function forImport(): static
    {
        $sheet = clone $this;
        $sheet->forImport = true;

        return $sheet;
    }

    /** @param  Builder<Student>  $students  already filtered the way the list is */
    public function download(Builder $students, string $fileName): StreamedResponse
    {
        return Sheet::download($fileName, __('Students'), $this->headings(), $this->rows($students), $this->requiredPositions());
    }

    /**
     * What the admission form will not save a student without
     * (StudentRequest) - marked on the sheet so a school filling it in knows
     * what to collect. The import itself still takes a blank (see
     * StudentImportService).
     *
     * @return list<string>
     */
    protected function required(): array
    {
        return [
            'Admission date', 'Admission type', 'Class',
            'First name', 'Last name', 'Date of birth', 'Gender', 'Category',
            'Address', 'City / town', 'District', 'State', 'PIN code',
            'Emergency contact', 'Emergency relationship', 'Emergency mobile',
            'Father name', 'Father mobile', 'Mother name',
        ];
    }

    /**
     * One row per student, in the order of headings().
     *
     * @param  Builder<Student>  $students
     * @return \Generator<int, list<string|int|float|null>>
     */
    public function rows(Builder $students): \Generator
    {
        $query = (clone $students)->with([
            'currentEnrollment.schoolClass', 'currentEnrollment.section',
            'family', 'father', 'mother', 'familyMembers',
        ]);

        // lazy(), not lazyById(): the rows come in the list's own order (the
        // headings' sort), and paging by id under another order skips rows.
        foreach ($query->lazy(self::CHUNK) as $student) {
            yield array_map(fn (callable $cell) => $cell($student), array_values($this->columns()));
        }
    }

    /**
     * One student's row, heading => cell - what an import compares before and
     * after it saves them (StudentImportService::snapshot()).
     *
     * @return array<string, string|int|float|null>
     */
    public function cellsOf(Student $student): array
    {
        return array_map(fn (callable $cell) => $cell($student), $this->columns());
    }

    /**
     * Heading => how to read it off a student. One list, so the header and the
     * cells can never drift apart.
     *
     * @return array<string, callable(Student): (string|int|float|null)>
     */
    protected function columns(): array
    {
        $date = fn ($value) => $value?->format('d/m/Y');
        $yes = fn (bool $value) => $value ? __('Yes') : __('No');
        $enrol = fn (Student $s) => $s->currentEnrollment;

        return [
            // Admission
            __('Admission no') => fn (Student $s) => $s->admission_no,
            __('Admission date') => fn (Student $s) => $date($s->admission_date),
            __('Admission type') => fn (Student $s) => $s->lookupLabel('admission_type_code'),
            __('Status') => fn (Student $s) => $s->lookupLabel('status_code') ?? $s->status,
            __('Class') => fn (Student $s) => $enrol($s)?->schoolClass?->name,
            __('Section') => fn (Student $s) => $enrol($s)?->section?->name,
            __('Roll no') => fn (Student $s) => $enrol($s)?->roll_no,
            __('Stream') => fn (Student $s) => $enrol($s)?->lookupLabel('stream_code'),
            __('House') => fn (Student $s) => $enrol($s)?->lookupLabel('house_code'),
            __('Board') => fn (Student $s) => $s->lookupLabel('board_code'),
            // The accounts company picked by hand - only when the school picks
            // it so (multi-company plan §4.1), and only on the import's sheet.
            ...($this->forImport && app(StudentCompanyResolver::class)->mode() === StudentCompanyResolver::BY_MANUAL
                ? [__('School / Company') => fn (Student $s) => $this->companyName($s)]
                : []),
            // The student
            __('First name') => fn (Student $s) => $s->first_name,
            __('Middle name') => fn (Student $s) => $s->middle_name,
            __('Last name') => fn (Student $s) => $s->last_name,
            __('Date of birth') => fn (Student $s) => $date($s->dob),
            __('Gender') => fn (Student $s) => $s->lookupLabel('gender'),
            __('Blood group') => fn (Student $s) => $s->lookupLabel('blood_group'),
            __('Category') => fn (Student $s) => $s->lookupLabel('category_code'),
            __('Religion') => fn (Student $s) => $s->lookupLabel('religion_code'),
            __('Mother tongue') => fn (Student $s) => $s->lookupLabel('mother_tongue_code'),
            __('Nationality') => fn (Student $s) => $s->lookupLabel('nationality'),
            __('Place of birth') => fn (Student $s) => $s->place_of_birth,
            __('Aadhaar (masked)') => fn (Student $s) => Mask::aadhaar($s->aadhaar),
            __('APAAR ID') => fn (Student $s) => $s->apaar_id,
            __('PEN') => fn (Student $s) => $s->pen,
            __('Board registration no') => fn (Student $s) => $s->board_reg_no,
            __('Identification mark 1') => fn (Student $s) => $s->identification_mark_1,
            __('Identification mark 2') => fn (Student $s) => $s->identification_mark_2,
            __('RTE') => fn (Student $s) => $yes((bool) $s->is_rte),
            __('Single girl child') => fn (Student $s) => $yes((bool) $s->is_single_girl_child),
            __('Single parent') => fn (Student $s) => $yes((bool) $s->is_single_parent),
            __('CWSN') => fn (Student $s) => $yes((bool) $s->is_cwsn),
            __('UDISE') => fn (Student $s) => $s->udid,
            // Home and emergency
            __('Address') => fn (Student $s) => $s->permanent_address,
            __('City / town') => fn (Student $s) => $s->permanent_city,
            __('District') => fn (Student $s) => $s->permanent_district,
            __('State') => fn (Student $s) => $s->lookupLabel('permanent_state_code'),
            __('PIN code') => fn (Student $s) => $s->permanent_pin,
            __('Emergency contact') => fn (Student $s) => $s->emergency_name,
            __('Emergency relationship') => fn (Student $s) => $s->lookupLabel('emergency_relationship'),
            __('Emergency mobile') => fn (Student $s) => $s->emergency_mobile,
            // Parents
            __('Parent ID') => fn (Student $s) => $s->family?->code,
            __('Father name') => fn (Student $s) => $s->father?->name,
            __('Father mobile') => fn (Student $s) => $s->father?->mobile,
            __('Father email') => fn (Student $s) => $s->father?->email,
            __('Father occupation') => fn (Student $s) => $s->father?->occupation,
            __('Father annual income') => fn (Student $s) => $s->father?->annual_income !== null ? (float) $s->father->annual_income : null,
            __('Mother name') => fn (Student $s) => $s->mother?->name,
            __('Mother mobile') => fn (Student $s) => $s->mother?->mobile,
            __('Mother email') => fn (Student $s) => $s->mother?->email,
            __('Mother occupation') => fn (Student $s) => $s->mother?->occupation,
            __('Brothers and sisters') => fn (Student $s) => $s->siblings()
                ->map(fn (Student $sibling) => $sibling->fullName().' ('.$sibling->admission_no.')')
                ->implode(', ') ?: null,
            // Previous school
            __('Previous school') => fn (Student $s) => $s->prev_school_name,
            __('Previous board') => fn (Student $s) => $s->lookupLabel('prev_board_code'),
            __('TC number') => fn (Student $s) => $s->tc_number,
            __('TC date') => fn (Student $s) => $date($s->tc_date),
            // Health and other
            __('Allergies') => fn (Student $s) => $s->allergies,
            __('Chronic conditions') => fn (Student $s) => $s->chronic_conditions,
            __('School transport') => fn (Student $s) => $yes((bool) $s->needs_transport),
            __('Fee concession') => fn (Student $s) => $s->lookupLabel('concession_type_code'),
        ];
    }
}

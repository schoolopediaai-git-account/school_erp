<?php

namespace App\Services;

use App\Models\Student;
use App\Support\Privacy\Mask;
use Illuminate\Database\Eloquent\Builder;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The student register as an Excel workbook: every detail of each student,
 * their class this session, their Parent ID and both parents - one row per
 * student.
 *
 * Streamed row by row (OpenSpout), so a school of a few thousand never holds
 * the whole register in memory. Aadhaar is masked, as on every screen that is
 * read over a shared desk (Support\Privacy\Mask); nothing on payroll or fees.
 */
class StudentExportService
{
    /** Students fetched per database round trip. */
    private const CHUNK = 200;

    /** @return list<string> the header row */
    public function headings(): array
    {
        return array_keys($this->columns());
    }

    /** @param  Builder<Student>  $students  already filtered the way the list is */
    public function download(Builder $students, string $fileName): StreamedResponse
    {
        return response()->streamDownload(function () use ($students) {
            $options = new Options;
            // Wide enough to read without dragging every column open.
            $options->setColumnWidthForRange(18, 1, count($this->columns()));

            $writer = new Writer($options);
            $writer->openToFile('php://output');
            // The header stays in view while scrolling down the register.
            $writer->getCurrentSheet()->setName(__('Students'))->setSheetView((new SheetView)->setFreezeRow(2));

            $writer->addRow(Row::fromValues($this->headings(), (new Style)->setFontBold()));

            foreach ($this->rows($students) as $row) {
                $writer->addRow(Row::fromValues($row));
            }

            $writer->close();
        }, $fileName, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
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

        foreach ($query->lazyById(self::CHUNK) as $student) {
            yield array_map(fn (callable $cell) => $cell($student), array_values($this->columns()));
        }
    }

    /**
     * Heading => how to read it off a student. One list, so the header and the
     * cells can never drift apart.
     *
     * @return array<string, callable(Student): (string|int|float|null)>
     */
    private function columns(): array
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
            __('UDID') => fn (Student $s) => $s->udid,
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

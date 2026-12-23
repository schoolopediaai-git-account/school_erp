<?php

namespace App\Services;

use App\Models\Holiday;
use App\Models\Staff;
use App\Support\Attendance\AttendanceStatus;
use App\Support\Context\SchoolContext;
use Carbon\CarbonImmutable;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options as WriterOptions;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The sample file for Staff attendance -> Import from Excel (owner,
 * 2026-11-09: "sample file download ka vi dena taki user ko pata chale kis
 * format main keya data rakhna hai").
 *
 * Three sheets:
 *   - Staff Attendance: the headings and a few example rows. The one sheet
 *     the import reads (StaffAttendanceImportService). The code, date and
 *     time columns are text, so Excel keeps "0042" and "09-11-2026" as typed.
 *   - How to fill: one line per column, in plain words, and what each
 *     status code means.
 *   - Staff list: every member of staff on the roll, to copy the code and
 *     the name from.
 *
 * The example rows are made-up people (SAMPLE-1...), never this school's
 * staff: a sample uploaded unchanged comes in as nothing.
 */
class StaffAttendanceSampleService
{
    /** Columns kept as text: Employee Code, Date, In Time, Out Time (from 0). */
    private const TEXT_COLUMNS = [0, 2, 4, 5];

    /** Blank rows made ready as text below the examples, for typing into. */
    private const READY_ROWS = 500;

    private const ON_ROLL = ['ACTIVE', 'ON_LEAVE'];

    public function __construct(
        private readonly SchoolContext $context,
        private readonly AttendanceService $attendance,
    ) {}

    public function download(): StreamedResponse
    {
        return response()->streamDownload(fn () => $this->write('php://output'), 'staff-attendance-sample.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function write(string $target): void
    {
        $staff = Staff::query()->whereIn('status', self::ON_ROLL)
            ->orderBy('first_name')->orderBy('last_name')->orderBy('id')
            ->get(['id', 'employee_code', 'first_name', 'middle_name', 'last_name']);

        $bold = (new Style)->setFontBold();
        $text = (new Style)->setFormat('@');
        $wrap = (new Style)->setShouldWrapText();

        $writer = new Writer(new WriterOptions);
        $writer->openToFile($target);

        // ------------------------------------------------ Staff Attendance
        $sheet = $writer->getCurrentSheet();
        $sheet->setName(StaffAttendanceImportService::SHEET)->setSheetView((new SheetView)->setFreezeRow(2));
        foreach ([1 => 16, 2 => 28, 3 => 14, 4 => 10, 5 => 11, 6 => 11, 7 => 40] as $column => $width) {
            $sheet->setColumnWidth($width, $column);
        }

        $writer->addRow(new Row(array_map(fn (string $h) => Cell::fromValue($h, $bold), StaffAttendanceImportService::HEADINGS)));

        $examples = $this->examples();
        foreach ($examples as $values) {
            $writer->addRow($this->textRow($values, $text));
        }

        // Ready rows: the code, date and time cells already text, so what is
        // typed into them stays as typed.
        for ($i = 0; $i < self::READY_ROWS; $i++) {
            $writer->addRow($this->textRow(array_fill(0, count(StaffAttendanceImportService::HEADINGS), null), $text));
        }

        // ------------------------------------------------------ How to fill
        $how = $writer->addNewSheetAndMakeItCurrent();
        $how->setName('How to fill')->setSheetView((new SheetView)->setFreezeRow(2));
        $how->setColumnWidth(18, 1);
        $how->setColumnWidth(110, 2);

        $writer->addRow(new Row([Cell::fromValue(__('Column'), $bold), Cell::fromValue(__('What to type'), $bold)]));
        foreach ($this->howTo() as [$first, $second, $isHeading]) {
            $writer->addRow(new Row([
                Cell::fromValue($first, $isHeading ? $bold : null),
                Cell::fromValue($second, $isHeading ? $bold : $wrap),
            ]));
        }

        // ------------------------------------------------------- Staff list
        $list = $writer->addNewSheetAndMakeItCurrent();
        $list->setName('Staff list')->setSheetView((new SheetView)->setFreezeRow(2));
        $list->setColumnWidth(16, 1);
        $list->setColumnWidth(32, 2);

        $writer->addRow(new Row([Cell::fromValue('Employee Code', $bold), Cell::fromValue('Staff Name', $bold)]));
        foreach ($staff as $person) {
            $writer->addRow(new Row([Cell::fromValue((string) $person->employee_code, $text), Cell::fromValue($person->fullName())]));
        }

        $writer->close();
    }

    /**
     * Four example rows on two recent working days, for made-up people:
     * SAMPLE-1..SAMPLE-4, codes no staff member has, so a sample uploaded
     * unchanged is left out at Check ("not in the ERP") and never marks a
     * real person (as the fee payments template does).
     *
     * @return list<list<string|null>>
     */
    private function examples(): array
    {
        [$first, $second] = $this->days();

        return [
            ['SAMPLE-1', 'Sample Teacher 1', $first, AttendanceStatus::PRESENT, '09:00', '15:30', null],
            ['SAMPLE-2', 'Sample Teacher 2', $first, AttendanceStatus::ABSENT, null, null, __('Fever')],
            ['SAMPLE-3', 'Sample Teacher 3', $second, AttendanceStatus::LATE, '09:40', '15:30', __('Bus was late')],
            ['SAMPLE-4', 'Sample Teacher 4', $second, AttendanceStatus::ON_DUTY, null, null, __('Exam duty at another school')],
        ];
    }

    /** @return array{0: string, 1: string} two recent working days for staff, as DD-MM-YYYY */
    private function days(): array
    {
        $session = $this->context->session();
        $upTo = CarbonImmutable::today();

        if ($session !== null && $upTo->gt($session->ends_on)) {
            $upTo = CarbonImmutable::parse($session->ends_on);
        }

        $days = $this->attendance->recentWorkingDays($upTo, 2, Holiday::APPLIES_STAFF);

        if (count($days) < 2) {
            $days = [$upTo->subDay(), $upTo];
        }

        return [$days[0]->format('d-m-Y'), $days[1]->format('d-m-Y')];
    }

    /** @param list<string|null> $values */
    private function textRow(array $values, Style $text): Row
    {
        return new Row(array_map(
            fn ($value, int $i) => in_array($i, self::TEXT_COLUMNS, true)
                ? Cell::fromValue($value ?? '', $text)
                : Cell::fromValue($value),
            $values,
            array_keys($values),
        ));
    }

    /** @return list<array{0: string, 1: string, 2: bool}> */
    private function howTo(): array
    {
        $session = $this->context->session();
        $year = $session?->name ?? __('this');

        $lines = [
            ['Employee Code', __('The code of the staff member in the ERP. Copy it from the "Staff list" sheet. You must fill it.'), false],
            ['Staff Name', __('The name of the staff member, the same as in the ERP. It must match the Employee Code. You must fill it.'), false],
            ['Date', __('The day, as DD-MM-YYYY. For example 09-11-2026 is 9 November 2026. It must be in the :year session. It cannot be a day that has not come yet, a Sunday or a holiday. You must fill it.', ['year' => $year]), false],
            ['Status', __('One code from the list below, like P or A. You can also type the word, like Present or Absent. You must fill it.'), false],
            ['In Time', __('The time the person came, like 09:05 or 9:05 AM. You can leave it empty.'), false],
            ['Out Time', __('The time the person went home, like 15:30 or 3:30 PM. It cannot be before the In Time. You can leave it empty.'), false],
            ['Remark', __('A short note, like "Fever". Up to :max letters. You can leave it empty.', ['max' => StaffAttendanceImportService::REMARK_MAX]), false],
            ['', '', false],
            [__('Status code'), __('What it means'), true],
        ];

        $meaning = [
            AttendanceStatus::PRESENT => __('Present: the person came to school.'),
            AttendanceStatus::ABSENT => __('Absent: the person did not come.'),
            AttendanceStatus::LATE => __('Late: the person came late. It counts as a day present.'),
            AttendanceStatus::HALF_DAY => __('Half day: the person was there for half the day. It counts as half a day.'),
            AttendanceStatus::LEAVE => __('Leave: the person was on leave.'),
            AttendanceStatus::ON_DUTY => __('On duty: the person was away on school work, like exam duty or a training. It counts as a day present.'),
        ];

        foreach (AttendanceStatus::forStaff() as $code) {
            $lines[] = [$code, $meaning[$code] ?? AttendanceStatus::label($code), false];
        }

        return [
            ...$lines,
            ['', '', false],
            [__('Good to know'), '', true],
            ['1', __('Type on the "Staff Attendance" sheet only. Do not change its first row (the headings).'), false],
            ['2', __('One row is one staff member on one day. For 20 staff and 5 days, type 100 rows.'), false],
            ['3', __('The SAMPLE rows already on the sheet (SAMPLE-1 to SAMPLE-4) are only examples. Their codes belong to nobody, so they are never imported. Delete them and type your own staff from the "Staff list" sheet.'), false],
            ['4', __('Type a person only once for a day. A second row for the same person and day is left out.'), false],
            ['5', __('A day already marked in the ERP is left out, unless you tick "Replace days already marked" before you press Check.'), false],
            ['6', __('Upload the file on Staff attendance -> Import from Excel. Press Check first: it shows which rows will come in and which will not, and why. Nothing is saved until you press Import.'), false],
        ];
    }
}

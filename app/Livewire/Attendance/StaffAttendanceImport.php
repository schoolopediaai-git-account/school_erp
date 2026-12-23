<?php

namespace App\Livewire\Attendance;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\ImportsASheet;
use App\Livewire\Concerns\ImportsInParts;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Concerns\ReportsProgress;
use App\Models\AcademicSession;
use App\Services\StaffAttendanceImportService;
use App\Support\Attendance\AttendanceStatus;
use App\Support\Context\SchoolContext;
use App\Support\Imports\NotImported;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Staff attendance -> Import from Excel (owner, 2026-11-09).
 *
 * Download the sample file, fill the "Staff Attendance" sheet (one row a
 * person a day), upload it, Check (a dry run: nothing is written), read what
 * comes in and every row left out with why, then Import behind the app's own
 * confirm. Synchronous - a school's staff for a month is a few thousand rows.
 *
 * Thin (ADR-002): reading, checking and writing are
 * StaffAttendanceImportService's, which writes through AttendanceService.
 * The page decides one thing: whether a day already marked is replaced.
 * Changing that tick after a Check checks the file again, so what is
 * imported is always what was last shown.
 *
 * Marking is the staff register's Edit (attendance.staff.mark:edit), as on
 * the register itself.
 */
class StaffAttendanceImport extends Component
{
    use ImportsASheet, ImportsInParts, InteractsWithToasts, ReportsProgress, WithFileUploads;

    public const ABILITY = 'attendance.staff.mark:edit';

    /** Where the checked file and the reports are kept, under storage/app. */
    private const DIR = 'imports/staff-attendance';

    /** How many rows left out the screen lists; the report has them all. */
    private const LISTED = 200;

    public bool $replace = false;

    /** The checked file, kept for Import (relative to storage/app). */
    #[Locked]
    public ?string $stored = null;

    #[Locked]
    public string $fileName = '';

    /** @var array{rows_in: int, rows_out: int, new: int, replaced: int, staff: int, days: int}|null */
    #[Locked]
    public ?array $totals = null;

    /** @var list<array{row: int, code: ?string, name: ?string, date: ?string, reason: string}> */
    #[Locked]
    public array $rejected = [];

    /** The report workbook of the last check or import (relative to storage/app). */
    #[Locked]
    public ?string $report = null;

    /** The "not imported" workbook of the rows left out (NotImported's id), or null with none. */
    #[Locked]
    public ?string $notImported = null;

    /** True once imported: the result is the import's, not the check's. */
    #[Locked]
    public bool $done = false;

    public bool $confirmingImport = false;

    public function mount(): void
    {
        abort_unless(self::allowed(), 403);
    }

    /** Upload and check: a dry run, nothing written. */
    public function check(StaffAttendanceImportService $import): void
    {
        abort_unless(self::allowed(), 403);

        if (! $this->open()) {
            return;
        }

        $this->validateFile();

        $extension = strtolower($this->file->getClientOriginalExtension() ?: 'xlsx') === 'csv' ? 'csv' : 'xlsx';
        $this->stored = self::DIR.'/'.now()->format('Y-m-d-His').'-'.Str::random(8).'.'.$extension;
        $this->ensureDir();
        copy($this->file->getRealPath(), storage_path('app/'.$this->stored));
        $this->fileName = (string) $this->file->getClientOriginalName();
        $this->reset('file');

        $this->run($import);
    }

    /** The tick changed after a Check: check the same file again with it. */
    public function updatedReplace(): void
    {
        if ($this->stored !== null && ! $this->done && $this->open()) {
            $this->run(app(StaffAttendanceImportService::class));
        }
    }

    public function askImport(): void
    {
        $this->confirmingImport = $this->totals !== null && ! $this->done && $this->totals['rows_in'] > 0;
    }

    /**
     * The checked file, for real - in parts (owner, 2026-11-14): this
     * request reads the file, then the page asks importNext() for the rows
     * 200 at a time, each part checked and saved in its own short request.
     */
    public function import(StaffAttendanceImportService $import): void
    {
        $this->confirmingImport = false;
        abort_unless(self::allowed(), 403);

        if ($this->stored === null || $this->done || $this->running !== null || ! $this->open()) {
            return;
        }

        @set_time_limit(0);
        $this->progressSteps(self::importSteps());

        try {
            $sheet = $import->read(storage_path('app/'.$this->stored), $this->progressReporter(1));
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());
            $this->startOver();

            return;
        }

        // The read ends on its full count ("450 of 450 rows read"), then the saving starts.
        $this->progress(1, count($sheet['rows']), count($sheet['rows']));
        $this->progress(2, 0, count($sheet['rows']));
        $parts = $import->parts($sheet['rows']);
        $this->startParts(self::DIR, $parts, [
            'headings' => $sheet['headings'],
            'replace' => $this->replace,
            'result' => ['imported' => [], 'rejected' => []],
        ]);

        if ($parts === []) {
            $this->importNext($import, 0);
        }
    }

    /** The next part of the running import, asked for by the page; a part asked for twice is done once. */
    public function importNext(StaffAttendanceImportService $import, int $part): void
    {
        abort_unless(self::allowed(), 403);

        $run = $this->nextPart($part);

        if ($run === null) {
            return;
        }

        if (isset($run['lost'])) {
            $this->stopParts();
            $this->toastError(__('The import stopped part way. Upload the same file again and import it: the rows already brought in are not brought in twice.'));
            $this->startOver();

            return;
        }

        @set_time_limit(0);

        if ($run['rows'] !== []) {
            try {
                $result = $import->import(['headings' => $run['headings'], 'rows' => $run['rows']], true, auth()->user(), (bool) $run['replace'], null, false);
            } catch (DomainRefusal $e) {
                $this->toastError($e->getMessage());
                $this->stopParts();
                $this->finishRun($import, $run);

                return;
            }

            array_push($run['result']['imported'], ...$result['imported']);
            array_push($run['result']['rejected'], ...$result['rejected']);
        }

        if ($this->partDone($run)) {
            $this->finishRun($import, $run);
        }
    }

    /** Every part in (or the import stopped): one activity log line, the result and the report. */
    private function finishRun(StaffAttendanceImportService $import, array $run): void
    {
        $result = $run['result'];
        usort($result['imported'], fn (array $a, array $b) => $a['row'] <=> $b['row']);
        usort($result['rejected'], fn (array $a, array $b) => $a['row'] <=> $b['row']);

        if ($result['imported'] !== []) {
            $import->logImported(count($result['imported']), count(array_filter($result['imported'], fn (array $r) => $r['was'] !== null)));
        }

        $this->show($run['headings'], $result, true);
        $this->done = true;
        $this->toast(trans_choice('{0}Nothing was imported.|{1}1 row imported.|[2,*]:count rows imported.', $this->totals['rows_in'], ['count' => $this->totals['rows_in']]));
    }

    public function downloadReport(): ?BinaryFileResponse
    {
        abort_unless(self::allowed(), 403);

        if ($this->report === null || ! is_file(storage_path('app/'.$this->report))) {
            $this->toastError(__('The report is no longer there. Check the file again.'));

            return null;
        }

        return response()->download(storage_path('app/'.$this->report), ($this->done ? 'staff-attendance-imported-' : 'staff-attendance-check-').now()->format('Y-m-d').'.xlsx');
    }

    /** The rows left out, to fix and upload again (NotImported). */
    public function downloadNotImported(): ?BinaryFileResponse
    {
        abort_unless(self::allowed(), 403);

        $download = NotImported::download($this->notImported, 'staff-attendance');

        if ($download === null) {
            $this->toastError(__('The list is no longer there. Check the file again.'));
        }

        return $download;
    }

    /** Back to the upload. */
    public function startOver(): void
    {
        $this->stopParts();
        $this->reset(['stored', 'fileName', 'totals', 'rejected', 'report', 'notImported', 'done', 'confirmingImport', 'file']);
        $this->resetErrorBag();
    }

    /** The register itself and its Edit: a page Edit without the page is not enough. */
    public static function allowed(): bool
    {
        return Gate::allows('attendance.staff.mark') && Gate::allows(self::ABILITY);
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $session = $this->session();

        return view('livewire.attendance.staff-attendance-import', [
            'session' => $session,
            'closed' => $session === null || $session->isClosed(),
            'codes' => array_map(fn (string $code) => ['code' => $code, 'label' => AttendanceStatus::label($code)], AttendanceStatus::forStaff()),
            'listed' => self::LISTED,
            'background' => $this->partsProgress(self::importSteps(), 2),
        ]);
    }

    /** Read the stored file and check it - a dry run, nothing written; the result goes on the page. */
    private function run(StaffAttendanceImportService $import): bool
    {
        @set_time_limit(0);

        $this->progressSteps(self::steps());

        try {
            $sheet = $import->read(storage_path('app/'.$this->stored), $this->progressReporter(1));
            // The read ends on its full count ("450 of 450 rows read"), then the check starts.
            $this->progress(1, count($sheet['rows']), count($sheet['rows']));
            $this->progress(2);
            $result = $import->import($sheet, false, auth()->user(), $this->replace, $this->progressReporter(['check' => 2]));
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());
            $this->startOver();

            return false;
        }

        $this->progress(3);
        $this->show($sheet['headings'], $result, false);
        $this->progressDone();

        return true;
    }

    /**
     * A check's or an import's result on the page, its report and the "not imported" workbook.
     *
     * @param  list<string>  $headings
     * @param  array{imported: list<array<string, mixed>>, rejected: list<array<string, mixed>>}  $result
     */
    private function show(array $headings, array $result, bool $commit): void
    {
        $this->totals = StaffAttendanceImportService::totals($result);
        $this->rejected = array_map(fn (array $r) => [
            'row' => (int) $r['row'],
            'code' => $r['code'],
            'name' => $r['name'],
            'date' => $r['date'],
            'reason' => (string) $r['reason'],
        ], array_slice($result['rejected'], 0, self::LISTED));

        $this->ensureDir();
        $this->report = self::DIR.'/report-'.($commit ? 'imported-' : 'check-').now()->format('Y-m-d-His').'-'.Str::random(6).'.xlsx';
        StaffAttendanceImportService::report(storage_path('app/'.$this->report), $headings, $result);
        $this->notImported = $result['rejected'] === [] ? null : StaffAttendanceImportService::notImported($headings, $result);
    }

    /**
     * The steps the busy cover shows for Check: read, check, the report.
     *
     * @return list<array{label: string, unit?: string, weight?: int}>
     */
    private static function steps(): array
    {
        return [
            ['label' => __('Reading the file'), 'unit' => __('rows read'), 'weight' => 2],
            ['label' => __('Checking the rows'), 'unit' => __('rows'), 'weight' => 2],
            ['label' => __('Making the report'), 'weight' => 1],
        ];
    }

    /**
     * The steps of Import: the file read in its own request, then the rows
     * checked and saved 200 at a time, then the report.
     *
     * @return list<array{label: string, unit?: string, weight?: int}>
     */
    private static function importSteps(): array
    {
        return [
            ['label' => __('Reading the file'), 'unit' => __('rows read'), 'weight' => 2],
            ['label' => __('Saving the attendance'), 'unit' => __('rows'), 'weight' => 8],
            ['label' => __('Making the report'), 'weight' => 1],
        ];
    }

    private function ensureDir(): void
    {
        $dir = storage_path('app/'.self::DIR);

        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
    }

    private function open(): bool
    {
        $session = $this->session();

        if ($session === null || $session->isClosed()) {
            $this->toastError(__('This session is closed, so its attendance cannot be changed.'));

            return false;
        }

        return true;
    }

    private function session(): ?AcademicSession
    {
        return app(SchoolContext::class)->session();
    }
}

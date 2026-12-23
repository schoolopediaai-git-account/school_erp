<?php

namespace App\Livewire\Attendance;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\ImportsASheet;
use App\Livewire\Concerns\ImportsInParts;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Concerns\ReportsProgress;
use App\Models\AcademicSession;
use App\Services\StudentAttendanceImportService;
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
 * Student attendance -> Import from Excel (owner, 2026-11-09).
 *
 * Download the sample, fill the "Student Attendance" sheet (one row per
 * student per day), upload it, Check (nothing is written: what will come in
 * and every row left out with why), then Import behind the app's own confirm.
 *
 * Thin (ADR-002): reading, checking and writing are
 * StudentAttendanceImportService's. The page holds the one choice - whether
 * days already marked are replaced - and keeps the checked file under
 * storage/app/imports/student-attendance/ so what is imported is the file
 * that was checked.
 */
class StudentAttendanceImport extends Component
{
    use ImportsASheet, ImportsInParts, InteractsWithToasts, ReportsProgress, WithFileUploads;

    private const DIR = 'imports/student-attendance';

    /** How many rows left out the screen lists; the download has them all. */
    private const LISTED = 200;

    public bool $replace = false;

    #[Locked]
    public ?string $stored = null;

    #[Locked]
    public string $fileName = '';

    /** @var array{rows_in: int, rows_out: int, new: int, replaced: int, students: int, days: int}|null */
    #[Locked]
    public ?array $totals = null;

    /** @var list<array{row: int, admission_no: ?string, name: ?string, rte: bool, date: ?string, reason: string}> */
    #[Locked]
    public array $rejected = [];

    /** The "not imported" workbook of the rows left out (NotImported's id), or null with none. */
    #[Locked]
    public ?string $report = null;

    #[Locked]
    public bool $done = false;

    /** Whether the check was run with Replace on - Import uses the same. */
    #[Locked]
    public bool $checkedReplace = false;

    public bool $confirmingImport = false;

    public function mount(): void
    {
        abort_unless(Gate::allows('attendance.mark'), 403);
    }

    /** Upload and check: a dry run, nothing written. */
    public function check(StudentAttendanceImportService $import): void
    {
        abort_unless(Gate::allows('attendance.mark'), 403);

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

    /** The tick changed after a check: check again, so the counts are the import's. */
    public function updatedReplace(StudentAttendanceImportService $import): void
    {
        if ($this->stored !== null && ! $this->done && $this->totals !== null) {
            $this->run($import);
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
    #[Can('attendance.mark:edit')]
    public function import(StudentAttendanceImportService $import): void
    {
        $this->confirmingImport = false;
        abort_unless(Gate::allows('attendance.mark'), 403);

        if ($this->stored === null || $this->done || $this->running !== null || ! $this->open()) {
            return;
        }

        @set_time_limit(0);
        $this->progressSteps(self::importSteps());

        try {
            $sheet = $import->read(storage_path('app/'.$this->stored), StudentAttendanceImportService::SHEET, $this->progressReporter(1));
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
    #[Can('attendance.mark:edit')]
    public function importNext(StudentAttendanceImportService $import, int $part): void
    {
        abort_unless(Gate::allows('attendance.mark'), 403);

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
    private function finishRun(StudentAttendanceImportService $import, array $run): void
    {
        $result = $run['result'];
        usort($result['imported'], fn (array $a, array $b) => $a['row'] <=> $b['row']);
        usort($result['rejected'], fn (array $a, array $b) => $a['row'] <=> $b['row']);

        if ($result['imported'] !== []) {
            $import->logImported(count($result['imported']), count(array_filter($result['imported'], fn (array $r) => (bool) $r['replaced'])));
        }

        $this->checkedReplace = (bool) $run['replace'];
        $this->show($run['headings'], $result);
        $this->done = true;
        $this->toast(trans_choice('{0}Nothing was imported.|{1}1 row imported.|[2,*]:count rows imported.', $this->totals['rows_in'] ?? 0, ['count' => $this->totals['rows_in'] ?? 0]));
    }

    public function downloadReport(): ?BinaryFileResponse
    {
        abort_unless(Gate::allows('attendance.mark'), 403);

        $download = NotImported::download($this->report, 'student-attendance');

        if ($download === null) {
            $this->toastError(__('The list is no longer there. Check the file again.'));
        }

        return $download;
    }

    /** Back to the upload. */
    public function startOver(): void
    {
        $this->stopParts();
        $this->reset(['stored', 'fileName', 'totals', 'rejected', 'report', 'done', 'checkedReplace', 'confirmingImport', 'file']);
        $this->resetErrorBag();
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $session = $this->session();

        return view('livewire.attendance.student-attendance-import', [
            'session' => $session,
            'closed' => $session === null || $session->isClosed(),
            'canImport' => Gate::allows('attendance.mark:edit'),
            'codes' => array_map(fn (string $code) => ['code' => $code, 'label' => AttendanceStatus::label($code)], AttendanceStatus::forStudents()),
            'listed' => self::LISTED,
            'background' => $this->partsProgress(self::importSteps(), 2),
        ]);
    }

    /** Read the stored file and check it - a dry run, nothing written; the result goes on the page. */
    private function run(StudentAttendanceImportService $import): bool
    {
        @set_time_limit(0);

        $this->progressSteps(self::steps());

        try {
            $sheet = $import->read(storage_path('app/'.$this->stored), StudentAttendanceImportService::SHEET, $this->progressReporter(1));
            // The read ends on its full count ("450 of 450 rows read"), then the check starts.
            $this->progress(1, count($sheet['rows']), count($sheet['rows']));
            $this->progress(2);
            $result = $import->import($sheet, false, auth()->user(), $this->replace, $this->progressReporter(['check' => 2, 'save' => 3]));
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());
            $this->startOver();

            return false;
        }

        $this->checkedReplace = $this->replace;
        $this->progress(3);
        $this->show($sheet['headings'], $result);
        $this->progressDone();

        return true;
    }

    /**
     * A check's or an import's result on the page, and the "not imported" workbook.
     *
     * @param  list<string>  $headings
     * @param  array{imported: list<array<string, mixed>>, rejected: list<array<string, mixed>>}  $result
     */
    private function show(array $headings, array $result): void
    {
        $this->totals = StudentAttendanceImportService::totals($result);
        $this->rejected = array_map(fn (array $r) => [
            'row' => (int) $r['row'],
            'admission_no' => $r['admission_no'],
            'name' => $r['name'],
            'rte' => (bool) $r['rte'],
            'date' => $r['date'],
            'reason' => (string) $r['reason'],
        ], array_slice($result['rejected'], 0, self::LISTED));

        $this->report = $result['rejected'] === [] ? null : StudentAttendanceImportService::notImported($headings, $result);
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

    /**
     * The steps the busy cover shows for Check: read, check, the report.
     * Import's are importSteps().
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
            $this->toastError(__('This session is closed, so no attendance can be brought into it.'));

            return false;
        }

        return true;
    }

    private function session(): ?AcademicSession
    {
        return app(SchoolContext::class)->session();
    }
}

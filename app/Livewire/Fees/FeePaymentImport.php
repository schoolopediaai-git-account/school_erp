<?php

namespace App\Livewire\Fees;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\ImportsASheet;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Concerns\ReportsProgress;
use App\Models\AcademicSession;
use App\Models\FeePaymentImportRun;
use App\Services\FeePaymentImportRunService;
use App\Services\FeePaymentImportService;
use App\Services\FeePaymentTemplateService;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Imports\NotImported;
use App\Support\Progress\BackgroundProgress;
use App\Support\Queue\WebQueueRunner;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Import old fee payments (owner, 2026-11-06): the fees a school took before
 * this ERP, from its own Excel, as receipts.
 *
 * Download the workbook - made from Fee setup: this school's fees and
 * instalments, sample rows, its students - fill the "Fee Payments" sheet,
 * upload it, Check (a dry run: nothing is written, the previous-year dues it
 * would enter are taken back), read what comes in and what does not and why,
 * then Import behind the app's own confirm.
 *
 * Thin (ADR-002): matching and writing are FeePaymentImportService's - the
 * counter's own collect(), and the fine, concession and discount as the
 * counter writes them. The page decides only the options:
 *   - previous-year dues entered from "Previous Year Fee" rows and every
 *     row of an earlier session (2025-26), one line per student; unpaid
 *     dues smaller than the rows are raised (needs fees.previous_dues);
 *   - each student's transport fee entered from the "Transport Fee" rows,
 *     one line per student (TransportFeeService, as Collect fees -> Transport
 *     fees gives it); an unpaid one smaller than the rows is raised (needs
 *     fees.setup:add, as on Collect fees);
 *   - money above an instalment carried on to the next ones;
 *   - the school's automatic late fee: kept (only the sheet's fine is
 *     charged; the counter goes on charging late fees on what is still
 *     owed), or switched off (Fee setup -> Late fee: "No late fee", the rest
 *     of the rule kept) - turning it off needs fees.setup:edit.
 *
 * Check and Import show their steps on the busy cover as they go
 * (ReportsProgress): reading the file, previous-year dues, checking the
 * rows, writing the receipts, the report - with real counts.
 *
 * Import runs in parts (owner, 2026-11-14: the live host stopped one long
 * request at 612 of 3,623 receipts): Import reads the file and enters the
 * dues, then the page asks importNext() for about 200 rows at a time -
 * FeePaymentImportService::parts(), a receipt never split - with the cover
 * showing "1,200 of 4,481 rows" between them. The parts and their results
 * wait in a run-*.json beside the file.
 *
 * A sheet of more than 500 rows is imported in the background instead
 * (owner, 2026-11-18: FeePaymentImportRunService), 50 rows a part on the
 * `imports` queue, so it goes on with the browser minimised or closed. The
 * page then shows the run's card: where it is (polled, working the queue
 * itself), the report so far (an Excel made from the run's JSON when it is
 * downloaded), Stop, and Carry on for a run that stopped part way - from the
 * first part not yet in, never bringing a row in twice.
 *
 * The uploaded file is kept under storage/app/imports/fee-payments/ between
 * Check and Import, so what is imported is the file that was checked.
 */
class FeePaymentImport extends Component
{
    use ImportsASheet, InteractsWithToasts, ReportsProgress, WithFileUploads;

    public const LATE_FEE_KEEP = 'keep';

    public const LATE_FEE_OFF = 'off';

    /** Where the checked file and the reports are kept, under storage/app. */
    private const DIR = 'imports/fee-payments';

    /** How many rows left out the screen lists; the report has them all. */
    private const LISTED = 200;

    /** Seconds the page waits for one row's answer before it says the check stopped. */
    public const CHECK_WAIT_SECONDS = 90;

    public bool $addPreviousDues = true;

    public bool $addTransport = true;

    public bool $carryOver = false;

    /**
     * A corrected sheet brought in again: the sheet's students' earlier
     * imported receipts are deleted first and their rows come in afresh,
     * matched by admission number (owner, 2026-11-25). Off by default: the
     * "rows not imported" file holds only the rows that failed, and taking
     * it back with this on would delete the student's rows that came in.
     */
    public bool $replaceEarlier = false;

    /**
     * What Check found an import would delete first - students, receipts and
     * their total. Null before a check.
     *
     * @var array{students: int, receipts: int, amount: float, entries: int}|null
     */
    public ?array $replaced = null;

    public string $lateFee = self::LATE_FEE_KEEP;

    /** The checked file, kept for Import (relative to storage/app). */
    #[Locked]
    public ?string $stored = null;

    #[Locked]
    public string $fileName = '';

    /** check, then done: what the dry run or the import came to. */
    #[Locked]
    public ?array $totals = null;

    /** @var list<array{row: int, admission_no: ?string, name: ?string, amount: ?float, reason: string}> */
    #[Locked]
    public array $rejected = [];

    /** @var list<array{admission_no: string, name: string, amount: float, for_year: string}> */
    #[Locked]
    public array $dues = [];

    /** @var list<array{admission_no: string, name: string, amount: float}> */
    #[Locked]
    public array $transport = [];

    /** The report workbook of the last check or import (relative to storage/app). */
    #[Locked]
    public ?string $report = null;

    /** The "not imported" workbook of the rows left out (NotImported's id), or null with none. */
    #[Locked]
    public ?string $notImported = null;

    /** True once imported: the result is the import's, not the check's. */
    #[Locked]
    public bool $done = false;

    #[Locked]
    public ?string $lateFeeWas = null;

    public bool $confirmingImport = false;

    /** The background import shown on the page (FeePaymentImportRun), or null. */
    #[Locked]
    public ?int $runId = null;

    public bool $confirmingStop = false;

    /**
     * The import running in parts (relative to storage/app): the sheet's
     * parts and the results so far, kept in a file between the requests.
     * Null when no import is running.
     */
    #[Locked]
    public ?string $running = null;

    /** Whether the running import entered previous-year dues (a step of its cover). */
    #[Locked]
    public bool $runDues = false;

    /** Whether the running import entered transport fees (a step of its cover). */
    #[Locked]
    public bool $runTransport = false;

    #[Locked]
    public int $partsDone = 0;

    #[Locked]
    public int $partsTotal = 0;

    #[Locked]
    public int $rowsDone = 0;

    #[Locked]
    public int $rowsTotal = 0;

    /**
     * The Check going on, one row a request (owner, 2026-11-26: "single
     * single row karke hi karo, usse count vi pata chale ga konsa row pe
     * ruk raha hai"): the rows grouped by student and the results so far,
     * kept in a file (relative to storage/app) between the requests. Null
     * when no check is going on.
     */
    #[Locked]
    public ?string $checking = null;

    /** How many rows are checked: the page asks for the next by this number. */
    #[Locked]
    public int $checkDone = 0;

    #[Locked]
    public int $checkTotal = 0;

    /** The row being checked next, for the cover: "Row 5,111 · A-123". */
    #[Locked]
    public ?string $checkAt = null;

    /** Whether the check going on enters previous-year dues and transport fees (steps of its cover). */
    #[Locked]
    public bool $checkDues = false;

    #[Locked]
    public bool $checkTransport = false;

    /**
     * A check that stopped part way, and why (owner, 2026-11-26: "ruk jane
     * ka reason vi show karna ... pause mode me nehi rakhna hai"): the row
     * it stopped at, the reason, and how far it got. The page says so in
     * red instead of leaving the cover up.
     *
     * @var array{at: ?string, reason: string, done: int, total: int}|null
     */
    #[Locked]
    public ?array $checkStopped = null;

    public function mount(): void
    {
        abort_unless(Gate::allows('fees.import'), 403);

        $this->addPreviousDues = Gate::allows('fees.previous_dues');
        $this->addTransport = Gate::allows('fees.setup:add');
        $this->runId = app(FeePaymentImportRunService::class)->current()?->id;
    }

    /** Upload and check: a dry run, nothing written. */
    public function check(FeePaymentImportService $import): void
    {
        abort_unless(Gate::allows('fees.import'), 403);

        if (! $this->open()) {
            return;
        }

        $this->validateFile();
        $this->checkStopped = null;

        $extension = strtolower($this->file->getClientOriginalExtension() ?: 'xlsx') === 'csv' ? 'csv' : 'xlsx';
        $this->stored = self::DIR.'/'.now()->format('Y-m-d-His').'-'.Str::random(8).'.'.$extension;
        $this->ensureDir();
        copy($this->file->getRealPath(), storage_path('app/'.$this->stored));
        $this->fileName = (string) $this->file->getClientOriginalName();
        $this->reset('file');

        $this->run($import);
    }

    public function askImport(): void
    {
        $this->confirmingImport = $this->totals !== null && ! $this->done && $this->totals['rows_in'] > 0;
    }

    /**
     * The checked file, for real - in parts (owner, 2026-11-14): this
     * request reads the file and enters the previous-year dues, then the page
     * asks for the rows a part of about 200 at a time (importNext()), so no
     * request runs longer than the host allows.
     */
    public function import(FeePaymentImportService $import): void
    {
        $this->confirmingImport = false;
        abort_unless(Gate::allows('fees.import'), 403);

        if ($this->stored === null || $this->done || $this->running !== null || ! $this->open()) {
            return;
        }

        $this->lateFeeWas = null;

        if ($this->lateFee === self::LATE_FEE_OFF) {
            if (! Gate::allows('fees.setup:edit')) {
                $this->toastError(__('Turning the late fee off needs the Edit permission on Fee setup. Pick Keep it, or ask the admin.'));

                return;
            }

            $was = $import->turnLateFeeOff()['before'];
            $this->lateFeeWas = $was === null ? null : (string) $was['mode'];
        }

        @set_time_limit(0);

        $addDues = $this->addPreviousDues && Gate::allows('fees.previous_dues');
        $addTransport = $this->addTransport && Gate::allows('fees.setup:add');
        $steps = $this->steps($addDues, true, $addTransport);
        $this->progressSteps(array_values($steps));
        $at = array_flip(array_keys($steps));

        try {
            // The rows Check read (owner, 2026-11-25: a 5,436-row sheet read
            // again here kept the live request going past what the host allows).
            $sheet = $this->checkedRows()
                ?? $import->read(storage_path('app/'.$this->stored), FeePaymentTemplateService::SHEET, $this->progressReporter($at['read'] + 1));
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());
            $this->startOver();

            return;
        }

        // A big sheet: in the background, 50 rows at a time (owner, 2026-11-18).
        $runs = app(FeePaymentImportRunService::class);
        if ($runs->inBackground(count($sheet['rows']))) {
            $this->startInBackground($runs, $sheet, $addDues, $addTransport);

            return;
        }

        try {
            $dues = ['previous_dues' => [], 'refusals' => []];
            $transport = ['transport_fees' => [], 'refusals' => []];

            // Once for the whole sheet, before the dues and the parts (never per part).
            if ($this->replaceEarlier) {
                $import->clearEarlierImports($sheet['rows']);
            }

            if ($addDues) {
                $this->progress($at['dues'] + 1);
                $dues = $import->previousDues($sheet, auth()->user(), $this->progressReporter(['dues' => $at['dues'] + 1]));
            }

            if ($addTransport) {
                $this->progress($at['transport'] + 1);
                $transport = $import->transportFees($sheet, auth()->user(), $this->progressReporter(['transport' => $at['transport'] + 1]));
            }
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());
            $this->startOver();

            return;
        }

        $parts = FeePaymentImportService::parts($sheet['rows']);
        $this->progress($at['write'] + 1, 0, count($sheet['rows']));

        $this->ensureDir();
        $this->running = self::DIR.'/run-'.now()->format('Y-m-d-His').'-'.Str::random(8).'.json';
        $this->writeRun([
            'headings' => $sheet['headings'],
            'parts' => $parts,
            'carry' => $this->carryOver,
            'refusals' => $dues['refusals'],
            'transport_refusals' => $transport['refusals'],
            'result' => [
                'imported' => [], 'rejected' => [], 'receipts' => [],
                'previous_dues' => FeePaymentImportService::slim($dues)['previous_dues'],
                'transport_fees' => FeePaymentImportService::slim($transport)['transport_fees'],
            ],
        ]);

        $this->runDues = $addDues;
        $this->runTransport = $addTransport;
        $this->partsDone = 0;
        $this->partsTotal = count($parts);
        $this->rowsDone = 0;
        $this->rowsTotal = count($sheet['rows']);

        // Nothing to import: straight to the report.
        if ($parts === []) {
            $this->importNext($import, 0);
        }
    }

    /**
     * The next part of the running import - asked for by the page itself,
     * one part after another. $part is the part the page asks for: a part
     * asked for twice is done once.
     */
    public function importNext(FeePaymentImportService $import, int $part): void
    {
        abort_unless(Gate::allows('fees.import'), 403);

        if ($this->running === null || $part !== $this->partsDone) {
            return;
        }

        @set_time_limit(0);
        $run = $this->readRun();

        if ($run === null) {
            $this->toastError(__('The import stopped part way. Upload the same file again and import it: the rows already brought in are not brought in twice.'));
            $this->startOver();

            return;
        }

        $rows = $run['parts'][$part] ?? null;

        if ($rows !== null) {
            try {
                $result = $import->import(['headings' => $run['headings'], 'rows' => $rows], true, auth()->user(), false, false, (bool) $run['carry'], null, (array) $run['refusals'], false, (array) ($run['transport_refusals'] ?? []));
            } catch (DomainRefusal $e) {
                $this->toastError($e->getMessage());
                $this->finishRun($run);

                return;
            }

            $slim = FeePaymentImportService::slim($result);

            foreach (['imported', 'rejected', 'receipts'] as $key) {
                array_push($run['result'][$key], ...$slim[$key]);
            }

            $this->partsDone++;
            $this->rowsDone += count($rows);
        }

        if ($this->partsDone < $this->partsTotal) {
            $this->writeRun($run);

            return;
        }

        $this->finishRun($run);
    }

    // ------------------------------------------------- the background import

    /** The poll while a background import runs: it works the queue itself for a few seconds. */
    public function pollRun(WebQueueRunner $runner): void
    {
        abort_unless(Gate::allows('fees.import'), 403);

        $runner->drain(8);
    }

    public function askStop(): void
    {
        $this->confirmingStop = $this->backgroundRun()?->isWaiting() ?? false;
    }

    /** Stop the background import: what is in stays in; Carry on picks it up again. */
    public function stopRun(FeePaymentImportRunService $runs): void
    {
        $this->confirmingStop = false;
        abort_unless(Gate::allows('fees.import'), 403);

        $run = $this->backgroundRun();
        if ($run !== null && $run->isWaiting()) {
            $runs->stop($run);
            $this->toast(__('Import stopped. Rows already imported stay in. Press Carry on to go on from where it stopped.'));
        }
    }

    /** Carry on a background import that stopped part way, from the first part not yet in. */
    public function resumeRun(FeePaymentImportRunService $runs): void
    {
        abort_unless(Gate::allows('fees.import'), 403);

        $run = $this->backgroundRun();
        if ($run === null) {
            return;
        }

        try {
            $runs->resume($run);
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toast(__('Import carried on from row :row. Rows already imported are not brought in again.', ['row' => number_format((int) $run->fresh()->done_rows + 1)]));
    }

    /** Close a finished background import's card, back to the upload. */
    public function closeRun(FeePaymentImportRunService $runs): void
    {
        $run = $this->backgroundRun();

        if ($run !== null && ! $run->isWaiting()) {
            $runs->seen($run);
        }

        $this->runId = null;
        $this->startOver();
    }

    /** The report so far (or all of it once done), made into an Excel now from the run's JSON. */
    public function downloadRunReport(FeePaymentImportRunService $runs): ?BinaryFileResponse
    {
        abort_unless(Gate::allows('fees.import'), 403);

        $run = $this->backgroundRun();
        $path = $run === null ? null : $runs->reportFile($run);

        if ($path === null) {
            $this->toastError(__('The report is no longer there.'));

            return null;
        }

        return response()->download($path, ($run->isWaiting() ? 'fee-payments-so-far-' : 'fee-payments-imported-').now()->format('Y-m-d').'.xlsx')->deleteFileAfterSend();
    }

    /** The rows the background import left out so far, to fix and upload again. */
    public function downloadRunNotImported(FeePaymentImportRunService $runs): ?BinaryFileResponse
    {
        abort_unless(Gate::allows('fees.import'), 403);

        $run = $this->backgroundRun();
        $id = $run === null ? null : $runs->notImported($run);
        $download = $id === null ? null : NotImported::download($id, 'fee-payments');

        if ($download === null) {
            $this->toastError(__('No rows are left out so far.'));
        }

        return $download;
    }

    /**
     * Hand a big sheet to the background: the file stays where Check kept
     * it, the run's JSON holds the parts, and the page shows the run's card.
     *
     * @param  array{headings: list<string>, rows: list<array<string, mixed>>}  $sheet
     */
    private function startInBackground(FeePaymentImportRunService $runs, array $sheet, bool $addDues, bool $addTransport): void
    {
        try {
            $run = $runs->start($sheet, (string) $this->stored, $this->fileName, auth()->user(), $this->session(), [
                'carry' => $this->carryOver,
                'replace' => $this->replaceEarlier,
                'add_dues' => $addDues,
                'add_transport' => $addTransport,
            ]);
        } catch (DomainRefusal $e) {
            $this->progressDone();
            $this->toastError($e->getMessage());

            return;
        }

        $this->progressDone();
        $this->reset(['stored', 'totals', 'rejected', 'dues', 'transport', 'report', 'notImported', 'done', 'confirmingImport', 'file']);
        $this->runId = $run->id;
        $this->toast(__('The import goes on in the background, :count rows at a time. You can minimise or close this page.', ['count' => FeePaymentImportRunService::PART_ROWS]));
    }

    private function backgroundRun(): ?FeePaymentImportRun
    {
        return $this->runId === null ? null : FeePaymentImportRun::query()->find($this->runId);
    }

    public function downloadReport(): ?BinaryFileResponse
    {
        abort_unless(Gate::allows('fees.import'), 403);

        if ($this->report === null || ! is_file(storage_path('app/'.$this->report))) {
            $this->toastError(__('The report is no longer there. Check the file again.'));

            return null;
        }

        return response()->download(storage_path('app/'.$this->report), ($this->done ? 'fee-payments-imported-' : 'fee-payments-check-').now()->format('Y-m-d').'.xlsx');
    }

    /** The rows left out, to fix and upload again (NotImported). */
    public function downloadNotImported(): ?BinaryFileResponse
    {
        abort_unless(Gate::allows('fees.import'), 403);

        $download = NotImported::download($this->notImported, 'fee-payments');

        if ($download === null) {
            $this->toastError(__('The list is no longer there. Check the file again.'));
        }

        return $download;
    }

    /** Back to the upload. */
    public function startOver(): void
    {
        $this->dropRun();
        $this->dropCheck();
        $this->reset(['stored', 'fileName', 'totals', 'rejected', 'dues', 'transport', 'report', 'notImported', 'done', 'lateFeeWas', 'confirmingImport', 'file', 'replaced', 'running', 'runDues', 'runTransport', 'partsDone', 'partsTotal', 'rowsDone', 'rowsTotal', 'checking', 'checkDone', 'checkTotal', 'checkAt', 'checkDues', 'checkTransport', 'checkStopped']);
        $this->resetErrorBag();
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $session = $this->session();
        $run = $this->backgroundRun();

        return view('livewire.fees.fee-payment-import', [
            'session' => $session,
            'run' => $run,
            'runView' => $run === null ? null : app(FeePaymentImportRunService::class)->view($run),
            'backgroundAbove' => FeePaymentImportRunService::BACKGROUND_ABOVE,
            'closed' => $session === null || $session->isClosed(),
            'canDues' => Gate::allows('fees.previous_dues'),
            'canTransport' => Gate::allows('fees.setup:add'),
            'canLateFeeOff' => Gate::allows('fees.setup:edit'),
            'types' => $session === null ? [] : app(FeePaymentTemplateService::class)->types($session),
            'listed' => self::LISTED,
            'background' => $this->runningProgress(),
        ]);
    }

    /**
     * The cover while the import runs in parts: the file read and the dues
     * entered (ticked), "1,200 of 4,481 rows" written, and the bar.
     *
     * @return array<string, mixed>|null
     */
    private function runningProgress(): ?array
    {
        // A check going on: the file read, the rows counted one by one, and
        // the row being checked now named.
        if ($this->checking !== null) {
            $steps = $this->steps($this->checkDues, false, $this->checkTransport);

            return BackgroundProgress::at(array_values($steps), array_search('match', array_keys($steps), true) + 1, $this->checkDone, $this->checkTotal, $this->checkAt === null ? null : __('Checking :row', ['row' => $this->checkAt]));
        }

        if ($this->running === null) {
            return null;
        }

        $steps = $this->steps($this->runDues, true, $this->runTransport);

        return BackgroundProgress::at(array_values($steps), array_search('write', array_keys($steps), true) + 1, $this->rowsDone, $this->rowsTotal);
    }

    /**
     * Read the stored file and start checking it - a dry run, nothing
     * written. The rows are checked one a request (checkNext(), which the
     * page asks for), so the count on the cover moves row by row and a row
     * that stops the check is plain to see; the live host cuts a request
     * at 30 seconds, and a 5,436-row sheet checked in one stopped at 86%.
     */
    private function run(FeePaymentImportService $import): bool
    {
        @set_time_limit(0);

        $addDues = $this->addPreviousDues && Gate::allows('fees.previous_dues');
        $addTransport = $this->addTransport && Gate::allows('fees.setup:add');
        $steps = $this->steps($addDues, false, $addTransport);
        $this->progressSteps(array_values($steps));
        $at = array_flip(array_keys($steps));

        try {
            $sheet = $import->read(storage_path('app/'.$this->stored), FeePaymentTemplateService::SHEET, $this->progressReporter($at['read'] + 1));
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());
            $this->startOver();

            return false;
        }

        $this->keepRows($sheet);
        $this->ensureDir();
        $this->checking = self::DIR.'/check-'.now()->format('Y-m-d-His').'-'.Str::random(8).'.json';
        $this->writeCheck([
            'headings' => $sheet['headings'],
            'students' => FeePaymentImportService::byStudent($sheet['rows']),
            'student' => 0,
            'row' => 0,
            'dues' => $addDues,
            'transport' => $addTransport,
            'carry' => $this->carryOver,
            'replace' => $this->replaceEarlier,
            'result' => ['imported' => [], 'rejected' => [], 'receipts' => [], 'previous_dues' => [], 'transport_fees' => []],
            'replaced' => ['students' => 0, 'receipts' => 0, 'amount' => 0.0, 'entries' => 0],
        ]);
        $this->checkDone = 0;
        $this->checkTotal = count($sheet['rows']);
        $this->checkDues = $addDues;
        $this->checkTransport = $addTransport;

        if ($this->checkTotal === 0) {
            return $this->checkNextRow($import, true);
        }

        $this->checkAt = $this->rowName($sheet['rows'][0] ?? null);
        $this->progress($at['match'] + 1, 0, $this->checkTotal);

        return false;
    }

    /** The next row of a check going on; the page asks for it while the cover shows. */
    public function checkNext(FeePaymentImportService $import, int $done): void
    {
        abort_unless(Gate::allows('fees.import'), 403);

        if ($this->checking === null || $done !== $this->checkDone) {
            return;
        }

        @set_time_limit(0);
        $this->checkNextRow($import);
    }

    /**
     * Check one row. A row is matched against what the student's earlier
     * rows have already taken, so this is a dry run of the student's rows
     * up to it (their dues and transport fees entered and taken back with
     * them); at the student's last row that run is the student's whole
     * result, and it goes into the check's. True when the check is over
     * and its result is on the page.
     */
    private function checkNextRow(FeePaymentImportService $import, bool $streaming = false): bool
    {
        $check = $this->readCheck();

        if ($check === null) {
            $this->toastError(__('The check stopped part way. Upload the file again.'));
            $this->startOver();

            return false;
        }

        $students = $check['students'];

        if ($check['student'] < count($students)) {
            $rows = $students[$check['student']];
            $last = $check['row'] >= count($rows) - 1;

            try {
                $result = $import->import(
                    ['headings' => $check['headings'], 'rows' => array_slice($rows, 0, $check['row'] + 1)],
                    false,
                    auth()->user(),
                    false,
                    (bool) $check['dues'],
                    (bool) $check['carry'],
                    addTransport: (bool) $check['transport'],
                    replace: (bool) $check['replace'],
                );
            } catch (DomainRefusal $e) {
                $this->stopCheck($e->getMessage());

                return false;
            } catch (Throwable $e) {
                report($e);
                $this->stopCheck(__('The ERP could not check this row: :error', ['error' => Str::limit($e->getMessage(), 300)]));

                return false;
            }

            if ($last) {
                $slim = FeePaymentImportService::slim($result);

                foreach (['imported', 'rejected', 'receipts', 'previous_dues', 'transport_fees'] as $key) {
                    array_push($check['result'][$key], ...$slim[$key]);
                }

                foreach (['students', 'receipts', 'amount', 'entries'] as $key) {
                    $check['replaced'][$key] += $result['replaced'][$key] ?? 0;
                }

                $check['student']++;
                $check['row'] = 0;
            } else {
                $check['row']++;
            }

            $this->checkDone++;
        }

        if ($check['student'] < count($students)) {
            $this->writeCheck($check);
            $this->checkAt = $this->rowName($students[$check['student']][$check['row']] ?? null);

            return false;
        }

        $result = $check['result'];
        usort($result['imported'], fn (array $a, array $b) => $a['row'] <=> $b['row']);
        usort($result['rejected'], fn (array $a, array $b) => $a['row'] <=> $b['row']);
        $result['replaced'] = $check['replaced'];

        if ($streaming) {
            $steps = array_keys($this->steps($this->checkDues, false, $this->checkTransport));
            $this->progress(array_search('report', $steps, true) + 1);
        }

        $this->show($check['headings'], $result, false);
        $this->dropCheck();
        $this->reset(['checking', 'checkDone', 'checkTotal', 'checkAt', 'checkDues', 'checkTransport']);

        if ($streaming) {
            $this->progressDone();
        }

        return true;
    }

    /**
     * The page's word that the last row it asked for never came back: the
     * host cut the request off (its 30-second limit, or memory), or the
     * server did not answer at all. The check stops with that reason.
     */
    public function checkStopped(int $done, string $why = 'error'): void
    {
        abort_unless(Gate::allows('fees.import'), 403);

        if ($this->checking === null || $done !== $this->checkDone) {
            return;
        }

        $this->stopCheck($why === 'timeout'
            ? __('The server did not answer for :seconds seconds while checking this row.', ['seconds' => self::CHECK_WAIT_SECONDS])
            : __('The server stopped while checking this row: it took longer than the host allows, or ran out of memory.'));
    }

    /** Stop the check going on, keeping where and why for the page. */
    private function stopCheck(string $reason): void
    {
        $this->checkStopped = [
            'at' => $this->checkAt,
            'reason' => $reason,
            'done' => $this->checkDone,
            'total' => $this->checkTotal,
        ];
        $this->dropCheck();
        $this->reset(['checking', 'checkDone', 'checkTotal', 'checkAt', 'checkDues', 'checkTransport']);
        $this->toastError(__('The check stopped. The reason is on the page.'));
    }

    /**
     * "Row 5,111 · A-123", for the cover.
     *
     * @param  array<string, mixed>|null  $row
     */
    private function rowName(?array $row): ?string
    {
        if ($row === null) {
            return null;
        }

        $no = trim((string) ($row['admission_no'] ?? ''));

        return $no === ''
            ? __('Row :row', ['row' => number_format((int) $row['row'])])
            : __('Row :row · :admission', ['row' => number_format((int) $row['row']), 'admission' => $no]);
    }

    /** @param  array<string, mixed>  $check */
    private function writeCheck(array $check): void
    {
        file_put_contents(storage_path('app/'.$this->checking), json_encode($check, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** @return array<string, mixed>|null */
    private function readCheck(): ?array
    {
        $path = $this->checking === null ? null : storage_path('app/'.$this->checking);
        $check = $path !== null && is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($check) ? $check : null;
    }

    private function dropCheck(): void
    {
        if ($this->checking !== null && is_file(storage_path('app/'.$this->checking))) {
            @unlink(storage_path('app/'.$this->checking));
        }
    }

    /** The parts are all in: what came in and what did not, and the report. */
    private function finishRun(array $run): void
    {
        $result = $run['result'];
        usort($result['imported'], fn (array $a, array $b) => $a['row'] <=> $b['row']);
        usort($result['rejected'], fn (array $a, array $b) => $a['row'] <=> $b['row']);

        $this->show($run['headings'], $result, true);
        $this->dropRun();
        $this->reset(['running', 'partsDone', 'partsTotal', 'rowsDone', 'rowsTotal']);
        $this->done = true;
        $this->toast(trans_choice('{0}Nothing was imported.|{1}1 row imported.|[2,*]:count rows imported.', $this->totals['rows_in'], ['count' => $this->totals['rows_in']]));
    }

    /**
     * A check's or an import's result on the page, and its report workbook.
     *
     * @param  list<string>  $headings
     * @param  array<string, mixed>  $result
     */
    private function show(array $headings, array $result, bool $commit): void
    {
        $this->totals = FeePaymentImportService::totals($result);
        if (! $commit) {
            $this->replaced = $result['replaced'] ?? null;
        }
        $this->rejected = array_map(fn (array $r) => [
            'row' => (int) $r['row'],
            'admission_no' => $r['admission_no'],
            'name' => $r['name'],
            'amount' => $r['amount'],
            'reason' => (string) $r['reason'],
        ], array_slice($result['rejected'], 0, self::LISTED));
        $this->dues = array_map(fn (array $d) => [
            'admission_no' => (string) $d['admission_no'],
            'name' => (string) $d['name'],
            'amount' => (float) $d['amount'],
            'for_year' => (string) $d['for_year'],
        ], $result['previous_dues']);
        $this->transport = array_map(fn (array $t) => [
            'admission_no' => (string) $t['admission_no'],
            'name' => (string) $t['name'],
            'amount' => (float) $t['amount'],
        ], $result['transport_fees'] ?? []);

        $this->ensureDir();
        $this->report = self::DIR.'/report-'.($commit ? 'imported-' : 'check-').now()->format('Y-m-d-His').'-'.Str::random(6).'.xlsx';
        FeePaymentImportService::report(storage_path('app/'.$this->report), $headings, $result);
        $this->notImported = $result['rejected'] === [] ? null : FeePaymentImportService::notImported($headings, $result);
    }

    /**
     * The checked file's rows, kept beside it for Import - so Import does not
     * read the Excel a second time.
     *
     * @param  array{headings: list<string>, rows: list<array<string, mixed>>}  $sheet
     */
    private function keepRows(array $sheet): void
    {
        if ($this->stored === null) {
            return;
        }

        file_put_contents(storage_path('app/'.$this->stored.'.rows.json'), json_encode($sheet, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** @return array{headings: list<string>, rows: list<array<string, mixed>>}|null */
    private function checkedRows(): ?array
    {
        $path = $this->stored === null ? null : storage_path('app/'.$this->stored.'.rows.json');
        $sheet = $path !== null && is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($sheet) && isset($sheet['headings'], $sheet['rows']) ? $sheet : null;
    }

    /** @param  array<string, mixed>  $run */
    private function writeRun(array $run): void
    {
        file_put_contents(storage_path('app/'.$this->running), json_encode($run, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** @return array<string, mixed>|null */
    private function readRun(): ?array
    {
        $path = storage_path('app/'.$this->running);
        $run = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($run) ? $run : null;
    }

    private function dropRun(): void
    {
        if ($this->running !== null && is_file(storage_path('app/'.$this->running))) {
            @unlink(storage_path('app/'.$this->running));
        }
    }

    /**
     * The steps the busy cover shows for a check or an import, keyed by the
     * service's phase ("dues", "match", "write") where it has one.
     *
     * @return array<string, array{label: string, unit?: string, weight: int}>
     */
    private function steps(bool $addDues, bool $commit, bool $addTransport = false): array
    {
        return array_filter([
            'read' => ['label' => __('Reading the file'), 'unit' => __('rows read'), 'weight' => 2],
            'dues' => $addDues ? ['label' => __('Adding previous year dues'), 'unit' => __('students'), 'weight' => 2] : null,
            'transport' => $addTransport ? ['label' => __('Adding transport fees'), 'unit' => __('students'), 'weight' => 1] : null,
            // An import checks each part's rows as it writes them (importNext()).
            'match' => $commit ? null : ['label' => __('Checking the rows'), 'unit' => __('rows'), 'weight' => 3],
            'write' => $commit ? ['label' => __('Writing the receipts'), 'unit' => __('rows'), 'weight' => 10] : null,
            'report' => ['label' => __('Making the report'), 'weight' => 1],
        ]);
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
            $this->toastError(__('This session is closed, so no fees can be brought into it.'));

            return false;
        }

        return true;
    }

    private function session(): ?AcademicSession
    {
        return app(SchoolContext::class)->session();
    }

    /** "₹1,234" for the page. */
    public static function rupees(float $amount): string
    {
        return Money::rupees($amount, abs($amount - round($amount)) > 0.004);
    }
}

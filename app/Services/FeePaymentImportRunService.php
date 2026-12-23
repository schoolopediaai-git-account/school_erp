<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Jobs\ImportFeePaymentsInBackground;
use App\Models\AcademicSession;
use App\Models\FeePaymentImportRun;
use App\Models\User;
use App\Services\Imports\SheetImporter as SheetImports;
use App\Support\Context\SchoolContext;
use App\Support\Progress\BackgroundProgress;
use App\Support\Queue\WebQueueRunner;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A big fee payments sheet imported in the background (owner, 2026-11-18):
 * more than BACKGROUND_ABOVE rows go in parts of PART_ROWS on the `imports`
 * queue (ImportFeePaymentsInBackground), so the import goes on with the
 * browser minimised or closed. The school's host has no SSH and no cron: the
 * queue moves after every web page anybody opens (DrainQueueAfterResponse),
 * from the import page's own poll, and from the /queue/tick link an online
 * cron service can open every minute (QueueTickController).
 *
 * The run's JSON file (storage/app/imports/fee-payments/background-*.json) holds the
 * sheet's parts, the options and the report so far - every part adds its rows
 * to it ("report vi banta rehega json file main"). The report and the "not
 * imported" sheet become Excel only when they are downloaded.
 *
 * Each part is one database transaction: a part the host cuts off part way
 * leaves nothing behind and is simply done again; a part done twice brings
 * nothing in twice (FeePaymentImportService::alreadyImported()).
 */
class FeePaymentImportRunService
{
    /** A sheet with more rows than this is imported in the background. */
    public const BACKGROUND_ABOVE = 500;

    /** Rows in one part (one queue job). A student's receipt is never split. */
    public const PART_ROWS = 50;

    /** Rows written in one step: a part (PART_ROWS) is written STEP_ROWS at a time. */
    public const STEP_ROWS = 10;

    /** Students in one setup step (earlier imports deleted, dues, transport fees). */
    public const SETUP_STUDENTS = 25;

    /** Under storage/app, beside the page's checked files. */
    public const DIR = 'imports/fee-payments';

    /** How many rows left out the page lists; the report has them all. */
    public const LISTED = 200;

    private bool $busy = false;

    public function __construct(
        private readonly FeePaymentImportService $import,
        private readonly SchoolContext $context,
    ) {}

    /** Whether the last step() found the run's lock taken. */
    public function wasBusy(): bool
    {
        return $this->busy;
    }

    public function inBackground(int $rows): bool
    {
        return $rows > self::BACKGROUND_ABOVE;
    }

    /**
     * Start importing a checked sheet in the background.
     *
     * @param  array{headings: list<string>, rows: list<array<string, mixed>>}  $sheet  from FeePaymentImportService::read()
     * @param  array{carry: bool, replace?: bool, add_dues: bool, add_transport: bool}  $options
     *
     * @throws DomainRefusal
     */
    public function start(array $sheet, string $stored, string $fileName, User $by, AcademicSession $session, array $options): FeePaymentImportRun
    {
        if ($this->running() !== null) {
            throw new DomainRefusal(__('Another fee payments import is still running. Wait for it to finish, or stop it, then import this file.'));
        }

        $parts = FeePaymentImportService::parts($sheet['rows'], self::PART_ROWS);
        $runFile = self::DIR.'/background-'.now()->format('Y-m-d-His').'-'.Str::random(8).'.json';

        $this->write($runFile, [
            'headings' => $sheet['headings'],
            'parts' => $parts,
            'options' => [
                'carry' => (bool) ($options['carry'] ?? false),
                'replace' => (bool) ($options['replace'] ?? false),
                'add_dues' => (bool) ($options['add_dues'] ?? false),
                'add_transport' => (bool) ($options['add_transport'] ?? false),
            ],
            'refusals' => [],
            'transport_refusals' => [],
            'result' => self::emptyResult(),
        ]);

        $run = FeePaymentImportRun::create([
            'school_id' => $session->school_id,
            'academic_session_id' => $session->id,
            'user_id' => $by->id,
            'original_name' => Str::limit($fileName, 195, ''),
            'path' => $stored,
            'run_file' => $runFile,
            'status' => FeePaymentImportRun::WAITING,
            'phase' => FeePaymentImportRun::PHASE_SETUP,
            'total_rows' => count($sheet['rows']),
            'total_parts' => count($parts),
        ]);

        // The ERP's own cron takes it from here, browser or not (SelfTick, on JobQueued).
        ImportFeePaymentsInBackground::dispatch($run->id)->onQueue(SheetImports::QUEUE)->onConnection(WebQueueRunner::connection());

        return $run->refresh();
    }

    /** The import still going for this school, if any. */
    public function running(): ?FeePaymentImportRun
    {
        return FeePaymentImportRun::query()->where('status', FeePaymentImportRun::WAITING)->latest('id')->first();
    }

    /** What the import page shows: the run going on, else the last one whose card is not closed yet. */
    public function current(): ?FeePaymentImportRun
    {
        return $this->running()
            ?? FeePaymentImportRun::query()->whereNull('seen_at')->latest('id')->first();
    }

    /**
     * One step of the run - the queue job's work. The first step enters the
     * previous year dues and transport fees of the whole sheet; every step
     * after it imports one part. True while there is more to do.
     */
    public function step(FeePaymentImportRun $run): bool
    {
        // One step of a run at a time, whoever works the queue (a page, the
        // cron link, a worker): a second job of the same run - one carried on
        // while the old one was still queued - leaves it to the first.
        $lock = Cache::lock('fee-payment-import-run:'.$run->id, 300);

        if (! $lock->get()) {
            // Another job has the run - or one the host cut off still holds
            // the lock until it runs out. The job asks again a little later
            // (wasBusy()), so the run never stands still for want of a job.
            $this->busy = true;

            return false;
        }

        $this->busy = false;

        try {
            // What another job did before the lock was free.
            $run->refresh();

            return $this->stepLocked($run);
        } finally {
            $lock->release();
        }
    }

    private function stepLocked(FeePaymentImportRun $run): bool
    {
        if (! $run->isWaiting()) {
            return false;
        }

        $data = $this->read($run->run_file);
        $user = $run->user;
        $session = $run->session;

        if ($data === null || $user === null || $session === null) {
            $this->fail($run, $data === null
                ? __('The import\'s working file is no longer there. Upload the same file again: rows already brought in are not brought in twice.')
                : __('The person who started the import or its session is no longer in the ERP. Upload the file again.'));

            return false;
        }

        $this->context->useSession($session);
        $previousUser = auth()->user();
        auth()->setUser($user);

        try {
            if ($run->phase === FeePaymentImportRun::PHASE_SETUP) {
                $this->setUp($run, $data, $user);

                return $run->isWaiting();
            }

            return $this->part($run, $data, $user);
        } finally {
            $previousUser !== null ? auth()->setUser($previousUser) : auth()->forgetUser();
        }
    }

    /** Stop a run: the parts already in stay in; the rest is not imported. */
    public function stop(FeePaymentImportRun $run): void
    {
        if (! $run->isWaiting()) {
            return;
        }

        $run->update([
            'status' => FeePaymentImportRun::STOPPED,
            'error' => __('Stopped by :name.', ['name' => auth()->user()?->name ?? __('someone')]),
            'finished_at' => now(),
        ]);
    }

    /**
     * Carry on a run that stopped part way - stopped by hand, failed, or
     * waiting with nothing moving it for STALE_AFTER_MINUTES (its queue job
     * lost, the server restarted) - from the first part not yet in (owner,
     * 2026-11-18: "jitna huya hai uske baad se import hoga ... koi duplicate
     * nehi banna chahiye"). A part is one transaction, so a part cut off
     * left nothing; a row already in is never brought in again.
     *
     * @throws DomainRefusal
     */
    public function resume(FeePaymentImportRun $run): void
    {
        if ($run->status === FeePaymentImportRun::DONE) {
            throw new DomainRefusal(__('This import is already finished.'));
        }

        if ($run->isWaiting() && ! BackgroundProgress::isStale($run)) {
            return;
        }

        $other = $this->running();
        if ($other !== null && $other->id !== $run->id) {
            throw new DomainRefusal(__('Another fee payments import is still running. Wait for it to finish, or stop it, then carry this one on.'));
        }

        if ($this->read($run->run_file) === null) {
            throw new DomainRefusal(__('The import\'s working file is no longer there. Upload the same file again: rows already brought in are not brought in twice.'));
        }

        $run->update(['status' => FeePaymentImportRun::WAITING, 'error' => null, 'finished_at' => null, 'seen_at' => null]);
        $run->touch();

        ImportFeePaymentsInBackground::dispatch($run->id)->onQueue(SheetImports::QUEUE)->onConnection(WebQueueRunner::connection());
    }

    /** The import page's card of a finished run was closed. */
    public function seen(FeePaymentImportRun $run): void
    {
        if (! $run->isWaiting()) {
            $run->update(['seen_at' => now()]);
        }
    }

    /** The job could not go on: the run says why, in words a person can read. */
    public function fail(FeePaymentImportRun $run, string $message): void
    {
        if (! $run->isWaiting()) {
            return;
        }

        $run->update(['status' => FeePaymentImportRun::FAILED, 'error' => Str::limit($message, 500, ''), 'finished_at' => now()]);
    }

    /**
     * The report so far - or the whole report once done - as the same
     * workbook a Check or an import gives (FeePaymentImportService::report()),
     * made from the run's JSON now. Returns the file's full path; the caller
     * sends it and deletes it.
     */
    public function reportFile(FeePaymentImportRun $run): ?string
    {
        $data = $this->read($run->run_file);

        if ($data === null) {
            return null;
        }

        $path = storage_path('app/'.self::DIR.'/report-'.($run->isWaiting() ? 'so-far-' : 'imported-').now()->format('Y-m-d-His').'-'.Str::random(6).'.xlsx');
        FeePaymentImportService::report($path, $data['headings'], $data['result']);

        return $path;
    }

    /** The rows left out so far as the "not imported" workbook (NotImported's id), or null with none. */
    public function notImported(FeePaymentImportRun $run): ?string
    {
        $data = $this->read($run->run_file);

        if ($data === null || $data['result']['rejected'] === []) {
            return null;
        }

        return FeePaymentImportService::notImported($data['headings'], $data['result']);
    }

    /**
     * What the import page shows of a run: where it is, and once it is over,
     * its totals, the dues and transport fees it entered and the first rows
     * it left out.
     *
     * @return array<string, mixed>
     */
    public function view(FeePaymentImportRun $run): array
    {
        $data = $this->read($run->run_file);
        $result = $data['result'] ?? self::emptyResult();
        $totals = $run->totals ?? FeePaymentImportService::totals($result);

        $steps = [
            ['label' => __('Adding previous year dues and transport fees'), 'unit' => __('students'), 'weight' => 1],
            ['label' => __('Writing the receipts'), 'unit' => __('rows'), 'weight' => 10],
        ];

        $progress = $run->phase === FeePaymentImportRun::PHASE_SETUP
            ? (isset($data['setup_total']) ? BackgroundProgress::at($steps, 1, (int) ($data['setup_done'] ?? 0), (int) $data['setup_total']) : BackgroundProgress::at($steps, 1))
            : BackgroundProgress::at($steps, 2, (int) $run->done_rows, (int) $run->total_rows);

        $rejected = $result['rejected'];
        usort($rejected, fn (array $a, array $b) => (int) $a['row'] <=> (int) $b['row']);

        return [
            'status' => $run->status,
            'waiting' => $run->isWaiting(),
            'file' => $run->original_name,
            'started' => $run->created_at,
            'finished' => $run->finished_at,
            'error' => $run->error,
            'rows_done' => (int) $run->done_rows,
            'rows_total' => (int) $run->total_rows,
            'percent' => $run->isWaiting() ? (int) ($progress['percent'] ?? 0) : 100,
            'step' => $progress['steps'][$progress['step'] - 1] ?? null,
            'count' => $progress['count'] ?? null,
            'stale' => $run->isWaiting() && BackgroundProgress::isStale($run),
            'totals' => $totals,
            'dues' => array_map(fn (array $d) => ['admission_no' => (string) $d['admission_no'], 'name' => (string) $d['name'], 'amount' => (float) $d['amount'], 'for_year' => (string) ($d['for_year'] ?? '')], $result['previous_dues']),
            'transport' => array_map(fn (array $t) => ['admission_no' => (string) $t['admission_no'], 'name' => (string) $t['name'], 'amount' => (float) $t['amount']], $result['transport_fees']),
            'rejected' => array_map(fn (array $r) => [
                'row' => (int) $r['row'],
                'admission_no' => $r['admission_no'] ?? null,
                'name' => $r['name'] ?? null,
                'amount' => $r['amount'] ?? null,
                'reason' => (string) $r['reason'],
            ], array_slice($rejected, 0, self::LISTED)),
        ];
    }

    // ------------------------------------------------------------- the steps

    /**
     * The setup steps, before any part: the earlier imports deleted (a
     * corrected sheet again), the previous year dues and the transport fees -
     * SETUP_STUDENTS students a step (owner, 2026-11-25: done for the whole
     * sheet in one step, 849 students took minutes on the live host, the
     * request was cut off and the page hung). Each of the three is per
     * student, so a student's rows are always in one step; the steps all run
     * before the first part.
     *
     * @param  array<string, mixed>  $data
     */
    private function setUp(FeePaymentImportRun $run, array $data, User $user): void
    {
        $rows = array_merge(...array_values($data['parts'] ?: [[]]));
        $groups = self::studentGroups($rows);
        $at = (int) ($data['setup_done'] ?? 0);
        $data['setup_total'] = count($groups);
        $chunk = array_slice($groups, $at, $this->carefulAt($data, FeePaymentImportRun::PHASE_SETUP, $at) ? 1 : self::SETUP_STUDENTS);

        if ($chunk !== []) {
            $sheet = ['headings' => $data['headings'], 'rows' => array_merge(...$chunk)];

            DB::transaction(function () use (&$data, $sheet, $user) {
                // A corrected sheet again: the students' earlier imports go first (owner, 2026-11-25).
                if ($data['options']['replace'] ?? false) {
                    $this->import->clearEarlierImports($sheet['rows']);
                }

                if ($data['options']['add_dues']) {
                    $dues = $this->import->previousDues($sheet, $user);
                    $data['refusals'] = (array) ($data['refusals'] ?? []) + $dues['refusals'];
                    array_push($data['result']['previous_dues'], ...FeePaymentImportService::slim($dues)['previous_dues']);
                }

                if ($data['options']['add_transport']) {
                    $transport = $this->import->transportFees($sheet, $user);
                    $data['transport_refusals'] = (array) ($data['transport_refusals'] ?? []) + $transport['refusals'];
                    array_push($data['result']['transport_fees'], ...FeePaymentImportService::slim($transport)['transport_fees']);
                }
            });

            $at += count($chunk);
        }

        $data['setup_done'] = $at;
        $this->leaveCareful($data, FeePaymentImportRun::PHASE_SETUP, $at);
        $this->write($run->run_file, $data);

        if ($at < count($groups)) {
            // touch(): the run is moving, so it is not taken for stale.
            $run->update(['started_at' => $run->started_at ?? now()]);
            $run->touch();

            return;
        }

        $run->update(['phase' => FeePaymentImportRun::PHASE_ROWS, 'started_at' => $run->started_at ?? now()]);

        if ((int) $run->total_parts === 0) {
            $this->finish($run, $data);
        }
    }

    /**
     * The sheet's rows by student (admission number, as a row finds its
     * student), in the sheet's order of first appearance.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<list<array<string, mixed>>>
     */
    private static function studentGroups(array $rows): array
    {
        $groups = [];

        foreach ($rows as $row) {
            $groups[mb_strtolower(trim((string) ($row['admission_no'] ?? '')))][] = $row;
        }

        return array_values($groups);
    }

    /**
     * The next part: its rows imported in one transaction, and added to the
     * report in the JSON.
     *
     * @param  array<string, mixed>  $data
     */
    private function part(FeePaymentImportRun $run, array $data, User $user): bool
    {
        $index = (int) $run->done_parts;
        $part = $data['parts'][$index] ?? null;

        if ($part !== null) {
            // A step writes STEP_ROWS rows of the part, never splitting a
            // receipt; the rest of the part waits in the JSON for the next
            // step (owner, 2026-11-25: on the live host one part of 50 rows
            // ran past the request's time limit, was cut off and rolled back
            // every time, and the run stood still at 1,137 rows).
            $size = $this->carefulAt($data, FeePaymentImportRun::PHASE_ROWS, (int) $run->done_rows) ? 1 : self::STEP_ROWS;
            $pieces = FeePaymentImportService::parts($part, $size);
            $rows = $pieces[0] ?? [];
            $rest = array_merge(...array_slice($pieces, 1) ?: [[]]);

            // Rows of a student whose set-up was left out (stumbled()): not imported, with why.
            $skipped = (array) ($data['skipped'] ?? []);
            $leftOut = array_values(array_filter($rows, fn (array $r) => isset($skipped[(string) $r['row']])));
            $toImport = array_values(array_filter($rows, fn (array $r) => ! isset($skipped[(string) $r['row']])));

            $result = $toImport === [] ? ['imported' => [], 'rejected' => [], 'receipts' => []] : DB::transaction(fn () => $this->import->import(
                ['headings' => $data['headings'], 'rows' => $toImport],
                true,
                $user,
                false,
                false,
                (bool) $data['options']['carry'],
                null,
                (array) $data['refusals'],
                false,
                (array) $data['transport_refusals'],
            ));

            foreach ($leftOut as $row) {
                $result['rejected'][] = $row + ['reason' => (string) $skipped[(string) $row['row']]];
            }

            $slim = FeePaymentImportService::slim($result);

            foreach (['imported', 'rejected', 'receipts'] as $key) {
                array_push($data['result'][$key], ...$slim[$key]);
            }

            $this->leaveCareful($data, FeePaymentImportRun::PHASE_ROWS, (int) $run->done_rows + count($rows));

            if ($rest !== []) {
                $data['parts'][$index] = $rest;
                $this->write($run->run_file, $data);
                $run->update(['done_rows' => (int) $run->done_rows + count($rows)]);
                // touch(): moving, so not taken for stale even when the count is the same.
                $run->touch();

                return true;
            }

            $this->write($run->run_file, $data);
            $run->update(['done_parts' => $index + 1, 'done_rows' => (int) $run->done_rows + count($rows)]);
        }

        if ((int) $run->done_parts < (int) $run->total_parts) {
            return true;
        }

        $this->finish($run, $data);

        return false;
    }

    /**
     * A step did not finish (FeePaymentImportBackgroundJob::failed()): the
     * host cut it off, or an error stopped it, and its transaction left
     * nothing. The first time at a place, the run goes on from there one
     * receipt (one student, setting up) at a time, for the rows that step
     * held. When that single receipt fails again, its rows are left out with
     * $reason - on the report and the "rows not imported" file - and the run
     * carries on after it (owner, 2026-11-25). True when the run goes on.
     */
    public function stumbled(FeePaymentImportRun $run, string $reason): bool
    {
        $run->refresh();

        if (! $run->isWaiting()) {
            return false;
        }

        $data = $this->read($run->run_file);

        if ($data === null) {
            return false;
        }

        $setup = $run->phase === FeePaymentImportRun::PHASE_SETUP;
        $phase = (string) $run->phase;
        $at = $setup ? (int) ($data['setup_done'] ?? 0) : (int) $run->done_rows;

        if (! $this->carefulAt($data, $phase, $at) || (int) ($data['careful']['at'] ?? -1) !== $at) {
            // First time here: one at a time over what the failed step held.
            $data['careful'] = ['phase' => $phase, 'at' => $at, 'until' => $at + ($setup ? self::SETUP_STUDENTS : self::STEP_ROWS)];
            $this->write($run->run_file, $data);
            $run->touch();

            return true;
        }

        // The one receipt (or student) here failed again: left out, with why.
        if ($setup) {
            $rows = array_merge(...array_values($data['parts'] ?: [[]]));
            $student = self::studentGroups($rows)[$at] ?? [];

            foreach ($student as $row) {
                $data['skipped'][(string) $row['row']] = __('The student could not be made ready (earlier imports, previous year dues or transport fee): :reason', ['reason' => $reason]);
            }

            $data['setup_done'] = $at + 1;
            $data['careful']['at'] = $at + 1;
            $this->leaveCareful($data, $phase, $at + 1);
            $this->write($run->run_file, $data);

            if ($at + 1 >= count(self::studentGroups($rows))) {
                $run->update(['phase' => FeePaymentImportRun::PHASE_ROWS]);
            }

            $run->touch();

            return true;
        }

        $index = (int) $run->done_parts;
        $part = $data['parts'][$index] ?? null;

        if ($part === null) {
            return false;
        }

        $pieces = FeePaymentImportService::parts($part, 1);
        $rows = $pieces[0] ?? [];
        $rest = array_merge(...array_slice($pieces, 1) ?: [[]]);

        foreach ($rows as $row) {
            $data['result']['rejected'][] = FeePaymentImportService::slim(['rejected' => [$row + ['reason' => $reason]]])['rejected'][0];
        }

        $done = (int) $run->done_rows + count($rows);
        $data['careful']['at'] = $done;
        $this->leaveCareful($data, $phase, $done);

        if ($rest !== []) {
            $data['parts'][$index] = $rest;
            $this->write($run->run_file, $data);
            $run->update(['done_rows' => $done]);
        } else {
            $this->write($run->run_file, $data);
            $run->update(['done_parts' => $index + 1, 'done_rows' => $done]);
        }

        $run->touch();

        return true;
    }

    /** Whether the run goes one at a time here, after a step that did not finish. */
    private function carefulAt(array $data, string $phase, int $at): bool
    {
        $careful = $data['careful'] ?? null;

        return is_array($careful) && ($careful['phase'] ?? null) === $phase && $at < (int) ($careful['until'] ?? 0);
    }

    /** Past the rows of the step that failed: full-size steps again. */
    private function leaveCareful(array &$data, string $phase, int $at): void
    {
        if (isset($data['careful']) && (($data['careful']['phase'] ?? null) !== $phase || $at >= (int) ($data['careful']['until'] ?? 0))) {
            unset($data['careful']);
        }
    }

    /**
     * Every part is in: the totals go on the run, and the JSON keeps the
     * report only (the parts are not needed any more).
     *
     * @param  array<string, mixed>  $data
     */
    private function finish(FeePaymentImportRun $run, array $data): void
    {
        usort($data['result']['imported'], fn (array $a, array $b) => $a['row'] <=> $b['row']);
        usort($data['result']['rejected'], fn (array $a, array $b) => $a['row'] <=> $b['row']);
        $data['parts'] = [];
        $this->write($run->run_file, $data);

        $run->update([
            'status' => FeePaymentImportRun::DONE,
            'done_rows' => (int) $run->total_rows,
            'totals' => FeePaymentImportService::totals($data['result']),
            'finished_at' => now(),
        ]);
    }

    // ------------------------------------------------------------ the JSON

    /** @return array{imported: list<mixed>, rejected: list<mixed>, receipts: list<mixed>, previous_dues: list<mixed>, transport_fees: list<mixed>} */
    private static function emptyResult(): array
    {
        return ['imported' => [], 'rejected' => [], 'receipts' => [], 'previous_dues' => [], 'transport_fees' => []];
    }

    /** @param  array<string, mixed>  $data */
    private function write(string $runFile, array $data): void
    {
        $path = storage_path('app/'.$runFile);
        $dir = dirname($path);

        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        // Written whole, then put in place: a page reading it never sees half a file.
        $temp = $path.'.tmp';
        file_put_contents($temp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
        rename($temp, $path);
    }

    /** @return array<string, mixed>|null */
    private function read(string $runFile): ?array
    {
        $path = storage_path('app/'.$runFile);
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        if (! is_array($data)) {
            return null;
        }

        $data['result'] = ($data['result'] ?? []) + self::emptyResult();

        return $data;
    }
}

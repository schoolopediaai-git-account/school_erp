<?php

namespace App\Console\Commands;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\User;
use App\Services\FeePaymentImportService;
use App\Support\Activity\ActivityContext;
use App\Support\Context\SchoolContext;
use App\Support\Database\StatementRecorder;
use App\Support\Fees\Money;
use App\Support\Imports\Sheet;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * A school's sheet of fees already taken in as this session's receipts
 * (FeePaymentImportService). With --dry-run nothing is changed; either way
 * a workbook of what came in and what did not, and why, is written to
 * storage/app/imports/.
 */
class ImportFeePayments extends Command
{
    protected $signature = 'fees:import-payments
        {file : The workbook (.xlsx) or .csv of fee payments}
        {--sheet=Fee Payments : The sheet to read in the workbook}
        {--dry-run : Only say what would happen; nothing is written}
        {--sql= : Also write every change as one guarded SQL script to this path, to replay on another copy of this database}
        {--up-to : Read "2nd Instalment (July-Sept)" as instalments 1 to 2, paid oldest first}
        {--carry-over : Money over the named instalment goes on to the next instalments of the same fee, oldest first}
        {--add-previous-dues : Enter previous-year dues (Collect fees -> Previous year dues) for "Previous Year Fee" rows and every row of an earlier session, one line per student equal to what the rows paid and let off; unpaid dues smaller than that are raised}
        {--add-transport : Give each student a transport fee (Collect fees -> Transport fees) equal to what their "Transport Fee" rows paid and let off, then pay it with those rows; an unpaid transport fee smaller than that is raised}
        {--late-fee-off : Before importing, set the school late fee to "No late fee" (Fee setup -> Late fee); the rest of the rule is kept}
        {--user= : Id or email of the user the receipts are written by (default: the first super admin)}';

    protected $description = 'Bring a sheet of fee payments in as receipts, matched to students by admission number and to their bills by fee type';

    public function handle(FeePaymentImportService $import, SchoolContext $context): int
    {
        $session = AcademicSession::query()->where('is_current', true)->first();

        if ($session === null) {
            $this->components->error('No current academic session to import into.');

            return self::FAILURE;
        }

        $context->useSession($session);
        app(ActivityContext::class)->on('fees:import-payments');

        $commit = ! $this->option('dry-run');
        $user = $this->user();

        if ($commit && $user === null) {
            $this->components->error('No such user to write the receipts as. Pass --user=<id or email>.');

            return self::FAILURE;
        }

        $sqlPath = $commit && filled($this->option('sql')) ? (string) $this->option('sql') : null;
        $recorder = $sqlPath !== null ? new StatementRecorder : null;

        try {
            $sheet = $import->read((string) $this->argument('file'), (string) $this->option('sheet'));
            $recorder?->start();
            $lateFee = $commit && $this->option('late-fee-off') ? $import->turnLateFeeOff() : null;
            $result = $import->import($sheet, $commit, $user, (bool) $this->option('up-to'), (bool) $this->option('add-previous-dues'), (bool) $this->option('carry-over'), null, [], (bool) $this->option('add-transport'));
            $recorder?->stop();
        } catch (DomainRefusal $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        if ($recorder !== null && $sqlPath !== null && $user !== null) {
            $this->writeSql($recorder, $sqlPath, $session, $result, $user, $lateFee);
        }

        if ($lateFee !== null) {
            $was = $lateFee['before'];
            $this->components->twoColumnDetail('Late fee', $was === null
                ? 'switched off (there was no saved rule; the shipped one is saved as "No late fee")'
                : sprintf('switched off: fee_fine_rules #%d mode %s -> %s (grace %s days, amount %s, percent %s, cap %s%% kept)',
                    $was['id'], $was['mode'], $lateFee['after'], $was['grace_days'], $was['amount'], $was['percent'], $was['cap_percent'] ?? '-'));
        }

        foreach ($result['previous_dues'] as $due) {
            $this->components->twoColumnDetail(
                sprintf('Previous year dues %s %s', $commit ? 'entered' : 'to enter', $due['admission_no']),
                sprintf('%s, %s for %s (rows %s)', $due['name'], Money::rupees((float) $due['amount']), $due['for_year'], implode(', ', $due['rows'])),
            );
        }

        foreach ($result['transport_fees'] as $fee) {
            $this->components->twoColumnDetail(
                sprintf('Transport fee %s %s', $commit ? 'given' : 'to give', $fee['admission_no']),
                sprintf('%s, %s (rows %s)', $fee['name'], Money::rupees((float) $fee['amount']), implode(', ', $fee['rows'])),
            );
        }

        $dir = storage_path('app/imports');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $target = $dir.DIRECTORY_SEPARATOR.'fee-payments-'.($commit ? 'imported' : 'dry-run').'-'.now()->format('Y-m-d-His').'.xlsx';
        $this->writeReport($target, $sheet['headings'], $result);

        $imported = collect($result['imported']);
        $rejected = collect($result['rejected']);

        $this->components->twoColumnDetail('Session', (string) $session->name);
        $this->components->twoColumnDetail($commit ? 'Written by' : 'Would be written by', $user !== null ? "{$user->name} (#{$user->id})" : '-');
        $this->components->twoColumnDetail('Rows read', (string) count($sheet['rows']));
        $this->components->twoColumnDetail($commit ? 'Rows imported' : 'Rows that will import', $imported->count().' - '.Money::rupees((float) $imported->sum('amount_value')));
        $this->components->twoColumnDetail($commit ? 'Receipts written' : 'Receipts to write', count($result['receipts']).' - '.Money::rupees((float) collect($result['receipts'])->sum('total')));
        $totals = FeePaymentImportService::totals($result);
        if ($totals['fine'] + $totals['concession'] + $totals['discount'] > 0.004) {
            $this->components->twoColumnDetail('  of which', sprintf('fine %s, concession %s, discount %s', Money::rupees($totals['fine']), Money::rupees($totals['concession']), Money::rupees($totals['discount'])));
        }
        $this->components->twoColumnDetail('Rows not imported', $rejected->count().' - '.Money::rupees((float) $rejected->sum(fn ($r) => (float) ($r['amount'] ?? 0))));

        foreach (collect($result['receipts'])->groupBy('mode_name') as $mode => $receipts) {
            $this->components->twoColumnDetail("  by {$mode}", $receipts->count().' receipts - '.Money::rupees((float) $receipts->sum('total')));
        }

        $carried = $imported->filter(fn ($r) => str_starts_with((string) $r['note'], 'Paid in order:'))->count();
        if ($carried > 0) {
            $this->components->twoColumnDetail('Imported with the extra carried to later instalments', (string) $carried);
        }

        $noted = $imported->filter(fn ($r) => $r['note'] !== null && ! str_starts_with((string) $r['note'], 'Paid in order:'))->count();
        if ($noted > 0) {
            $this->components->twoColumnDetail('Imported with an earlier instalment unpaid', (string) $noted);
        }

        if ($rejected->isNotEmpty()) {
            $this->newLine();
            $this->table(['Why not imported', 'Rows'], $rejected
                ->countBy(fn ($r) => $this->kind((string) $r['reason']))
                ->sortDesc()
                ->map(fn ($n, $why) => [$why, $n])->values()->all());
        }

        $this->components->info('Report: '.$target);

        if (! $commit) {
            $this->components->warn('Dry run: nothing was changed. Run again without --dry-run to write the receipts.');
        }

        return self::SUCCESS;
    }

    /**
     * The guarded replay script (StatementRecorder): the same receipts,
     * lines, ledger entries and vouchers, with the same ids, on another copy
     * of this database - and nowhere else.
     *
     * @param  array{imported: list<array<string, mixed>>, rejected: list<array<string, mixed>>, receipts: list<array<string, mixed>>, modes: array<string, string>}  $result
     */
    private function writeSql(StatementRecorder $recorder, string $path, AcademicSession $session, array $result, User $user, ?array $lateFee = null): void
    {
        $school = DB::table('schools')->where('id', $session->school_id)->value('name');
        $before = $recorder->before();
        $statements = collect($recorder->statements());
        $total = Money::rupees((float) collect($result['receipts'])->sum('total'));

        // Tables whose rows the script's ids point at, or whose rows decide what was owed.
        $guard = ['academic_sessions', 'document_sequences', 'fee_concession_grants', 'fee_demands', 'fee_ledger_entries',
            'fee_previous_year_dues', 'fee_receipt_lines', 'fee_receipts', 'financial_years', 'account_periods',
            'ledgers', 'payment_mode_ledgers', 'voucher_lines', 'vouchers', 'fee_fine_rules', 'fee_heads'];
        $guard = array_values(array_filter($guard, fn ($t) => isset($before[$t])));

        $extra = [
            'the right school and session' => sprintf(
                '(SELECT COUNT(*) FROM `academic_sessions` WHERE `id` = %d AND `name` = %s AND `school_id` = %d) = 1 AND (SELECT COUNT(*) FROM `schools` WHERE `id` = %d AND `name` = %s) = 1',
                $session->id, DB::getPdo()->quote((string) $session->name), $session->school_id, $session->school_id, DB::getPdo()->quote((string) $school),
            ),
            'the user the receipts are written by' => sprintf('(SELECT COUNT(*) FROM `users` WHERE `id` = %d) = 1', (int) $user->id),
            'no fee receipt on the database yet (running this twice stops here)' => '(SELECT COUNT(*) FROM `fee_receipts`) = '.($before['fee_receipts']['count'] ?? 0),
        ];

        // The late-fee rule is checked only when this run switched it off;
        // otherwise fee_fine_rules is already guarded above as it stands.
        if ($lateFee !== null) {
            $extra = ['the late-fee rule as it was on the copy' => ($lateFee['before'] ?? null) === null
                ? '(SELECT COUNT(*) FROM `fee_fine_rules`) = 0'
                : sprintf(
                    '(SELECT COUNT(*) FROM `fee_fine_rules` WHERE `id` = %d AND `mode` = %s AND `grace_days` = %d AND `amount` = %s AND `percent` = %s AND %s) = 1',
                    $lateFee['before']['id'], DB::getPdo()->quote((string) $lateFee['before']['mode']), (int) $lateFee['before']['grace_days'],
                    number_format((float) $lateFee['before']['amount'], 2, '.', ''), number_format((float) $lateFee['before']['percent'], 2, '.', ''),
                    $lateFee['before']['cap_percent'] === null ? '`cap_percent` IS NULL' : '`cap_percent` = '.number_format((float) $lateFee['before']['cap_percent'], 2, '.', ''),
                )] + $extra;
        }

        $byTable = $statements->countBy('table')->sortKeys()->map(fn ($n, $t) => "--   {$t}: {$n}")->implode(chr(10));
        $dues = collect($result['previous_dues']);
        $was = $lateFee['before'] ?? null;

        $header = implode(chr(10), [
            '-- '.str_repeat('=', 74),
            '-- Fee payments import - '.$school.', session '.$session->name,
            '-- Made by: php artisan fees:import-payments "'.basename((string) $this->argument('file')).'" --sql=...',
            '-- Made on: '.now()->format('d/m/Y H:i').' against a copy of the live database.',
            '-- '.str_repeat('=', 74),
            '--',
            '-- What it does, in this order, exactly as the ERP did it on the copy:',
            '--',
            '-- 1. Late fee off. '.($lateFee === null ? 'Not part of this script.' : ($was === null
                ? 'The school had no saved rule; the shipped one is saved as "No late fee".'
                : sprintf('fee_fine_rules #%d: mode %s -> NONE ("No late fee"). Grace %d days, %s a day,', $was['id'], $was['mode'], $was['grace_days'], $was['amount']))),
            $was === null ? '--' : sprintf('--    %s%% a month, cap %s%% are kept, so the school switches it back on from Fee setup ->', $was['percent'], $was['cap_percent'] ?? '-'),
            $was === null ? '--' : '--    Late fee by picking the old way again. No fine was ever posted; nothing else changes.',
            '-- 2. Previous year dues. '.($dues->isEmpty() ? 'None.' : $dues->count().' "Previous year pending fees" lines (Collect fees -> Previous year dues):'),
            ...$dues->map(fn ($d) => sprintf('--    adm %s %s: %s for %s (sheet rows %s)', $d['admission_no'], $d['name'], Money::rupees((float) $d['amount']), $d['for_year'], implode(', ', $d['rows'])))->all(),
            '-- 3. Fee receipts: '.count($result['receipts']).' receipts ('.$total.') for '.count($result['imported']).' rows of the sheet - the',
            '--    receipts and their lines, the fee ledger entries, the accounts vouchers and voucher',
            '--    lines, the number counters and the activity log. Rows not imported are not here.',
            '--',
            '-- Statements by table:',
            $byTable,
            '--',
            '-- THE GUARD: the ids in this script are the ids the copy gave the new rows. They are only',
            '-- right if the live database is still exactly as the copy was. So before anything is',
            '-- written, every table the script writes to or depends on is checked: its row count and',
            '-- highest id must be what they were on the copy. If anything has changed - a receipt',
            '-- taken, a voucher posted, a student or a fee added since the copy - a check fails with',
            '-- "Subquery returns more than 1 row" and the script stops before START TRANSACTION:',
            '-- nothing is changed. Take a fresh copy and make the script again.',
            '-- Running it a second time stops at the guard too (fee_receipts is no longer empty).',
            '-- The activity log is not checked: its rows are written without ids, so it may have moved on.',
            '--',
            '-- Everything after the guard runs in one transaction: if any statement fails, close the',
            '-- connection without COMMIT and nothing is kept.',
            '-- Run it in phpMyAdmin (Import, or SQL tab) or: mysql -u <user> -p <database> < this-file.sql',
            '-- Take a backup first.',
        ]);

        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        file_put_contents($path, $recorder->script($header, $guard, $extra));

        $this->components->twoColumnDetail('SQL statements recorded', (string) $statements->count());
        $this->components->info('SQL: '.$path);
    }

    /** The user the receipts are written by: --user, else the first super admin. */
    private function user(): ?User
    {
        $given = $this->option('user');

        if (filled($given)) {
            return User::query()->where(is_numeric($given) ? 'id' : 'email', $given)->first();
        }

        return User::query()->where('role_id', Role::query()->where('code', 'super_admin')->value('id'))->orderBy('id')->first();
    }

    /** A reason without its figures and names, to count alike rows together. */
    private function kind(string $reason): string
    {
        return match (true) {
            str_contains($reason, 'is not in the ERP') => 'Admission no is not in the ERP',
            str_contains($reason, 'but the sheet says') => 'Name on the sheet is not the ERP student\'s',
            str_starts_with($reason, 'Previous year fee: no previous-year dues') => 'Previous year fee: no previous-year dues entered',
            str_starts_with($reason, 'Previous year fee: only') => 'Previous year fee: dues already entered are smaller, part paid',
            str_contains($reason, 'already paid at the counter') => 'Previous year fee: dues already paid at the counter',
            str_starts_with($reason, 'Previous year fee') => 'Previous year fee: dues could not be entered',
            str_starts_with($reason, 'Transport fee: no transport fee') => 'Transport fee: none given to the student',
            str_starts_with($reason, 'Transport fee') => 'Transport fee: could not be entered or already paid',
            str_starts_with($reason, 'Session') => 'Not this session',
            str_starts_with($reason, 'Paid ') => 'Paid more than is left on the instalment',
            str_starts_with($reason, 'Nothing is left') => 'Instalment already paid',
            str_starts_with($reason, 'Already imported') => 'Already imported',
            default => $reason,
        };
    }

    /**
     * @param  list<string>  $headings
     * @param  array{imported: list<array<string, mixed>>, rejected: list<array<string, mixed>>, receipts: list<array<string, mixed>>, modes: array<string, string>}  $result
     */
    private function writeReport(string $target, array $headings, array $result): void
    {
        FeePaymentImportService::report($target, $headings, $result);
    }
}

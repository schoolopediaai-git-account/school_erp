<?php

namespace App\Console\Commands;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Services\OldErpReceiptImportService;
use App\Support\Activity\ActivityContext;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Imports\Sheet;
use Illuminate\Console\Command;

/**
 * The old ERP's Fee Master Roll in as this session's receipts
 * (OldErpReceiptImportService). Without --commit it only says what would
 * happen; either way it writes a workbook of every row and every student.
 */
class ImportOldErpReceipts extends Command
{
    protected $signature = 'fees:import-old-receipts
        {file : The old ERP\'s "Fee Master Roll" workbook}
        {--session= : An academic session id, otherwise the current one}
        {--commit : Write the receipts; without it nothing is changed}
        {--report= : Where to write the report workbook}';

    protected $description = 'Bring the old ERP\'s fee receipts in for this session, linked to students and bills by id';

    public function handle(OldErpReceiptImportService $import, SchoolContext $context): int
    {
        $session = $this->option('session')
            ? AcademicSession::find($this->option('session'))
            : AcademicSession::where('is_current', true)->first();

        if ($session === null) {
            $this->components->error('No academic session to import into.');

            return self::FAILURE;
        }

        $context->useSession($session);
        app(ActivityContext::class)->on('fees:import-old-receipts');

        $commit = (bool) $this->option('commit');

        try {
            $result = $import->import($import->read((string) $this->argument('file')), $commit);
        } catch (DomainRefusal $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $target = $this->option('report') ?: storage_path('app/old-erp-receipts-'.now()->format('Y-m-d-His').'.xlsx');
        $this->writeReport($target, $result);

        $counts = collect($result['rows'])->countBy('result');
        $this->table(['Result', 'Rows'], $counts->map(fn ($n, $result) => [$result, $n])->values()->all());

        $done = collect($result['rows'])->whereIn('result', ['Imported', 'Will import', 'Already imported']);
        $this->components->twoColumnDetail('This session\'s money '.($commit ? 'brought in' : 'to bring in'), Money::rupees((float) $done->sum('this_year')));
        $this->components->twoColumnDetail('Last year\'s dues paid (left out)', Money::rupees((float) collect($result['rows'])->sum('last_year')));
        $this->components->info('Report: '.$target);

        if (! $commit) {
            $this->components->warn('Nothing was changed. Run again with --commit to write the receipts.');
        }

        return $counts->get('Failed', 0) > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @param  array{rows: list<array<string, mixed>>, students: list<array<string, mixed>>}  $result */
    private function writeReport(string $target, array $result): void
    {
        $rows = array_map(fn (array $row) => [
            $row['sno'], $row['receipt'], $row['date'], $row['admission_no'], $row['name'], $row['class'],
            $row['student_id'], $row['total'], $row['last_year'], $row['this_year'],
            $row['result'], $row['receipt_no'], $row['note'],
        ], $result['rows']);

        $students = array_map(fn (array $student) => [
            $student['student_id'], $student['admission_no'], $student['name'],
            Money::paise($student['last_year']), Money::paise($student['last_year_paid']),
            Money::paise($student['last_year'] - $student['last_year_paid']),
            Money::paise($student['excel_paid']), Money::paise($student['this_year_paid']), $student['excel_balance'],
        ], $result['students']);

        Sheet::writeBook($target, [
            [
                'name' => 'Receipts',
                'headings' => ['SNo.', 'Old receipt no.', 'Date', 'Admission No.', 'Student name', 'Class', 'Student id',
                    'Paid', 'To last year\'s dues', 'To this year', 'Result', 'New receipt no.', 'Note'],
                'rows' => $rows,
            ],
            [
                'name' => 'Students',
                'headings' => ['Student id', 'Admission No.', 'Name', 'Last year\'s dues (incl. advance as minus)',
                    'Last year\'s dues paid', 'Last year\'s dues still owed', 'Paid in the old ERP', 'Brought in this session', 'Old ERP balance on last receipt'],
                'rows' => $students,
            ],
        ]);
    }
}

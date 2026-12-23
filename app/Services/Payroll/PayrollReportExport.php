<?php

namespace App\Services\Payroll;

use App\Models\Payroll\PayrollRun;
use App\Support\Imports\Sheet;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Payroll reports as files (payroll design §9, §10, M16-14), rendered on the
 * server (ADR-005) from PayrollReportService - the same rows the screen
 * shows, so the file and the screen never disagree.
 *
 * Excel goes through Support\Imports\Sheet (OpenSpout), like every other
 * export: a bold, frozen header row. Amounts go in as numbers so the office
 * can total a column; account numbers and IFSCs go in as text, so a leading
 * zero survives.
 */
class PayrollReportExport
{
    /** @param  array<string, mixed>  $register  PayrollReportService::register() */
    public function register(array $register): StreamedResponse
    {
        /** @var PayrollRun $run */
        $run = $register['run'];
        $earnings = $register['earnings'];
        $deductions = $register['deductions'];

        $headings = [
            __('Name'), __('Employee code'), __('Designation'), __('Department'),
            __('Days in month'), __('Payable days'), __('LOP days'),
            ...array_column($earnings, 'label'), __('Gross'),
            ...array_column($deductions, 'label'), __('Deductions'),
            __('Net pay'), __('Employer PF'), __('Employer ESI'),
        ];

        $rows = (function () use ($register, $earnings, $deductions, $run) {
            foreach ($register['rows'] as $row) {
                yield [
                    $row['name'], $row['code'], $row['designation'], $row['department'],
                    self::number($row['days_in_month']), self::number($row['payable_days']), self::number($row['lop_days']),
                    ...array_map(fn (array $c) => self::number($row['amounts'][$c['id']] ?? '0'), $earnings),
                    self::number($row['gross']),
                    ...array_map(fn (array $c) => self::number($row['amounts'][$c['id']] ?? '0'), $deductions),
                    self::number($row['deductions']),
                    self::number($row['net']), self::number($row['employer_pf']), self::number($row['employer_esi']),
                ];
            }

            $t = $register['totals'];
            yield [
                __('Total (:n staff)', ['n' => $t['staff']]), null, null, null, null, null, null,
                ...array_map(fn (array $c) => self::number($t['amounts'][$c['id']] ?? '0'), $earnings),
                self::number($t['gross']),
                ...array_map(fn (array $c) => self::number($t['amounts'][$c['id']] ?? '0'), $deductions),
                self::number($t['deductions']),
                self::number($t['net']), self::number($t['employer_pf']), self::number($t['employer_esi']),
            ];
            yield [];
            yield [__('Salary register').' - '.$run->label()];
            yield [__('Status: :status', ['status' => __(ucfirst($run->status))])];
        })();

        return Sheet::download('salary-register-'.self::monthSlug($run).'.xlsx', __('Salary register'), $headings, $rows, letterhead: true);
    }

    /** @param  array<string, mixed>  $annual  PayrollReportService::annual() */
    public function annual(array $annual, ?string $staffSlug = null): StreamedResponse
    {
        $deductions = $annual['deductions'];

        $headings = [
            __('Name'), __('Employee code'), __('PF UAN'), __('Month'), __('Payable days'), __('Gross earned'),
            ...array_column($deductions, 'label'), __('Total deductions'), __('Net pay'),
        ];

        $rows = (function () use ($annual, $deductions) {
            foreach ($annual['staff'] as $person) {
                foreach ($person['months'] as $m) {
                    yield [
                        $person['name'], $person['code'], $person['pf_uan'], $m['label'], self::number($m['days']), self::number($m['gross']),
                        ...array_map(fn (array $c) => self::number($m['deductions'][$c['id']] ?? '0'), $deductions),
                        self::number($m['total_deductions']), self::number($m['net']),
                    ];
                }

                $t = $person['totals'];
                yield [
                    __('Total - :name', ['name' => $person['name']]), $person['code'], $person['pf_uan'], __(':n months', ['n' => $t['months']]), null, self::number($t['gross']),
                    ...array_map(fn (array $c) => self::number($t['deductions'][$c['id']] ?? '0'), $deductions),
                    self::number($t['total_deductions']), self::number($t['net']),
                ];
            }

            if (count($annual['staff']) > 1) {
                $t = $annual['totals'];
                yield [
                    __('Total (:n staff)', ['n' => $t['staff']]), null, null, null, null, self::number($t['gross']),
                    ...array_map(fn (array $c) => self::number($t['deductions'][$c['id']] ?? '0'), $deductions),
                    self::number($t['total_deductions']), self::number($t['net']),
                ];
            }

            yield [];
            yield [__('Staff-wise annual salary').' - '.__('Financial year :fy', ['fy' => $annual['label']])];
            yield [__('From approved and paid salary sheets only.')];
        })();

        $name = 'staff-annual-salary-'.$annual['label'].($staffSlug ? '-'.$staffSlug : '').'.xlsx';

        return Sheet::download($name, __('Annual salary'), $headings, $rows, letterhead: true);
    }

    /**
     * The bank transfer list, to read and check. Account numbers are masked
     * unless $full (payroll.pay).
     *
     * @param  array<string, mixed>  $bank  PayrollReportService::bankList()
     */
    public function bankList(array $bank, bool $full): StreamedResponse
    {
        /** @var PayrollRun $run */
        $run = $bank['run'];
        $rows = (function () use ($bank, $full, $run) {
            $problems = [];
            foreach ($bank['missing'] as $m) {
                $problems[$m['line_id']] = __($m['reason']);
            }

            foreach ($bank['rows'] as $row) {
                yield [
                    $row['name'], $row['code'], $row['bank_name'],
                    $full ? $row['account_no'] : PayslipService::maskAccount($row['account_no']),
                    $row['ifsc'], self::number($row['net']),
                    $problems[$row['line_id']] ?? ($row['part'] ? __('Part, rest on hold') : null),
                ];
            }

            yield [__('Total (:n staff)', ['n' => count($bank['rows'])]), null, null, null, null, self::number($bank['total']), null];
            yield [];
            yield [__('Bank transfer list').' - '.$run->label()];
            if ($bank['held'] > 0) {
                yield [trans_choice(':count salary is on hold: it is left out, or only the part paid now is in this list.|:count salaries are on hold: each is left out, or only the part paid now is in this list.', $bank['held'], ['count' => $bank['held']])];
            }
        })();

        return Sheet::download(
            'bank-transfer-list-'.self::monthSlug($run).'.xlsx',
            __('Bank transfer list'),
            [__('Name'), __('Employee code'), __('Bank'), __('Account no.'), __('IFSC'), __('Amount'), __('Note')],
            $rows,
            letterhead: true,
        );
    }

    /**
     * The NEFT bulk-upload file: beneficiary name, account number, IFSC,
     * amount and narration, one transfer a row.
     *
     * This is a **generic** layout. Every bank's corporate net banking has
     * its own bulk template (column order, a debit account row, fixed-width
     * text for some), so the accountant may need to paste these columns into
     * their bank's sheet; a school whose bank is known can get that bank's
     * exact layout as another format here later. The caller has already
     * refused a list with a missing account number or IFSC.
     *
     * @param  array<string, mixed>  $bank  PayrollReportService::bankList()
     */
    public function neft(array $bank, string $format): StreamedResponse
    {
        /** @var PayrollRun $run */
        $run = $bank['run'];
        $narration = PayrollReportService::narration($run);
        $headings = ['Beneficiary name', 'Account number', 'IFSC', 'Amount', 'Narration'];
        $file = 'neft-salary-'.self::monthSlug($run).'.'.$format;

        if ($format === 'csv') {
            return response()->streamDownload(function () use ($bank, $headings, $narration) {
                $out = fopen('php://output', 'w');
                fputcsv($out, $headings);

                foreach ($bank['rows'] as $row) {
                    // Plain text a bank's uploader reads as it is: the amount
                    // with two decimals, no grouping, no rupee sign.
                    fputcsv($out, [self::csvText($row['name']), $row['account_no'], $row['ifsc'], $row['net'], $narration]);
                }

                fclose($out);
            }, $file, ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        $rows = (function () use ($bank, $narration) {
            foreach ($bank['rows'] as $row) {
                yield [$row['name'], (string) $row['account_no'], (string) $row['ifsc'], self::number($row['net']), $narration];
            }
        })();

        return Sheet::download($file, 'NEFT', $headings, $rows);
    }

    /** "october-2026" */
    public static function monthSlug(PayrollRun $run): string
    {
        return strtolower($run->period_start->format('F-Y'));
    }

    /** A 2-dp string as a number for a spreadsheet cell; whole numbers stay whole. */
    private static function number(string $value): int|float
    {
        return str_contains($value, '.') ? round((float) $value, 2) : (int) $value;
    }

    /**
     * A name as safe CSV text: a cell starting with = + - @ is a formula to
     * a spreadsheet, so that leading character is dropped.
     */
    private static function csvText(string $value): string
    {
        return ltrim($value, "=+-@\t\r ");
    }
}

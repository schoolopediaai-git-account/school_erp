<?php

namespace App\Http\Controllers;

use App\Http\Requests\Payroll\PayrollReportRequest;
use App\Models\Payroll\PayrollRun;
use App\Models\Staff;
use App\Services\Payroll\PayrollReportExport;
use App\Services\Payroll\PayrollReportService;
use App\Support\Context\SchoolContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Payroll downloads (payroll design §9, §10, M16-14): each report as Excel,
 * and a month's bank (NEFT) file. Thin: validate, ask PayrollReportService,
 * hand the rows to PayrollReportExport.
 *
 *   GET /payroll/reports/{report}/export   payroll.view (route)
 *       register ?month=2026-10 | annual ?fy=2026[&staff=id] | bank ?month=2026-10
 *       The bank list's account numbers are masked unless payroll.pay.
 *   GET /payroll/runs/{run}/bank-file      payroll.pay (route)
 *       ?format=xlsx|csv. Refused (422, naming who) while anybody on it has
 *       no account number or a missing/invalid IFSC.
 *
 * Only approved and paid sheets are reported. Every route parameter is
 * checked against the school in context.
 */
class PayrollExportController extends Controller
{
    public function report(PayrollReportRequest $request, string $report, PayrollReportService $reports, PayrollReportExport $export): Response
    {
        abort_unless(array_key_exists($report, PayrollReportService::REPORTS), 404);

        if ($report === 'annual') {
            $staffId = $request->filled('staff') ? (int) $request->validated('staff') : null;
            $slug = $staffId !== null ? str(Staff::query()->find($staffId)?->fullName() ?? (string) $staffId)->slug()->toString() : null;

            return $export->annual($reports->annual((int) $request->validated('fy'), $staffId), $slug);
        }

        [$year, $month] = array_map('intval', explode('-', (string) $request->validated('month')));
        $run = $reports->reportedRun($year, $month);
        abort_if($run === null, 404, __('No approved salary sheet for this month.'));

        return $report === 'register'
            ? $export->register($reports->register($run))
            : $export->bankList($reports->bankList($run), Gate::allows('payroll.pay'));
    }

    public function bankFile(Request $request, PayrollRun $run, PayrollReportService $reports, PayrollReportExport $export, SchoolContext $context): Response
    {
        abort_unless($request->user()?->can('payroll.pay'), 403);
        abort_unless($run->school_id === $context->schoolId(), 404);
        abort_unless(in_array($run->status, PayrollReportService::REPORTED, true), 422, __('Only an approved or paid salary sheet has a bank file.'));

        $format = (string) $request->query('format', 'xlsx');
        abort_unless(in_array($format, ['xlsx', 'csv'], true), 422);

        $bank = $reports->bankList($run);

        if ($bank['missing'] !== []) {
            abort(422, PayrollReportService::missingMessage($bank['missing']));
        }

        abort_if($bank['rows'] === [], 422, __('Nobody on this sheet is to be paid through the bank.'));

        return $export->neft($bank, $format);
    }
}

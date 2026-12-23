<?php

namespace App\Http\Controllers;

use App\Models\Payroll\PayrollLine;
use App\Models\Payroll\PayrollRun;
use App\Services\Payroll\PayslipService;
use App\Support\Context\SchoolContext;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;

/**
 * Payslip PDFs (M16-05, docs/design/payroll-module.md §9, §16.3): one staff
 * member's, or a whole month's in one file, one payslip a page. Rendered on
 * the server (ADR-005), never by the browser's print, from the sheet's own
 * snapshots (PayslipService).
 *
 * A draft sheet prints too - the accountant checks it before approval - but
 * without a number and with "DRAFT - not final" across it, so a paper copy
 * cannot pass for the real one.
 */
class PayslipController extends Controller
{
    public function show(PayrollLine $line, PayslipService $payslips, SchoolContext $context): Response
    {
        abort_unless(auth()->user()?->can('payroll.view'), 403);
        abort_unless($line->school_id === $context->schoolId(), 404);

        $run = $line->run;
        abort_if($run === null, 404);

        $slip = $payslips->slip($line, $run);

        return Pdf::loadView('pdf.payroll.payslips', [
            'slips' => [$slip],
            'letterhead' => $payslips->letterhead($run),
            'title' => __('Payslip :no', ['no' => $slip['payslip_no'] ?? $line->staff_name]),
        ])->setPaper('a4')->stream($this->fileName($run, $slip['payslip_no'] ?? 'draft-'.$line->id));
    }

    public function run(PayrollRun $run, PayslipService $payslips, SchoolContext $context): Response
    {
        abort_unless(auth()->user()?->can('payroll.view'), 403);
        abort_unless($run->school_id === $context->schoolId(), 404);

        $slips = $payslips->slips($run);
        abort_if($slips === [], 404, __('This salary sheet has no staff on it.'));

        return Pdf::loadView('pdf.payroll.payslips', [
            'slips' => $slips,
            'letterhead' => $payslips->letterhead($run),
            'title' => __('Payslips — :month', ['month' => $run->label()]),
        ])->setPaper('a4')->stream($this->fileName($run, 'all'));
    }

    private function fileName(PayrollRun $run, string $suffix): string
    {
        return 'payslip-'.$run->period_start->format('Y-m').'-'.str_replace('/', '-', $suffix).'.pdf';
    }
}

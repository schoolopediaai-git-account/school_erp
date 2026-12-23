<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\PayslipDetailResource;
use App\Http\Resources\PayslipResource;
use App\Models\Payroll\PayrollLine;
use App\Models\Payroll\PayrollRun;
use App\Services\Payroll\PayslipService;
use App\Support\Access\StaffSelfScope;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Response;

/**
 * "My payslips" in the app (M16-15, payroll design §9, §11): the signed-in
 * staff member's own payslips, and nobody else's.
 *
 * **No ability, on purpose** - like /auth/profile. Being that staff member is
 * the permission; StaffSelfScope keeps every query to the token's own staff
 * record and to approved or paid sheets. Not even an admin reads another
 * person's payslip here: that is the web's job, behind payroll.view. A
 * payslip that is not theirs is a 404 - indistinguishable from one that does
 * not exist, so an id tells a curious colleague nothing.
 *
 * The figures and the PDF come from PayslipService and the same PDF view the
 * office prints from, so the phone and the paper never differ.
 */
class PayslipController extends Controller
{
    public function index(Request $request, StaffSelfScope $scope): AnonymousResourceCollection
    {
        $payslips = $scope->onPayslips(PayrollLine::query(), $request->user())
            ->with('run')
            ->orderByDesc(
                PayrollRun::query()->select('period_start')->whereColumn('payroll_runs.id', 'payroll_lines.run_id')
            )
            ->orderByDesc('id')
            ->paginate(min(max((int) $request->query('per_page', 24), 1), 100))
            ->withQueryString();

        return PayslipResource::collection($payslips);
    }

    public function show(Request $request, int $payslip, StaffSelfScope $scope): JsonResource
    {
        return new PayslipDetailResource($this->mine($request, $payslip, $scope));
    }

    public function pdf(Request $request, int $payslip, StaffSelfScope $scope, PayslipService $payslips): Response
    {
        $line = $this->mine($request, $payslip, $scope);
        $run = $line->run;
        $slip = $payslips->slip($line, $run);

        $pdf = Pdf::loadView('pdf.payroll.payslips', [
            'slips' => [$slip],
            'letterhead' => $payslips->letterhead($run),
            'title' => __('Payslip :no', ['no' => $slip['payslip_no'] ?? $line->staff_name]),
        ])->setPaper('a4')->output();

        $name = 'payslip-'.$run->period_start->format('Y-m').'-'.str_replace('/', '-', (string) ($slip['payslip_no'] ?? $line->id)).'.pdf';

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** One of this token's own payslips, or 404. */
    private function mine(Request $request, int $id, StaffSelfScope $scope): PayrollLine
    {
        /** @var PayrollLine $line */
        $line = $scope->onPayslips(PayrollLine::query(), $request->user())
            ->with(['run', 'components'])
            ->findOrFail($id);

        return $line;
    }
}

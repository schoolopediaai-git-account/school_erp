<?php

namespace App\Http\Controllers;

use App\Models\FeeDemand;
use App\Models\Student;
use App\Services\FeeDemandSlipService;
use App\Support\Context\SchoolContext;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * One student's fee demand slip from Student fees -> Fee dues, opened in a
 * tab of its own as the print view (owner, 2026-12-22). From the row's
 * Actions: every unpaid fee of the session, with ?late=1 (the Defaulters
 * view) only the late ones - what the row counts. From the open row's ticks:
 * ?ids=1,2 - only those instalments, and only this student's.
 */
class FeeDemandSlipController extends Controller
{
    public function __invoke(Request $request, Student $student, FeeDemandSlipService $service, SchoolContext $context): Response
    {
        $ids = FeeDemand::query()
            ->where('academic_session_id', $context->sessionId())
            ->where('student_id', $student->id)
            ->open()
            ->pluck('id')->map(fn ($id) => (int) $id)->all();

        if ($request->filled('ids')) {
            $ticked = array_map('intval', explode(',', (string) $request->query('ids')));
            $ids = array_values(array_intersect($ids, $ticked));
        }

        $slips = $service->slips($ids, lateOnly: $request->boolean('late'));

        abort_if($slips->isEmpty(), 404, __('Nothing is due for this student.'));

        return Pdf::loadView('pdf.fees.demand-slips', ['slips' => $slips])
            ->setPaper('a4', 'landscape')
            ->printView('fee-demand-slip-'.$student->admission_no.'-'.today()->format('Y-m-d').'.pdf');
    }
}

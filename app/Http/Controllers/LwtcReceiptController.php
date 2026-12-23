<?php

namespace App\Http\Controllers;

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\LwtcReceipt;
use App\Models\School;
use App\Services\LwtcService;
use App\Support\Printing\Letterhead;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;

/**
 * The printed receipt for money received from an LWTC student (Fees -> LWTC
 * students -> Receipts -> Print).
 *
 * Rendered on the server (ADR-005) from what was stored when the money was
 * taken. The receipt is found through the school scope on LwtcReceipt, so
 * another school's receipt is a 404, never a page. A cancelled receipt still
 * prints - with CANCELLED across it and the reason.
 */
class LwtcReceiptController extends Controller
{
    public function show(LwtcReceipt $receipt): Response
    {
        $user = auth()->user();
        abort_unless($user !== null && ($user->can('students.lwtc') || $user->can('fees.lwtc.collect')), 403);

        $receipt->load(['student', 'lwtcStudent', 'receivedBy', 'cancelledBy']);
        $student = $receipt->student;
        $enrollment = $this->enrollmentFor($receipt);
        $school = School::query()->find($receipt->school_id);
        // The company the receipt's money went into (multi-company plan §5.2).
        $heading = Letterhead::forLwtcReceipt($school, (int) $receipt->id, $receipt->student_id !== null ? (int) $receipt->student_id : null);

        return Pdf::loadView('pdf.lwtc-receipt', [
            'receipt' => $receipt,
            'student' => $student,
            'classLabel' => $enrollment?->schoolClass
                ? trim($enrollment->schoolClass->name.($enrollment->section ? ' · '.$enrollment->section->name : ''))
                : null,
            'father' => $student?->father?->name,
            'modeLabel' => app(LwtcService::class)->paymentModes()[$receipt->mode_code] ?? $receipt->mode_code,
            'school' => $school,
            'letterhead' => $heading['lines'],
            'letterheadName' => $heading['name'],
            'letterheadLogo' => $heading['logo'],
            'letterheadImage' => $heading['image'],
        ])->setPaper('a4')->stream('lwtc-receipt-'.str_replace('/', '-', (string) $receipt->receipt_no).'.pdf');
    }

    /**
     * The class printed is the one of the receipt's own session, never the
     * top bar's: a receipt reprinted next year must read as it did. A student
     * who left without a TC may have no enrolment in that session, so the
     * latest one before it stands in; an old receipt with no session falls
     * back to the student's latest enrolment.
     */
    private function enrollmentFor(LwtcReceipt $receipt): ?Enrollment
    {
        if ($receipt->student_id === null) {
            return null;
        }

        $sessionId = $receipt->academic_session_id;
        $startsOn = $sessionId !== null ? AcademicSession::query()->whereKey($sessionId)->value('starts_on') : null;

        /** @var Enrollment|null */
        return Enrollment::query()
            ->with(['schoolClass', 'section'])
            ->join('academic_sessions as lwtc_session', 'lwtc_session.id', '=', 'enrollments.academic_session_id')
            ->where('enrollments.student_id', $receipt->student_id)
            ->when($startsOn !== null, fn ($q) => $q->where('lwtc_session.starts_on', '<=', $startsOn))
            ->orderByRaw('enrollments.academic_session_id = ? DESC', [(int) $sessionId])
            ->orderByDesc('lwtc_session.starts_on')
            ->select('enrollments.*')
            ->first();
    }
}

<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\TransferCertificateRequest;
use App\Http\Resources\TransferCertificateResource;
use App\Models\Student;
use App\Models\TransferCertificate;
use App\Services\TransferCertificateService;
use App\Support\Access\TeachingScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Transfer certificates over the API (M14-02, ADR-002): the register,
 * preparing, correcting, issuing, cancelling and the PDF. Every rule is
 * TransferCertificateService's - the one the screen calls - so the dues
 * check, the numbering and the freeze hold here exactly as there.
 *
 * A teacher given the page sees only their own class-sections' TCs
 * (TeachingScope, through the service).
 */
class TransferCertificateController extends Controller
{
    public function index(Request $request, TransferCertificateService $tcs): AnonymousResourceCollection
    {
        $status = strtoupper((string) $request->query('status', ''));
        $term = trim((string) $request->query('q', ''));
        $class = trim((string) $request->query('class', ''));

        $page = $tcs->visibleTo($request->user())
            ->with(['student', 'schoolClass', 'section'])
            ->when(in_array($status, TransferCertificate::STATUSES, true), fn ($q) => $q->where('status', $status))
            ->when($class !== '', fn ($q) => $q->whereHas('schoolClass', fn ($c) => $c->where('code', $class)))
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('number', 'like', '%'.$term.'%')
                ->orWhereHas('student', fn ($s) => $s->withTrashed()->search($term))))
            ->orderByRaw("CASE status WHEN 'DRAFT' THEN 0 ELSE 1 END")
            ->orderByDesc('serial')
            ->orderByDesc('id')
            ->paginate(min(100, max(1, (int) $request->query('per_page', 25))));

        return TransferCertificateResource::collection($page);
    }

    public function show(Request $request, TransferCertificate $transferCertificate, TransferCertificateService $tcs): TransferCertificateResource
    {
        abort_unless($tcs->allows($request->user(), $transferCertificate), 403);

        return new TransferCertificateResource($transferCertificate->load(['student', 'schoolClass', 'section']));
    }

    /** Prepare a student's TC - or hand back the draft they already have. */
    public function store(Request $request, Student $student, TransferCertificateService $tcs): JsonResponse
    {
        app(TeachingScope::class)->authorizeStudent($request->user(), $student);

        $tc = $tcs->prepare($student, $request->user());

        return (new TransferCertificateResource($tc->load(['student', 'schoolClass', 'section'])))
            ->response()
            ->setStatusCode($tc->wasRecentlyCreated ? 201 : 200);
    }

    /** Keep corrections on a draft. */
    public function update(TransferCertificateRequest $request, TransferCertificate $transferCertificate, TransferCertificateService $tcs): TransferCertificateResource
    {
        abort_unless($tcs->allows($request->user(), $transferCertificate), 403);

        $saved = $tcs->saveDraft($transferCertificate, (array) $request->input('values'));

        return new TransferCertificateResource($saved->load(['student', 'schoolClass', 'section']));
    }

    public function issue(TransferCertificateRequest $request, TransferCertificate $transferCertificate, TransferCertificateService $tcs): TransferCertificateResource
    {
        abort_unless($tcs->allows($request->user(), $transferCertificate), 403);

        $issued = $tcs->issue($transferCertificate, (array) $request->input('values'), $request->user(), $request->input('override_reason'));

        return new TransferCertificateResource($issued->load(['student', 'schoolClass', 'section']));
    }

    public function cancel(Request $request, TransferCertificate $transferCertificate, TransferCertificateService $tcs): TransferCertificateResource
    {
        abort_unless($tcs->allows($request->user(), $transferCertificate), 403);
        $request->validate(['reason' => ['required', 'string', 'max:300']]);

        $cancelled = $tcs->cancel($transferCertificate, (string) $request->input('reason'), $request->user());

        return new TransferCertificateResource($cancelled->load(['student', 'schoolClass', 'section']));
    }

    /** The PDF: an issued TC's kept file, byte for byte; a draft's preview. */
    public function pdf(Request $request, TransferCertificate $transferCertificate, TransferCertificateService $tcs): Response
    {
        abort_unless($tcs->allows($request->user(), $transferCertificate), 403);

        return response($tcs->printFor($transferCertificate, $request->user()), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="tc-'.($transferCertificate->number ?? 'draft').'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}

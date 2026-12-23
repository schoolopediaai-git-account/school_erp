<?php

namespace App\Http\Controllers;

use App\Exceptions\DomainRefusal;
use App\Models\AdmissionDocument;
use App\Services\AdmissionPdfService;
use App\Services\AdmissionSettingsService;
use App\Services\OnlineAdmissionService;
use App\Support\Admissions\AdmissionDocumentRules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * The public pages of Online Admission (ADR-006: plain Blade on the public
 * layout; only the form itself is Livewire). No login: an applicant is known
 * by the application in their browser session, which only the resume link or
 * the application number + date of birth put there.
 */
class PublicAdmissionController extends Controller
{
    public function __construct(private readonly OnlineAdmissionService $online) {}

    /** Open or closed, the classes, what to keep ready, and the ways back in. */
    public function landing(AdmissionSettingsService $settings, AdmissionDocumentRules $documents): View
    {
        return view('admissions.landing', [
            'setting' => $settings->current(),
            'session' => $settings->session(),
            'accepting' => $settings->isAccepting(),
            'closedReason' => $settings->closedReason(),
            'classes' => $settings->openClasses(),
            'documents' => $documents->forApplication([]),
            'current' => $this->online->fromSession(),
        ]);
    }

    /** The secret link: straight back to the application. */
    public function resumeLink(string $token): RedirectResponse
    {
        $application = $this->online->findByToken($token);

        if (! $application) {
            return redirect()->route('admission.landing')->withErrors(['resume' => __('That link does not open an application. Check it, or use the application number and date of birth.')]);
        }

        $this->online->remember($application);

        return $application->isDraft()
            ? redirect()->route('admission.apply')
            : redirect()->route('admission.status');
    }

    /** Application number + the child's date of birth. Rate limited in the service. */
    public function resumeLookup(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'application_no' => ['required', 'string', 'max:30'],
            'dob' => ['required', 'date'],
        ], [], ['application_no' => __('application number'), 'dob' => __('date of birth')]);

        try {
            $application = $this->online->findByNumberAndDob($data['application_no'], $data['dob'], $request->ip());
        } catch (DomainRefusal $refusal) {
            return back()->withErrors(['resume' => $refusal->getMessage()])->withInput();
        }

        if (! $application) {
            return back()->withErrors(['resume' => __('No application matches that number and date of birth.')])->withInput();
        }

        $this->online->remember($application);

        return $application->isDraft()
            ? redirect()->route('admission.apply')
            : redirect()->route('admission.status');
    }

    public function status(): View|RedirectResponse
    {
        $application = $this->online->fromSession();

        if (! $application) {
            return redirect()->route('admission.landing');
        }

        return view('admissions.status', [
            'application' => $application->load('schoolClass'),
            'missing' => $application->isDraft() ? $this->online->missingDocuments($application) : [],
        ]);
    }

    public function acknowledgement(AdmissionPdfService $pdfs): Response
    {
        $application = $this->online->fromSession();

        abort_unless($application && ! $application->isDraft(), 404);

        return $this->pdf($pdfs->acknowledgement($application), 'acknowledgement-'.$application->application_no);
    }

    /** The blank paper form: the same fields, printed. */
    public function paperForm(AdmissionPdfService $pdfs): Response
    {
        return $this->pdf($pdfs->blankForm(), 'admission-form');
    }

    /** A thumbnail of the applicant's own upload - only theirs. */
    public function document(AdmissionDocument $document): Response
    {
        $application = $this->online->fromSession();

        abort_unless($application && $document->admission_application_id === $application->id, 404);

        $disk = Storage::disk($document->disk);
        abort_unless($disk->exists($document->path), 404);

        return $disk->response($document->path, $document->original_name, [
            'Content-Type' => $document->mime,
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** "Not your application?" - start again on this browser. */
    public function leave(): RedirectResponse
    {
        $this->online->forgetSession();

        return redirect()->route('admission.landing');
    }

    private function pdf(string $bytes, string $name): Response
    {
        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$name.'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}

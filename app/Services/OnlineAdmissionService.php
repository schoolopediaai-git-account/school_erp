<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Http\Requests\StudentRequest;
use App\Models\AcademicSession;
use App\Models\AdmissionApplication;
use App\Models\AdmissionDocument;
use App\Support\Admissions\AdmissionDocumentRules;
use App\Support\Admissions\AdmissionFormCatalogue;
use App\Support\Admissions\TurnstileVerifier;
use App\Support\Files\UploadHandler;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The applicant's side of Online Admission (M27-02, M27-03): start an
 * application, save it step by step, attach documents, submit it, and find
 * it again. The public form calls this; it holds no rule of its own.
 *
 * Protection on the public form, as agreed with the school: Cloudflare
 * Turnstile on start and submit (TurnstileVerifier), rate limits per IP and
 * per mobile number, a honeypot field, and a secret resume link - no OTP.
 */
class OnlineAdmissionService
{
    /** The application number series (DocumentNumberService), one per session. */
    public const SERIES = 'ADM_APP';

    /** Where the public form keeps the application it is working on. */
    public const SESSION_KEY = 'admission.application_id';

    public function __construct(
        private readonly AdmissionSettingsService $settings,
        private readonly AdmissionFormCatalogue $form,
        private readonly AdmissionDocumentRules $documents,
        private readonly DocumentNumberService $numbers,
        private readonly TurnstileVerifier $turnstile,
        private readonly UploadHandler $uploads,
    ) {}

    /**
     * Start an application from the first step's answers. Returns it with
     * the resume secret - shown to the applicant once, stored only as a hash.
     *
     * @param  array<string, mixed>  $data  the first step, already validated
     * @return array{0: AdmissionApplication, 1: string}
     *
     * @throws DomainRefusal
     */
    public function start(array $data, ?string $turnstileToken, ?string $ip, ?string $honeypot = null): array
    {
        // A person never fills a field they cannot see.
        if (filled($honeypot)) {
            throw new DomainRefusal(__('The application could not be started. Reload the page and try again.'));
        }

        if (! $this->settings->isAccepting()) {
            throw new DomainRefusal($this->settings->closedReason() ?? __('Admissions are closed at the moment.'));
        }

        $this->guardClassIsOpen($data['school_class_id'] ?? null);

        $mobile = (string) ($data['contact_mobile'] ?? '');
        $limits = config('admissions.limits');

        $ipKey = 'admission-start:ip:'.($ip ?? 'none');
        $mobileKey = 'admission-start:mobile:'.$mobile;

        if (RateLimiter::tooManyAttempts($ipKey, (int) $limits['start_per_ip_per_hour'])
            || RateLimiter::tooManyAttempts($mobileKey, (int) $limits['start_per_mobile_per_day'])) {
            throw new DomainRefusal(__('Too many applications have been started from here. If you already started one, open it with its resume link, or with the application number and the child’s date of birth.'));
        }

        if (! $this->turnstile->passes($turnstileToken, $ip)) {
            throw DomainRefusal::forField('turnstile', __('The security check did not pass. Tick it again and continue.'));
        }

        RateLimiter::hit($ipKey, 3600);
        RateLimiter::hit($mobileKey, 86400);

        $session = $this->settings->session();
        $token = Str::random(40);

        $application = DB::transaction(function () use ($data, $session, $token, $ip) {
            $serial = $this->numbers->next(self::SERIES, $session->id);

            $application = new AdmissionApplication([
                'academic_session_id' => $session->id,
                'serial' => $serial,
                'application_no' => self::formatNumber($session, $serial),
                'source' => AdmissionApplication::ONLINE,
                'status' => AdmissionApplication::DRAFT,
                'resume_token_hash' => self::hash($token),
                'data' => array_merge($this->form->blank(), $this->clean($data)),
                'step' => 2,
                'ip' => $ip,
            ]);

            $this->copyColumns($application);
            $application->save();

            return $application;
        });

        return [$application, $token];
    }

    /**
     * Keep a step's answers. Autosave calls this too, with whatever is typed
     * so far - nothing is checked until the step is left or the application
     * submitted, so a half-typed field is never lost.
     *
     * @param  array<string, mixed>  $data
     */
    public function save(AdmissionApplication $application, array $data, ?int $step = null): AdmissionApplication
    {
        $this->guardEditable($application);

        $application->data = array_merge($application->data ?? [], $this->clean($data));

        if ($step !== null) {
            $application->step = max(1, min(8, $step));
        }

        $this->copyColumns($application);
        $application->save();

        return $application;
    }

    /**
     * Attach a document of one type, replacing the one before it. Images of
     * any kind become WebP (UploadHandler); a PDF must be 1 MB or less, and
     * the photographs must be images.
     *
     * @param  bool  $byStaff  staff attach to any application still undecided, with no hourly cap
     *
     * @throws DomainRefusal
     */
    public function attachDocument(AdmissionApplication $application, string $code, UploadedFile $file, ?int $userId = null, bool $byStaff = false): AdmissionDocument
    {
        if ($byStaff ? $application->isDecided() : ! $application->isDraft()) {
            throw new DomainRefusal(__('This application can no longer be changed.'));
        }

        if (! in_array($code, $this->documents->codes($application->documentRulesAsSent()), true)) {
            throw DomainRefusal::forField('documents.'.$code, __('That is not a document this application asks for.'));
        }

        $this->checkFile($code, $file);

        if (! $byStaff) {
            $key = 'admission-upload:'.$application->id;

            if (RateLimiter::tooManyAttempts($key, (int) config('admissions.limits.uploads_per_hour'))) {
                throw DomainRefusal::forField('documents.'.$code, __('Too many uploads in the last hour. Wait a while and try again.'));
            }

            RateLimiter::hit($key, 3600);
        }

        $stored = $this->uploads->store($file, "admissions/{$application->id}/documents");

        return DB::transaction(function () use ($application, $code, $stored, $userId) {
            // One live document a type: the new one replaces the old, whose
            // file stays on disk like every removed document's.
            $application->documents()->get()
                ->filter(fn (AdmissionDocument $doc) => $doc->type === $code)
                ->each->delete();

            return AdmissionDocument::create($stored->toArray() + [
                'school_id' => $application->school_id,
                'admission_application_id' => $application->id,
                'type' => $code,
                'uploaded_by' => $userId,
            ]);
        });
    }

    /**
     * A PDF of at most 1 MB, an image of at most 5 MB, the photographs images
     * only - checked on the bytes, before anything is stored.
     *
     * @throws DomainRefusal
     */
    public function checkFile(string $code, UploadedFile $file): void
    {
        $field = 'documents.'.$code;
        $mime = $file->getMimeType() ?: 'application/octet-stream';
        $kb = (int) ceil(($file->getSize() ?: 0) / 1024);

        if ($mime === 'application/pdf') {
            if ($this->documents->isImagesOnly($code)) {
                throw DomainRefusal::forField($field, __('This has to be a photograph - upload a JPG or PNG image, not a PDF.'));
            }

            if ($kb > (int) config('admissions.pdf_max_kb')) {
                throw DomainRefusal::forField($field, __('This PDF is :size. A PDF can be at most 1 MB - scan it at a lower resolution, or upload a photo of it instead.', [
                    'size' => self::size($file->getSize() ?: 0),
                ]));
            }

            return;
        }

        if (str_starts_with($mime, 'image/')) {
            if ($kb > (int) config('admissions.image_max_kb')) {
                throw DomainRefusal::forField($field, __('This image is :size. An image can be at most 5 MB.', ['size' => self::size($file->getSize() ?: 0)]));
            }

            return;
        }

        throw DomainRefusal::forField($field, __('Upload a photo (JPG, PNG, WebP) or a PDF.'));
    }

    public function removeDocument(AdmissionApplication $application, int $documentId, bool $byStaff = false): void
    {
        if ($byStaff ? $application->isDecided() : ! $application->isDraft()) {
            throw new DomainRefusal(__('This application can no longer be changed.'));
        }

        // Soft delete: the record and its file stay.
        $application->documents()->whereKey($documentId)->firstOrFail()->delete();
    }

    /**
     * The required documents this application still lacks - by today's
     * rules while a draft, by the rules it was sent under once sent.
     *
     * @return array<string, string> code => label
     */
    public function missingDocuments(AdmissionApplication $application): array
    {
        $attached = $application->documents()->get()->map(fn (AdmissionDocument $doc) => (string) $doc->type)->all();

        return $this->documents->missing($application->data ?? [], $attached, $application->documentRulesAsSent());
    }

    /**
     * Send the application: every answer checked with the full rules, every
     * required document attached, then locked.
     *
     * @throws ValidationException|DomainRefusal
     */
    public function submit(AdmissionApplication $application, ?string $turnstileToken, ?string $ip): AdmissionApplication
    {
        $this->guardEditable($application);

        if (! $this->settings->isAccepting()) {
            throw new DomainRefusal(($this->settings->closedReason() ?? __('Admissions are closed at the moment.')).' '.__('Your application is saved, but it cannot be submitted.'));
        }

        $data = $application->data ?? [];

        Validator::make(
            StudentRequest::withEmergencyFromParent($data),
            $this->form->rules('public', '', $data),
            $this->form->messages(),
            $this->form->attributes(),
        )->validate();

        if (($missing = $this->missingDocuments($application)) !== []) {
            throw DomainRefusal::forField('documents', __('Upload these before submitting: :list.', ['list' => implode(', ', $missing)]));
        }

        if (! $this->turnstile->passes($turnstileToken, $ip)) {
            throw DomainRefusal::forField('turnstile', __('The security check did not pass. Tick it again and submit.'));
        }

        return DB::transaction(function () use ($application) {
            $fresh = AdmissionApplication::query()->lockForUpdate()->findOrFail($application->id);
            $this->guardEditable($fresh);

            $fresh->forceFill([
                'status' => AdmissionApplication::SUBMITTED,
                'submitted_at' => now(),
                // The document rules it was checked against, kept so a
                // document the school makes required later never blocks it.
                'document_rules' => $this->documents->snapshot(),
                'data' => StudentRequest::withEmergencyFromParent($fresh->data ?? []),
            ])->save();

            return $fresh;
        });
    }

    // ------------------------------------------------------------ finding it again

    public function findByToken(string $token): ?AdmissionApplication
    {
        if (strlen($token) < 20) {
            return null;
        }

        return AdmissionApplication::query()->where('resume_token_hash', self::hash($token))->first();
    }

    /**
     * The application number and the child's date of birth, together. Rate
     * limited per IP address: a guess costs a try, and five a ten minutes.
     *
     * @throws DomainRefusal when the limit is reached
     */
    public function findByNumberAndDob(string $number, string $dob, ?string $ip): ?AdmissionApplication
    {
        $key = 'admission-resume:'.($ip ?? 'none');

        if (RateLimiter::tooManyAttempts($key, (int) config('admissions.limits.resume_per_ip'))) {
            throw new DomainRefusal(__('Too many tries. Wait :minutes minutes and try again.', [
                'minutes' => max(1, (int) ceil(RateLimiter::availableIn($key) / 60)),
            ]));
        }

        RateLimiter::hit($key, 600);

        try {
            $date = Carbon::parse($dob)->toDateString();
        } catch (\Throwable) {
            return null;
        }

        return AdmissionApplication::query()
            ->where('application_no', strtoupper(trim($number)))
            ->where('source', AdmissionApplication::ONLINE)
            ->whereDate('dob', $date)
            ->first();
    }

    /** The application this browser is working on, if any. */
    public function fromSession(): ?AdmissionApplication
    {
        $id = session(self::SESSION_KEY);

        return $id ? AdmissionApplication::query()->find($id) : null;
    }

    public function remember(AdmissionApplication $application): void
    {
        session()->put(self::SESSION_KEY, $application->id);
    }

    public function forgetSession(): void
    {
        session()->forget(self::SESSION_KEY);
    }

    // ------------------------------------------------------------ helpers

    /** APP-2027-00042: the session's first year and a running number. */
    public static function formatNumber(AcademicSession $session, int $serial): string
    {
        return 'APP-'.($session->starts_on?->format('Y') ?? now()->format('Y')).'-'.str_pad((string) $serial, 5, '0', STR_PAD_LEFT);
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function size(int $bytes): string
    {
        return $bytes >= 1048576
            ? number_format($bytes / 1048576, 1).' MB'
            : number_format(max(1, (int) round($bytes / 1024))).' KB';
    }

    /** @throws DomainRefusal */
    private function guardEditable(AdmissionApplication $application): void
    {
        if (! $application->isDraft()) {
            throw new DomainRefusal(__('This application has been submitted and can no longer be changed.'));
        }
    }

    /** @throws DomainRefusal */
    private function guardClassIsOpen(mixed $classId): void
    {
        if (! in_array((int) $classId, $this->settings->openClassIds(), true)) {
            throw DomainRefusal::forField('school_class_id', __('Applications are not open for that class. Pick one of the classes listed.'));
        }
    }

    /**
     * Only the form's own keys, trimmed; an empty string is stored as null.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function clean(array $data): array
    {
        $known = array_flip([...array_keys($this->form->fields()), 'sibling_ids']);
        $out = [];

        foreach (array_intersect_key($data, $known) as $key => $value) {
            if (is_string($value)) {
                $value = trim($value);
                $value = $value === '' ? null : $value;
            }

            $out[$key] = $value;
        }

        return $out;
    }

    /** The register's copies of the answers. */
    private function copyColumns(AdmissionApplication $application): void
    {
        $data = $application->data ?? [];

        $dob = null;

        if (! empty($data['dob'])) {
            try {
                $dob = Carbon::parse($data['dob'])->toDateString();
            } catch (\Throwable) {
                $dob = null;
            }
        }

        $application->fill([
            'school_class_id' => ! empty($data['school_class_id']) ? (int) $data['school_class_id'] : null,
            'section_id' => ! empty($data['section_id']) ? (int) $data['section_id'] : null,
            'first_name' => isset($data['first_name']) ? Str::limit((string) $data['first_name'], 60, '') : null,
            'last_name' => isset($data['last_name']) ? Str::limit((string) $data['last_name'], 60, '') : null,
            'dob' => $dob,
            'contact_mobile' => isset($data['contact_mobile']) ? substr((string) preg_replace('/\D/', '', (string) $data['contact_mobile']), 0, 10) : null,
        ]);
    }

    /**
     * For staff: the same copies, after they change the answers.
     *
     * @internal ApplicationConversionService
     */
    public function refreshColumns(AdmissionApplication $application): void
    {
        $this->copyColumns($application);
    }
}

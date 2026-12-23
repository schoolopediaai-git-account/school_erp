<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Http\Requests\StudentRequest;
use App\Jobs\ReadAdmissionScan;
use App\Models\AdmissionApplication;
use App\Models\AdmissionScanPage;
use App\Support\Admissions\AdmissionDocumentRules;
use App\Support\Admissions\AdmissionFormCatalogue;
use App\Support\Admissions\Reading\AdmissionFormReader;
use App\Support\Admissions\Reading\ReadResult;
use App\Support\Admissions\Reading\ScanFile;
use App\Support\Admissions\Reading\ScanReadFailed;
use App\Support\Context\SchoolContext;
use App\Support\Files\UploadHandler;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

/**
 * The paper path of Online Admission: a scanned form becomes an application
 * that staff check - never a student straight away.
 *
 *   1. createFromScan()  stores the pages (UploadHandler, private disk) and
 *                        makes an OFFLINE application, status NEEDS_REVIEW;
 *   2. the ReadAdmissionScan job calls read(), which hands the pages to the
 *      AdmissionFormReader (Claude), checks every value it returns against
 *      the form's own rules, and flags each field staff must look at: read
 *      with less than high confidence, unreadable, or failing a rule;
 *   3. staff confirm or correct each flagged field on the review screen, and
 *      only then can they approve (ApplicationConversionService).
 *
 * With no API key the scan is still stored and the application still made,
 * empty, for staff to type in from the paper (scan_status NOT_CONFIGURED).
 * A failed read keeps the scan and says why; "Try again" queues it again.
 */
class ScanExtractionService
{
    public function __construct(
        private readonly AdmissionFormReader $reader,
        private readonly AdmissionFormCatalogue $form,
        private readonly AdmissionSettingsService $settings,
        private readonly DocumentNumberService $numbers,
        private readonly UploadHandler $uploads,
        private readonly SchoolContext $context,
    ) {}

    public function isConfigured(): bool
    {
        return $this->reader->isConfigured();
    }

    /**
     * $onProgress($done, $total, $phase) as it goes, for a progress bar:
     * phase "check" (files checked), "save" (pages saved), "read" (the read
     * put on the queue - on the sync driver it runs right then). Null does
     * nothing.
     *
     * @param  list<UploadedFile>  $files  one PDF or several page images, in page order
     * @param  (callable(int, ?int=, ?string=): void)|null  $onProgress
     *
     * @throws DomainRefusal
     */
    public function createFromScan(array $files, ?int $userId = null, ?callable $onProgress = null): AdmissionApplication
    {
        $this->checkFiles($files);
        $count = count($files);

        if ($onProgress !== null) {
            $onProgress($count, $count, 'check');
        }

        $session = $this->settings->session() ?? $this->context->session();

        if ($session === null) {
            throw new DomainRefusal(__('There is no academic session to admit into. Choose one on Admission settings.'));
        }

        $configured = $this->isConfigured();

        $application = DB::transaction(function () use ($files, $userId, $session, $configured, $count, $onProgress) {
            $serial = $this->numbers->next(OnlineAdmissionService::SERIES, $session->id);

            $application = AdmissionApplication::create([
                'academic_session_id' => $session->id,
                'serial' => $serial,
                'application_no' => OnlineAdmissionService::formatNumber($session, $serial),
                'source' => AdmissionApplication::OFFLINE,
                'status' => AdmissionApplication::NEEDS_REVIEW,
                'data' => $this->form->blank(),
                // The document rules the paper form was handed in under.
                'document_rules' => app(AdmissionDocumentRules::class)->snapshot(),
                'step' => 1,
                'created_by' => $userId,
                'scan_status' => $configured ? AdmissionApplication::SCAN_QUEUED : AdmissionApplication::SCAN_NOT_CONFIGURED,
            ]);

            if ($onProgress !== null) {
                $onProgress(0, $count, 'save');
            }

            foreach (array_values($files) as $position => $file) {
                $stored = $this->uploads->store($file, "admissions/{$application->id}/scan");

                AdmissionScanPage::create([
                    'school_id' => $application->school_id,
                    'admission_application_id' => $application->id,
                    'position' => $position + 1,
                    'disk' => $stored->disk,
                    'path' => $stored->path,
                    'mime' => $stored->mime,
                    'bytes' => $stored->bytes,
                    'original_name' => $stored->originalName,
                    'original_bytes' => $stored->originalBytes,
                    'uploaded_by' => $userId,
                ]);

                if ($onProgress !== null) {
                    $onProgress($position + 1, $count, 'save');
                }
            }

            return $application;
        });

        if ($configured) {
            if ($onProgress !== null) {
                $onProgress(0, 0, 'read'); // total 0: a step with nothing to count
            }

            $this->dispatch($application);
        }

        return $application->fresh();
    }

    /**
     * Scans only: a PDF of up to 10 MB (a whole form in one file) or images.
     * The 1 MB PDF limit is for an applicant's own documents.
     *
     * @param  list<UploadedFile>  $files
     *
     * @throws DomainRefusal
     */
    public function checkFiles(array $files): void
    {
        if ($files === []) {
            throw DomainRefusal::forField('scans', __('Choose the scanned pages to upload.'));
        }

        if (count($files) > (int) config('admissions.scan_max_files')) {
            throw DomainRefusal::forField('scans', __('Upload at most :n files for one form. A multi-page PDF counts as one.', ['n' => config('admissions.scan_max_files')]));
        }

        foreach ($files as $file) {
            $mime = $file->getMimeType() ?: '';

            if ($mime !== 'application/pdf' && ! str_starts_with($mime, 'image/')) {
                throw DomainRefusal::forField('scans', __(':name is not a PDF or an image.', ['name' => $file->getClientOriginalName()]));
            }

            if (($file->getSize() ?: 0) > (int) config('admissions.scan_max_kb') * 1024) {
                throw DomainRefusal::forField('scans', __(':name is :size. A scan can be at most 10 MB a file.', [
                    'name' => $file->getClientOriginalName(),
                    'size' => OnlineAdmissionService::size($file->getSize() ?: 0),
                ]));
            }
        }
    }

    /**
     * Put the read on the queue. After the transaction commits, so the job
     * never looks for a row that is not there yet. On the sync driver the job
     * runs right here; a failure it records on the row is not a failure of
     * the upload, so it is not thrown on.
     */
    public function dispatch(AdmissionApplication $application): void
    {
        try {
            ReadAdmissionScan::dispatch($application->id)->afterCommit();
        } catch (Throwable $e) {
            report($e);
            $this->markFailed($application->fresh() ?? $application, __('Reading the scan failed. Try again.'));
        }
    }

    /**
     * Read the scan and store what was found. Called by the job.
     *
     * @throws ScanReadFailed
     */
    public function read(AdmissionApplication $application): AdmissionApplication
    {
        if ($application->status !== AdmissionApplication::NEEDS_REVIEW) {
            return $application;
        }

        $application->forceFill([
            'scan_status' => AdmissionApplication::SCAN_READING,
            'scan_attempts' => $application->scan_attempts + 1,
        ])->save();

        $pages = $application->scanPages()->get()->map(function (AdmissionScanPage $page) {
            $disk = Storage::disk($page->disk);

            if (! $disk->exists($page->path)) {
                throw new ScanReadFailed(__('A scanned page is missing from storage. Upload the scan again.'));
            }

            return new ScanFile($page->mime, (string) $disk->get($page->path));
        })->all();

        return $this->apply($application, $this->reader->read($pages));
    }

    /**
     * What the reader found, checked. Every value goes through the form's own
     * rules; a field is flagged for staff when it was read with less than
     * high confidence, could not be read, or fails a rule. Nothing is
     * dropped: a value that fails is kept, flagged, for staff to correct.
     */
    public function apply(AdmissionApplication $application, ReadResult $result): AdmissionApplication
    {
        $values = $this->form->fromReader($result->fields);
        $data = StudentRequest::withEmergencyFromParent(array_merge($this->form->blank(), array_filter($values, fn ($v) => $v !== null)));

        $flags = [];

        foreach ($this->form->readerFields() as $key) {
            $read = $result->fields[$key] ?? ['value' => '', 'confidence' => 'low', 'note' => ''];
            $value = trim((string) $read['value']);
            $note = trim((string) ($read['note'] ?? ''));

            if ($value !== '' && $read['confidence'] !== 'high') {
                $flags[$key] = ['reason' => $read['confidence'], 'message' => $note !== '' ? $note : ($read['confidence'] === 'low' ? __('Read with low confidence') : __('Read with medium confidence'))];
            } elseif ($value === '' && $note !== '') {
                $flags[$key] = ['reason' => 'unreadable', 'message' => $note];
            }
        }

        foreach ($this->failures($data) as $key => $message) {
            $flags[$key] = ['reason' => 'invalid', 'message' => $message];
        }

        $application->forceFill([
            'data' => $data,
            'extraction' => $result->fields,
            'flags' => $flags,
            'confirmed' => [],
            'ai_raw' => $result->raw,
            'ai_model' => $result->model ? Str::limit($result->model, 60, '') : null,
            'ai_input_tokens' => $result->inputTokens,
            'ai_output_tokens' => $result->outputTokens,
            'scan_status' => AdmissionApplication::SCAN_DONE,
            'scan_error' => null,
            'read_at' => now(),
        ]);

        app(OnlineAdmissionService::class)->refreshColumns($application);
        $application->save();

        return $application;
    }

    /**
     * The fields of these answers that fail the form's rules - the reader's
     * fields only; the office fields are the school's to fill in later.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string> field => first message
     */
    public function failures(array $data): array
    {
        $rules = array_intersect_key($this->form->rules('staff', '', $data), array_flip($this->form->readerFields()));

        $validator = Validator::make($data, $rules, $this->form->messages(), $this->form->attributes());

        $out = [];

        foreach ($validator->errors()->messages() as $key => $messages) {
            $out[$key] = $messages[0];
        }

        return $out;
    }

    /** A retryable failure the queue will try again: the row says so meanwhile. */
    public function markRetrying(AdmissionApplication $application, string $message): void
    {
        $application->forceFill([
            'scan_status' => AdmissionApplication::SCAN_QUEUED,
            'scan_error' => Str::limit($message, 480),
        ])->save();
    }

    public function markFailed(AdmissionApplication $application, string $message): void
    {
        $application->forceFill([
            'scan_status' => AdmissionApplication::SCAN_FAILED,
            'scan_error' => Str::limit($message, 480),
        ])->save();
    }

    /**
     * "Try again" on a failed read. The scan was never lost; it is read again.
     *
     * @throws DomainRefusal
     */
    public function retry(AdmissionApplication $application): AdmissionApplication
    {
        if ($application->status !== AdmissionApplication::NEEDS_REVIEW
            || ! in_array($application->scan_status, [AdmissionApplication::SCAN_FAILED, AdmissionApplication::SCAN_NOT_CONFIGURED], true)) {
            throw new DomainRefusal(__('Only a scan whose reading failed can be tried again.'));
        }

        if (! $this->isConfigured()) {
            throw new DomainRefusal(__('Reading scans with AI is not set up on this server. Type the form in by hand.'));
        }

        $application->forceFill(['scan_status' => AdmissionApplication::SCAN_QUEUED, 'scan_error' => null])->save();
        $this->dispatch($application);

        return $application->fresh();
    }
}

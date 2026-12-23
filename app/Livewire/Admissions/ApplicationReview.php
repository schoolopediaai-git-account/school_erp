<?php

namespace App\Livewire\Admissions;

use App\Exceptions\DomainRefusal;
use App\Http\Controllers\AdmissionFileController;
use App\Http\Requests\StudentRequest;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Concerns\ReportsProgress;
use App\Livewire\Concerns\ShowsScanReading;
use App\Models\AdmissionApplication;
use App\Models\AdmissionDocument;
use App\Models\Family;
use App\Models\Student;
use App\Services\ApplicationConversionService;
use App\Services\OnlineAdmissionService;
use App\Services\ScanExtractionService;
use App\Services\StudentService;
use App\Support\Access\ParentScope;
use App\Support\Admissions\AdmissionDocumentRules;
use App\Support\Admissions\AdmissionFormCatalogue;
use App\Support\Queue\WebQueueRunner;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * One application, checked by staff (M27-08). Thin (ADR-002): the answers,
 * the flags, and calls to ApplicationConversionService.
 *
 * Every field is editable. A scanned form shows its pages beside the fields,
 * each field the reader was not sure of - or that fails a rule - is marked,
 * and Approve stays shut until every one of them has been confirmed or
 * corrected. Approving makes the student in one transaction.
 *
 * Approve shows its steps on the busy cover (ReportsProgress): saving the
 * answers, checking the form, admitting the student, copying the documents
 * one by one. Reject, Try again and a document upload are one quick step
 * each and keep the plain cover.
 */
class ApplicationReview extends Component
{
    use InteractsWithToasts, ReportsProgress, ShowsScanReading, WithFileUploads;

    #[Locked]
    public int $applicationId;

    /** @var array<string, mixed> */
    public array $form = [];

    /** Staff uploads, keyed by document type code. */
    public array $files = [];

    public bool $rejecting = false;

    public string $rejectReason = '';

    public bool $confirmingApprove = false;

    public string $siblingSearch = '';

    public bool $siblingSearched = false;

    public function mount(AdmissionApplication $application, ApplicationConversionService $conversion): void
    {
        abort_if(app(ParentScope::class)->isParent(auth()->user()), 403);
        abort_unless(Gate::allows('admissions.applications'), 403);

        $this->applicationId = $application->id;
        $this->form = $application->isDecided() || $application->isDraft()
            ? ($application->data ?? [])
            : $conversion->approvalData($application);

        // What the applicant said about a brother or sister, ready to search.
        $this->siblingSearch = (string) ($this->form['sibling_admission_no'] ?? '');
    }

    private function application(): AdmissionApplication
    {
        return AdmissionApplication::query()->findOrFail($this->applicationId);
    }

    private function catalogue(): AdmissionFormCatalogue
    {
        return app(AdmissionFormCatalogue::class);
    }

    /**
     * The flags still open once this screen's unsaved edits count: a field
     * staff changed has been looked at.
     *
     * @return array<string, array{reason: string, message: string}>
     */
    public function pendingFlags(): array
    {
        $application = $this->application();
        $saved = $application->data ?? [];

        return array_filter(
            $application->openFlags(),
            fn ($flag, $field) => (string) $this->plain($saved[$field] ?? null) === (string) $this->plain($this->form[$field] ?? null),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /** A new class brings its own sections; the old choice is dropped. */
    public function updatedForm(mixed $value, ?string $key = null): void
    {
        if ($key === 'school_class_id') {
            $this->form['section_id'] = null;
        }
    }

    private function plain(mixed $value): string
    {
        return is_bool($value) ? (string) (int) $value : (string) $value;
    }

    #[Can('admissions.applications:edit')]
    public function save(ApplicationConversionService $conversion): void
    {
        try {
            $conversion->saveReview($this->application(), $this->form, auth()->id());
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->form = StudentRequest::withEmergencyFromParent($this->form);
        $this->toast(__('Changes saved.'));
    }

    /** "This is what the paper says." */
    #[Can('admissions.applications:edit')]
    public function confirmField(string $field, ApplicationConversionService $conversion): void
    {
        try {
            $conversion->saveReview($this->application(), $this->form, auth()->id());
            $conversion->confirmField($this->application(), $field);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());
        }
    }

    public function askApprove(): void
    {
        $this->confirmingApprove = true;
    }

    public function cancelApprove(): void
    {
        $this->confirmingApprove = false;
    }

    #[Can('admissions.applications:edit')]
    public function approve(ApplicationConversionService $conversion): void
    {
        $this->confirmingApprove = false;

        $this->progressSteps([
            __('Saving the answers'),
            __('Checking the form'),
            ['label' => __('Admitting the student'), 'weight' => 2],
            ['label' => __('Copying the documents'), 'unit' => __('documents'), 'weight' => 3],
        ]);

        try {
            $conversion->saveReview($this->application(), $this->form, auth()->id());
            $student = $conversion->approve(
                $this->application(),
                $this->form,
                auth()->id(),
                $this->progressReporter(['check' => 2, 'admit' => 3, 'documents' => 4]),
            );
        } catch (ValidationException $e) {
            foreach ($e->validator->errors()->messages() as $field => $messages) {
                $this->addError('form.'.$field, $messages[0]);
            }

            $this->toastError(__('Some answers need correcting before the child can be admitted.'));

            return;
        } catch (DomainRefusal $refusal) {
            $this->addError($refusal->field === 'documents' ? 'documents' : 'approve', $refusal->getMessage());
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->progressDone();
        $this->form = $this->application()->data ?? [];

        $this->toast(__(':name has been admitted as :admission.', ['name' => $student->fullName(), 'admission' => $student->admission_no]));
    }

    public function askReject(): void
    {
        $this->rejecting = true;
    }

    public function cancelReject(): void
    {
        $this->rejecting = false;
        $this->rejectReason = '';
    }

    #[Can('admissions.applications:edit')]
    public function reject(ApplicationConversionService $conversion): void
    {
        $this->resetErrorBag('rejectReason');

        try {
            $conversion->reject($this->application(), $this->rejectReason, auth()->id());
        } catch (DomainRefusal $refusal) {
            $this->addError('rejectReason', $refusal->getMessage());

            return;
        }

        $this->rejecting = false;
        $this->toast(__('Application rejected.'));
    }

    /** A staff upload: a photograph from a paper form, a missing certificate. */
    public function updatedFiles(mixed $value, string $code): void
    {
        $file = $this->files[$code] ?? null;
        unset($this->files[$code]);

        if (! is_object($file) || $this->denies('admissions.applications:edit')) {
            return;
        }

        try {
            $document = app(OnlineAdmissionService::class)->attachDocument($this->application(), $code, $file, auth()->id(), byStaff: true);
        } catch (DomainRefusal $refusal) {
            $this->addError('documents.'.$code, $refusal->getMessage());

            return;
        } catch (\RuntimeException) {
            $this->addError('documents.'.$code, __('That file could not be read. Upload an image or a PDF.'));

            return;
        }

        $this->resetErrorBag('documents.'.$code);
        $this->toast(__(':name uploaded.', ['name' => $document->typeLabel()]));
    }

    #[Can('admissions.applications:edit')]
    public function removeDocument(int $id, OnlineAdmissionService $online): void
    {
        try {
            $online->removeDocument($this->application(), $id, byStaff: true);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());
        }
    }

    #[Can('admissions.applications:edit')]
    public function retryScan(ScanExtractionService $scans): void
    {
        try {
            $scans->retry($this->application());
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->reloadIfRead();
    }

    /** While a scan is being read: move the queue along, then pick up the answers. */
    public function tick(WebQueueRunner $runner): void
    {
        $runner->drain(8);
        $this->reloadIfRead();
    }

    private function reloadIfRead(): void
    {
        $application = $this->application();

        if ($application->scan_status === AdmissionApplication::SCAN_DONE && ! $application->isDecided()) {
            $this->form = app(ApplicationConversionService::class)->approvalData($application);
        }
    }

    // ------------------------------------------------------------ siblings

    public function searchSiblings(): void
    {
        $this->siblingSearched = trim($this->siblingSearch) !== '';
    }

    /** Same as the admission form: the child joins that Parent ID. */
    #[Can('admissions.applications:edit')]
    public function linkFamily(int $familyId, StudentService $students): void
    {
        $family = Family::query()->with('students')->find($familyId);

        if (! $family || $family->students->isEmpty()) {
            return;
        }

        $this->form['sibling_ids'] = collect($this->form['sibling_ids'] ?? [])
            ->merge($family->students->pluck('id'))->map(fn ($id) => (int) $id)->unique()->values()->all();

        foreach ($students->detailsFromFamily($family) as $field => $value) {
            if (blank($this->form[$field] ?? null) && filled($value)) {
                $this->form[$field] = $value;
            }
        }

        $this->siblingSearched = false;
        $this->toast(__('Linked to parent :code. Save or approve to keep it.', ['code' => $family->code]));
    }

    public function unlinkSibling(int $id): void
    {
        $this->form['sibling_ids'] = collect($this->form['sibling_ids'] ?? [])
            ->map(fn ($v) => (int) $v)->reject(fn (int $v) => $v === $id)->values()->all();
    }

    /** @return Collection<int, Family> */
    private function familyMatches(): Collection
    {
        return $this->siblingSearched ? app(StudentService::class)->findFamilies($this->siblingSearch) : collect();
    }

    /** @return Collection<int, Student> */
    private function linkedSiblings(): Collection
    {
        $ids = $this->form['sibling_ids'] ?? [];

        return $ids === [] ? collect() : Student::query()->whereKey($ids)
            ->with(['currentEnrollment.schoolClass', 'currentEnrollment.section', 'family'])->get();
    }

    /**
     * The "Show me how" walk-through, in the order a first-time clerk works.
     *
     * Each balloon names a real thing on the page (`data-guide`); one whose
     * thing is not on screen - the scan beside an online form, the decision
     * bar on a decided application or for someone without Edit - is skipped
     * rather than pointed at.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        return [
            [
                'title' => __('Check one application'),
                'body' => __('This page shows everything the family filled in. Check it, then admit the child or reject the form.'),
            ],
            [
                'target' => '[data-guide="scan"]',
                'title' => __('Look at the paper form'),
                'body' => __('For a paper form, the scanned pages stay here. Compare each answer with what is written on the paper.'),
            ],
            [
                'target' => '[data-guide="answers"]',
                'title' => __('Check the answers'),
                'body' => __('Change any answer that is wrong. A marked field needs a look: correct it, or press Looks right if it matches.'),
            ],
            [
                'target' => '[data-guide="siblings"]',
                'title' => __('Link a brother or sister'),
                'body' => __('If a brother or sister already studies here, find them by a parent’s mobile or a name, and press Link.'),
            ],
            [
                'target' => '[data-guide="documents"]',
                'title' => __('Check the documents'),
                'body' => __('Open each photo and certificate to see it is right. You can upload one the family did not send.'),
            ],
            [
                'target' => '[data-guide="decision"]',
                'title' => __('Admit or reject'),
                'body' => __('Save changes keeps your edits. Approve & admit makes the student record. Reject asks for a reason, which the family sees.'),
            ],
        ];
    }

    #[Layout('components.layouts.app')]
    public function render(ApplicationConversionService $conversion, AdmissionDocumentRules $rules)
    {
        $application = $this->application()->load(['schoolClass', 'section', 'student', 'reviewer', 'scanPages']);
        $catalogue = $this->catalogue();
        $editable = $application->isAwaitingReview() && Gate::allows('admissions.applications:edit');

        $sections = [];

        foreach ([...$catalogue->sections(), $catalogue->officeSection()] as $section) {
            $fields = [];

            foreach ($section['fields'] as $key) {
                if ($key === 'declaration' || ! $catalogue->isVisible($key, $this->form)) {
                    continue;
                }

                $fields[$key] = [
                    'field' => $catalogue->field($key),
                    // Sections come from the application's own session, where
                    // the child will be enrolled - not the top bar's.
                    'options' => $catalogue->options($key, 'staff', ['academic_session_id' => $application->academic_session_id] + $this->form),
                ];
            }

            if ($fields !== []) {
                $sections[] = ['key' => $section['key'], 'label' => $section['label'], 'caption' => $section['caption'], 'fields' => $fields];
            }
        }

        $documents = $application->documents()->get()->keyBy(fn (AdmissionDocument $doc) => (string) $doc->type);
        $pending = $application->isAwaitingReview() ? $this->pendingFlags() : [];
        $asSent = $application->documentRulesAsSent();
        $missing = $rules->missing($this->form, $documents->keys()->all(), $asSent);

        return view('livewire.admissions.application-review', [
            'application' => $application,
            'sections' => $sections,
            'editable' => $editable,
            'flags' => $application->isAwaitingReview() ? $application->openFlags() : [],
            'pending' => $pending,
            'requirements' => $rules->forApplication($this->form, $asSent),
            'documents' => $documents,
            'documentUrls' => $documents->map(fn (AdmissionDocument $doc) => AdmissionFileController::documentUrl($doc)),
            'scanUrls' => $application->scanPages->mapWithKeys(fn ($page) => [$page->id => AdmissionFileController::scanUrl($page)]),
            'missing' => $missing,
            'duplicates' => $conversion->duplicates($application),
            'reading' => in_array($application->scan_status, [AdmissionApplication::SCAN_QUEUED, AdmissionApplication::SCAN_READING], true),
            // The busy cover while the AI reads the form on the queue.
            'background' => $this->scanReadingProgress([$application]),
            'canApprove' => $editable && $pending === [] && $missing === [],
            'live' => ['is_single_parent', 'is_cwsn', 'emergency_source', 'school_class_id', 'category_code', 'is_rte', 'prev_school_name'],
            'linked' => $this->linkedSiblings(),
            'families' => $this->familyMatches(),
            'guide' => $this->guideSteps(),
        ])->title(__('Application :no', ['no' => $application->application_no]));
    }
}

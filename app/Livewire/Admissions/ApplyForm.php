<?php

namespace App\Livewire\Admissions;

use App\Exceptions\DomainRefusal;
use App\Http\Requests\StudentRequest;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\AdmissionApplication;
use App\Models\AdmissionDocument;
use App\Services\AdmissionPdfService;
use App\Services\AdmissionSettingsService;
use App\Services\OnlineAdmissionService;
use App\Support\Admissions\AdmissionDocumentRules;
use App\Support\Admissions\AdmissionFormCatalogue;
use App\Support\Admissions\TurnstileVerifier;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * The public admission form (M27-02): guest, mobile-first, one step at a time,
 * saved on the server as it goes.
 *
 * Thin (ADR-002): it holds the answers and the step, validates each step with
 * the catalogue's rules (built on the student form's own), and hands every
 * change to OnlineAdmissionService. The application itself lives in the
 * browser session, put there by starting one, the resume link, or the
 * application number and date of birth; the id on this component is only
 * trusted when the session agrees.
 */
class ApplyForm extends Component
{
    use InteractsWithToasts, WithFileUploads;

    public int $step = 1;

    /** @var array<string, mixed> */
    public array $form = [];

    /** Picked files, keyed by document type code; each is stored as soon as it arrives. */
    public array $files = [];

    #[Locked]
    public ?int $applicationId = null;

    #[Locked]
    public ?string $applicationNo = null;

    /** The resume link, shown once right after the application is started. */
    #[Locked]
    public ?string $resumeUrl = null;

    public ?string $savedAt = null;

    /** Filled by the Turnstile widget. */
    public string $turnstileToken = '';

    /** The honeypot: a field no person sees, so only a bot fills it. */
    public string $website = '';

    public function mount(OnlineAdmissionService $online, AdmissionFormCatalogue $catalogue): void
    {
        $application = $online->fromSession();

        if ($application && ! $application->isDraft()) {
            $this->redirectRoute('admission.status');

            return;
        }

        if ($application) {
            $this->applicationId = $application->id;
            $this->applicationNo = $application->application_no;
            $this->form = $application->data ?? [];
            $this->step = max(1, min($application->step, count($catalogue->sections())));
        } else {
            $this->form = $catalogue->blank();
        }
    }

    private function catalogue(): AdmissionFormCatalogue
    {
        return app(AdmissionFormCatalogue::class);
    }

    /** @return list<array{key: string, label: string, caption: string, fields: list<string>}> */
    public function steps(): array
    {
        return $this->catalogue()->sections();
    }

    public function currentKey(): string
    {
        return $this->steps()[$this->step - 1]['key'] ?? 'child';
    }

    /** The application in this browser's session - never merely the id sent back from the page. */
    private function application(): ?AdmissionApplication
    {
        $application = app(OnlineAdmissionService::class)->fromSession();

        if ($this->applicationId === null) {
            return null;
        }

        abort_unless($application && $application->id === $this->applicationId, 403);

        return $application;
    }

    private function syncEmergency(): void
    {
        $this->form = StudentRequest::withEmergencyFromParent($this->form);
    }

    private function validateStep(string $key): void
    {
        $this->syncEmergency();
        $rules = $this->catalogue()->stepRules($key, 'form.', $this->form);

        // Documents have no fields of their own; Livewire refuses an empty rule set.
        if ($rules === []) {
            return;
        }

        $this->validate(
            $rules,
            $this->catalogue()->messages('form.'),
            $this->catalogue()->attributes('form.'),
        );
    }

    public function next(OnlineAdmissionService $online): void
    {
        $key = $this->currentKey();

        $this->validateStep($key);

        if ($this->applicationId === null) {
            $this->start($online);

            if ($this->applicationId === null) {
                return;
            }
        } else {
            $this->persist($online, $this->step + 1);
        }

        $this->step = min($this->step + 1, count($this->steps()));
    }

    private function start(OnlineAdmissionService $online): void
    {
        try {
            [$application, $token] = $online->start($this->form, $this->turnstileToken, request()->ip(), $this->website);
        } catch (DomainRefusal $refusal) {
            $this->addError($refusal->field ? 'form.'.$refusal->field : 'start', $refusal->getMessage());
            $this->dispatch('turnstile-reset');

            return;
        }

        $online->remember($application);

        $this->applicationId = $application->id;
        $this->applicationNo = $application->application_no;
        $this->resumeUrl = route('admission.resume', ['token' => $token]);
        $this->form = $application->data;
        $this->turnstileToken = '';
        $this->savedAt = now()->timezone('Asia/Kolkata')->format('H:i');
    }

    public function previous(OnlineAdmissionService $online): void
    {
        // Going back never validates, and never loses what was typed.
        if ($this->applicationId !== null) {
            $this->persist($online, $this->step - 1);
        }

        $this->step = max(1, $this->step - 1);
    }

    public function goToStep(int $step, OnlineAdmissionService $online): void
    {
        $step = max(1, min($step, count($this->steps())));

        // No application yet: the first step has to be done first.
        if ($this->applicationId === null) {
            return;
        }

        if ($step > $this->step) {
            for ($i = $this->step; $i < $step; $i++) {
                $this->validateStep($this->steps()[$i - 1]['key']);
            }
        }

        $this->persist($online, $step);
        $this->step = $step;
    }

    /** Saved on the server a moment after the person stops typing (the view calls it). */
    public function autosave(OnlineAdmissionService $online): void
    {
        if ($this->applicationId !== null) {
            $this->persist($online, $this->step);
        }
    }

    private function persist(OnlineAdmissionService $online, int $step): void
    {
        $application = $this->application();

        if (! $application || ! $application->isDraft()) {
            return;
        }

        $this->syncEmergency();
        $online->save($application, $this->form, $step);
        $this->savedAt = now()->timezone('Asia/Kolkata')->format('H:i');
    }

    /**
     * A file picked for a document: checked and stored at once, so a phone
     * that loses signal half way through the list keeps what it sent.
     */
    public function updatedFiles(mixed $value, string $code): void
    {
        $file = $this->files[$code] ?? null;
        $application = $this->application();

        unset($this->files[$code]);

        if (! $application || ! is_object($file)) {
            return;
        }

        try {
            $document = app(OnlineAdmissionService::class)->attachDocument($application, $code, $file);
        } catch (DomainRefusal $refusal) {
            $this->addError('documents.'.$code, $refusal->getMessage());

            return;
        } catch (\RuntimeException $e) {
            $this->addError('documents.'.$code, __('That file could not be read. Upload a photo (JPG, PNG) or a PDF.'));

            return;
        }

        $this->resetErrorBag('documents.'.$code);
        $this->toast(__(':name uploaded.', ['name' => $document->typeLabel()]));
    }

    public function removeDocument(int $id, OnlineAdmissionService $online): void
    {
        $application = $this->application();

        if (! $application) {
            return;
        }

        try {
            $online->removeDocument($application, $id);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());
        }
    }

    public function submit(OnlineAdmissionService $online): void
    {
        $application = $this->application();

        if (! $application) {
            return;
        }

        $this->syncEmergency();
        $online->save($application, $this->form, $this->step);

        try {
            $this->validate(
                $this->catalogue()->rules('public', 'form.', $this->form),
                $this->catalogue()->messages('form.'),
                $this->catalogue()->attributes('form.'),
            );
        } catch (ValidationException $e) {
            $this->step = $this->firstStepWithError(array_keys($e->validator->errors()->toArray()));

            throw $e;
        }

        try {
            $online->submit($application->fresh(), $this->turnstileToken, request()->ip());
        } catch (DomainRefusal $refusal) {
            $this->addError(match ($refusal->field) {
                'documents' => 'documents',
                'turnstile' => 'form.turnstile',
                default => 'submit',
            }, $refusal->getMessage());

            if ($refusal->field === 'documents') {
                $this->step = $this->stepIndex('documents');
            }

            $this->dispatch('turnstile-reset');

            return;
        }

        $this->redirectRoute('admission.status');
    }

    private function stepIndex(string $key): int
    {
        foreach ($this->steps() as $i => $step) {
            if ($step['key'] === $key) {
                return $i + 1;
            }
        }

        return $this->step;
    }

    /** @param list<string> $keys */
    private function firstStepWithError(array $keys): int
    {
        $fields = array_map(fn (string $key) => str_replace('form.', '', $key), $keys);

        foreach ($this->steps() as $i => $step) {
            if (array_intersect($fields, $step['fields'])) {
                return $i + 1;
            }
        }

        return $this->step;
    }

    /**
     * The fields another answer depends on, bound live so the dependent one
     * appears as soon as it is needed.
     *
     * @return list<string>
     */
    private function liveFields(): array
    {
        return collect($this->catalogue()->fields())->pluck('when')->filter()
            ->flatMap(fn (array $when) => array_keys($when))
            ->merge(['school_class_id', 'category_code', 'prev_school_name', 'admission_type_code'])
            ->unique()->values()->all();
    }

    #[Layout('components.layouts.public')]
    public function render(AdmissionSettingsService $settings, AdmissionDocumentRules $rules, TurnstileVerifier $turnstile)
    {
        $catalogue = $this->catalogue();
        $application = $this->applicationId ? AdmissionApplication::query()->find($this->applicationId) : null;
        $key = $this->currentKey();
        $section = collect($this->steps())->firstWhere('key', $key);

        $fields = [];

        foreach ($section['fields'] ?? [] as $field) {
            if ($catalogue->isVisible($field, $this->form)) {
                $fields[$field] = [
                    'field' => $catalogue->field($field),
                    'options' => $catalogue->options($field, 'public', $this->form),
                ];
            }
        }

        $documents = $application ? $application->documents()->get()->keyBy(fn (AdmissionDocument $doc) => (string) $doc->type) : collect();

        return view('livewire.admissions.apply-form', [
            'key' => $key,
            'steps' => $this->steps(),
            'fields' => $fields,
            'live' => $this->liveFields(),
            'accepting' => $settings->isAccepting(),
            'closedReason' => $settings->closedReason(),
            'session' => $settings->session(),
            'setting' => $settings->current(),
            'requirements' => $key === 'documents' || $key === 'submit' ? $rules->forApplication($this->form) : [],
            'documents' => $documents,
            'missing' => $application ? $rules->missing($this->form, $documents->keys()->all()) : [],
            'turnstileKey' => $turnstile->siteKey(),
            'summary' => $key === 'submit' ? $this->summary() : [],
        ])->title(__('Apply for admission'));
    }

    /** @return array<string, list<array{label: string, value: string}>> */
    private function summary(): array
    {
        $catalogue = $this->catalogue();
        $pdf = app(AdmissionPdfService::class);
        $out = [];

        foreach ($this->steps() as $step) {
            foreach ($step['fields'] as $key) {
                if ($key === 'declaration' || ! $catalogue->isVisible($key, $this->form)) {
                    continue;
                }

                $out[$step['label']][] = ['label' => $catalogue->field($key)['label'], 'value' => $pdf->display($key, $this->form)];
            }
        }

        return $out;
    }
}

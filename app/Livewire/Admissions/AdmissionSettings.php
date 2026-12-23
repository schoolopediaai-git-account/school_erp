<?php

namespace App\Livewire\Admissions;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\AcademicSession;
use App\Models\SchoolClass;
use App\Services\AdmissionSettingsService;
use App\Support\Access\ParentScope;
use App\Support\Admissions\AdmissionDocumentRules;
use App\Support\Context\SchoolContext;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Admission settings (admissions.settings): open or closed, for which session
 * and classes, until when, the school's instructions for applicants, and the
 * documents the application asks for (AdmissionSettingsService).
 */
class AdmissionSettings extends Component
{
    use InteractsWithToasts;

    public bool $isOpen = false;

    public ?int $sessionId = null;

    public ?string $lastDate = null;

    public string $instructions = '';

    /** @var list<int> */
    public array $classIds = [];

    /**
     * The Documents editor, one row per document type, in the order asked.
     *
     * @var list<array{code: string, label: string, asked: bool, when: string, images_only: bool, note: string}>
     */
    public array $documents = [];

    public function mount(AdmissionSettingsService $settings): void
    {
        abort_if(app(ParentScope::class)->isParent(auth()->user()), 403);

        $setting = $settings->current();

        $this->isOpen = (bool) $setting->is_open;
        $this->sessionId = $setting->academic_session_id;
        $this->lastDate = $setting->last_date?->toDateString();
        $this->instructions = (string) $setting->instructions;
        $this->classIds = $setting->exists ? $setting->classes->pluck('id')->map(fn ($id) => (int) $id)->all() : [];
        $this->documents = $settings->documentRules();
    }

    #[Can('admissions.settings:edit')]
    public function save(AdmissionSettingsService $settings): void
    {
        $this->validate([
            'sessionId' => ['required', 'integer', Rule::exists('academic_sessions', 'id')->where('school_id', app(SchoolContext::class)->schoolId())],
            'lastDate' => ['nullable', 'date'],
            'instructions' => ['nullable', 'string', 'max:3000'],
            'classIds' => [$this->isOpen ? 'required' : 'nullable', 'array'],
            'classIds.*' => ['integer', Rule::exists('school_classes', 'id')],
        ], [
            'classIds.required' => __('Tick at least one class to open admissions for.'),
            'sessionId.required' => __('Choose the session applicants join.'),
        ], [
            'sessionId' => __('session'),
            'lastDate' => __('last date'),
        ]);

        $settings->save([
            'is_open' => $this->isOpen,
            'academic_session_id' => $this->sessionId,
            'last_date' => $this->lastDate,
            'instructions' => $this->instructions,
            'class_ids' => $this->classIds,
        ], auth()->id());

        $this->toast($this->isOpen ? __('Admissions are open.') : __('Admissions are closed.'));
    }

    /** Move a document one place up (-1) or down (1). Saved with the rest. */
    public function moveDocument(int $index, int $by): void
    {
        $to = $index + $by;

        if (! isset($this->documents[$index], $this->documents[$to])) {
            return;
        }

        [$this->documents[$index], $this->documents[$to]] = [$this->documents[$to], $this->documents[$index]];
    }

    #[Can('admissions.settings:edit')]
    public function saveDocuments(AdmissionSettingsService $settings): void
    {
        $this->validate([
            'documents' => ['array'],
            'documents.*.code' => ['required', 'string', 'max:50'],
            'documents.*.asked' => ['boolean'],
            'documents.*.when' => ['required', Rule::in(AdmissionDocumentRules::REQUIREMENTS)],
            'documents.*.images_only' => ['boolean'],
            'documents.*.note' => ['nullable', 'string', 'max:300'],
        ], [], [
            'documents.*.when' => __('requirement'),
            'documents.*.note' => __('note'),
        ]);

        try {
            $settings->saveDocumentRules($this->documents, auth()->id());
        } catch (DomainRefusal $refusal) {
            $this->addError('documents', $refusal->getMessage());

            return;
        }

        $this->documents = $settings->documentRules();
        $this->toast(__('Documents saved. The admission page and form now ask for these.'));
    }

    /**
     * The "Show me how" walk-through, in the order a first-time clerk works.
     * The order buttons sit on the first document row, so they are there
     * only when the school has documents to ask for.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        return [
            [
                'target' => '[data-guide="settings-open"]',
                'title' => __('Open admissions'),
                'body' => __('Tick Admissions are open. Pick the session the new children join and, if you want, a last date.'),
            ],
            [
                'target' => '[data-guide="settings-classes"]',
                'title' => __('Pick the classes'),
                'body' => __('Tick each class that takes new children. Parents can apply only for these.'),
            ],
            [
                'target' => '[data-guide="settings-save"]',
                'title' => __('Save the settings'),
                'body' => __('Write any notes for parents under Instructions, then press Save settings.'),
            ],
            [
                'target' => '[data-guide="settings-documents"]',
                'title' => __('Choose the documents'),
                'body' => __('Tick each document parents must upload. Then pick when it is needed, and add a short note if you like.'),
            ],
            [
                'target' => '[data-guide="settings-order"]',
                'title' => __('Set the order'),
                'body' => __('Use the up and down arrows to move a document. Parents see the list in this order.'),
            ],
            [
                'target' => '[data-guide="settings-save-documents"]',
                'title' => __('Save the documents'),
                'body' => __('The documents have their own button. Press Save documents when you are done.'),
            ],
        ];
    }

    #[Layout('components.layouts.app')]
    public function render(AdmissionSettingsService $settings)
    {
        return view('livewire.admissions.settings', [
            'sessions' => AcademicSession::query()->orderByDesc('starts_on')->pluck('name', 'id')->all(),
            'classes' => SchoolClass::query()->where('is_active', true)->ordered()->get(['id', 'name']),
            'accepting' => $settings->isAccepting(),
            'closedReason' => $settings->closedReason(),
            'requirementOptions' => AdmissionDocumentRules::requirementOptions(),
            'guide' => $this->guideSteps(),
        ])->title(__('Admission settings'));
    }
}

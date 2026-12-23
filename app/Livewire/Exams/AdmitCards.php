<?php

namespace App\Livewire\Exams;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Exam;
use App\Models\Room;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Services\AdmitCardService;
use App\Services\FeeDuesReportService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Access\TeachingScope;
use App\Support\Printing\PrintImage;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Examination → Admit cards (owner, 2026-10-10).
 *
 * Pick the class, its section and the exam. Each subject of the class in that
 * exam is a row: the date, the start and end time and the room - all this
 * section's own, or with a stream picked (XI / XII) that stream's (owner,
 * 2026-12-21). Save, then print the section's cards, or one student's.
 *
 * Only the ticked subjects print (owner, 2026-12-02). The ticks are saved as
 * an exam schedule for the class, section, exam, subject type and optional
 * subject picked; the Exam schedules tab lists every saved one, to open,
 * print or remove.
 *
 * A teacher sees only the classes and sections they teach (TeachingScope).
 *
 * Shown to parents (owner, 2026-11-12): once a class and exam are picked, a
 * strip says whether the class's parents can see the card on the app. With
 * "Show admit cards to parents" it carries Show / Hide, and Show for every
 * class of the exam - each asked first in the app's own confirm box.
 *
 * Thin by ADR-002: every rule is AdmitCardService's.
 */
class AdmitCards extends Component
{
    use InteractsWithToasts, WithFileUploads;

    /**
     * The principal's signature being chosen (a PNG), stored as soon as it
     * is picked. Deliberately not named upload() (WithFileUploads).
     *
     * @var TemporaryUploadedFile|null
     */
    public $signatureFile = null;

    #[Url(as: 'class')]
    public ?int $classId = null;

    #[Url(as: 'section')]
    public ?int $sectionId = null;

    #[Url(as: 'exam')]
    public ?int $examId = null;

    /** make | saved */
    #[Url(as: 'tab', except: 'make')]
    public string $tab = 'make';

    /** all | theory | practical (AdmitCardService::TYPES) */
    #[Url(as: 'type', except: 'all')]
    public string $type = 'all';

    /**
     * Only the students of this stream (Science, Commerce, Arts...) - shown
     * where the class has streams, i.e. XI and XII (owner, 2026-12-07).
     */
    #[Url(as: 'stream')]
    public ?int $streamId = null;

    /** Only the students who take this optional subject. */
    #[Url(as: 'optional')]
    public ?int $optionalId = null;

    /** @var list<int|string> subject ids ticked to print */
    public array $ticked = [];

    /** Which filter $ticked was read for. */
    public string $tickedFor = '';

    /** The saved schedule Remove is asking about. */
    public ?int $removing = null;

    /**
     * What is typed, a row a paper.
     *
     * @var array<int|string, array{exam_on: ?string, starts_at: ?string, ends_at: ?string, room: ?string}>
     */
    public array $rows = [];

    /** "Same time for every subject": the start time to copy into every row. */
    public string $allStartsAt = '';

    /** ... and the end time. */
    public string $allEndsAt = '';

    /** Which exam, class and section $rows were read for - read again when that changes. */
    public string $loadedFor = '';

    /** The parents' app action waiting for a yes: 'show', 'hide' or 'show-all'. */
    public ?string $confirming = null;

    /** two | one | copies (AdmitCardService::LAYOUTS): how the PDF lays the cards out. */
    #[Url(as: 'layout', except: 'two')]
    public string $layout = 'two';

    /** The exam name printed on this exam's cards ('' prints none). */
    public string $cardTitle = '';

    /** The instructions on this exam's cards, one a line. */
    public string $cardInstructions = '';

    /** Which exam the two above were read for. */
    public string $wordingFor = '';

    /** "Back to the usual wording" waiting for a yes. */
    public bool $resettingWording = false;

    /** Print the admission no. on the cards - for every exam of the school (AdmitCardService::options()). */
    public bool $showAdmissionNo = true;

    /**
     * Which signature lines print, for every exam (AdmitCardService::SIGN_LINES):
     * line => on. The principal's always prints.
     *
     * @var array<string, bool>
     */
    public array $signs = [];

    public function mount(AdmitCardService $cards): void
    {
        $this->showAdmissionNo = $cards->options()['show_admission_no'];
        $this->signs = $cards->options()['signs'];
    }

    /** A signature line ticked or unticked: saved at once, like the admission no. */
    public function updatedSigns(mixed $value, string $line, AdmitCardService $cards): void
    {
        if (! Gate::allows('exams.setup') || ! isset(AdmitCardService::SIGN_LINES[$line])) {
            $this->signs = $cards->options()['signs'];
            $this->toastError(__('Only whoever sets exams up can change what the admit card says.'));

            return;
        }

        $cards->saveSignLine($line, (bool) $value);
        $this->signs = $cards->options()['signs'];
        $this->toast(__('Signatures on the admit card saved.'));
    }

    public function updatedShowAdmissionNo(AdmitCardService $cards): void
    {
        if (! Gate::allows('exams.setup')) {
            $this->showAdmissionNo = $cards->options()['show_admission_no'];
            $this->toastError(__('Only whoever sets exams up can change what the admit card says.'));

            return;
        }

        $cards->saveShowAdmissionNo($this->showAdmissionNo);
        $this->toast($this->showAdmissionNo ? __('Admit cards print the admission no.') : __('Admit cards no longer print the admission no.'));
    }

    public function updatedSignatureFile(AdmitCardService $cards): void
    {
        $this->resetErrorBag('signature');

        if (! Gate::allows('exams.setup')) {
            $this->signatureFile = null;
            $this->toastError(__('Only whoever sets exams up can change what the admit card says.'));

            return;
        }

        $this->validate(['signatureFile' => ['required', 'file', 'mimes:png', 'max:2048']], [
            'signatureFile.mimes' => __('Upload the signature as a PNG picture.'),
            'signatureFile.max' => __('The picture is at most 2 MB.'),
        ]);

        try {
            $cards->storePrincipalSignature($this->signatureFile);
        } catch (DomainRefusal $e) {
            $this->addError('signatureFile', $e->getMessage());

            return;
        } finally {
            $this->signatureFile = null;
        }

        $this->toast(__('Principal’s signature saved. It prints on every admit card.'));
    }

    public function removeSignature(AdmitCardService $cards): void
    {
        if (! Gate::allows('exams.setup')) {
            $this->toastError(__('Only whoever sets exams up can change what the admit card says.'));

            return;
        }

        $cards->removePrincipalSignature();
        $this->toast(__('Principal’s signature taken off the admit cards.'));
    }

    /** @var list<int|string> students ticked to print; none ticked prints everybody */
    public array $chosen = [];

    /** Which list $chosen was ticked on. */
    public string $chosenFor = '';

    public function updatedClassId(): void
    {
        $this->confirming = null;
        $this->sectionId = null;
        $this->streamId = null;
        $this->examId = null;
        $this->optionalId = null;
        $this->tickedFor = '';
        $this->rows = [];
        $this->loadedFor = '';
        $this->resetErrorBag();
    }

    public function updatedSectionId(): void
    {
        $this->streamId = null;
        $this->loadedFor = '';
        $this->resetErrorBag();
    }

    public function updatedStreamId(): void
    {
        $this->loadedFor = '';
        $this->resetErrorBag();
    }

    public function updatedExamId(): void
    {
        $this->confirming = null;
        $this->loadedFor = '';
        $this->resetErrorBag();
    }

    public function updatedType(): void
    {
        $this->resetErrorBag();
    }

    public function openTab(string $tab): void
    {
        $this->tab = $tab === 'saved' ? 'saved' : 'make';
    }

    /** Tick every subject shown, or none. */
    public function tickAll(bool $on, AdmitCardService $cards): void
    {
        $picked = $this->picked($cards);

        $this->ticked = $on && $picked !== null
            ? $cards->ofStream($cards->filtered($cards->schedule($picked[2], $picked[0], $picked[1], $this->streamId), $this->type, $this->optionalId), $picked[0], $picked[1], $this->streamId)
                ->pluck('subject_id')->map(fn ($id) => (string) $id)->all()
            : [];
    }

    /** Open a saved schedule on the first tab. */
    public function openSchedule(int $id, AdmitCardService $cards): void
    {
        $saved = $cards->savedSchedules(auth()->user())->firstWhere('id', $id);

        if ($saved === null) {
            return;
        }

        $this->updatedClassId();
        $this->classId = (int) $saved->school_class_id;
        $this->sectionId = $saved->section_id ? (int) $saved->section_id : null;
        $this->examId = (int) $saved->exam_id;
        $this->type = $saved->subject_type;
        $this->optionalId = $saved->optional_subject_id ? (int) $saved->optional_subject_id : null;
        $this->streamId = $saved->stream_id ? (int) $saved->stream_id : null;
        $this->tab = 'make';
    }

    public function removeSchedule(AdmitCardService $cards): void
    {
        $id = $this->removing;
        $this->removing = null;

        if ($id === null) {
            return;
        }

        try {
            $cards->deleteSchedule($id, auth()->user());
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->tickedFor = '';
        $this->toast(__('Exam schedule removed.'));
    }

    /**
     * Copy one start and end time into every ticked subject's row (owner,
     * 2026-12-07). Only what is typed is copied - a blank end leaves every
     * row's end as it was. Not saved: Save exam schedule saves, as for any
     * time typed by hand. An unticked subject does not print, so it is left
     * alone.
     */
    public function applyTimesToAll(AdmitCardService $cards): void
    {
        $this->resetErrorBag(['allStartsAt', 'allEndsAt']);
        $starts = $this->blankToNull($this->allStartsAt);
        $ends = $this->blankToNull($this->allEndsAt);

        if ($starts === null && $ends === null) {
            $this->addError('allStartsAt', __('Type a start time, an end time, or both.'));

            return;
        }

        if ($starts !== null && $ends !== null && $ends <= $starts) {
            $this->addError('allEndsAt', __('The end time must be after the start time.'));

            return;
        }

        $tickedRows = $this->tickedRowIds($cards);

        if ($tickedRows === []) {
            $this->addError('allStartsAt', __('Tick the subjects first.'));

            return;
        }

        foreach ($tickedRows as $id) {
            if ($starts !== null) {
                $this->rows[$id]['starts_at'] = $starts;
            }

            if ($ends !== null) {
                $this->rows[$id]['ends_at'] = $ends;
            }
        }

        $this->toast(trans_choice('{1}Time put in 1 ticked subject. Press Save exam schedule to keep it.|[2,*]Time put in :count ticked subjects. Press Save exam schedule to keep it.', count($tickedRows), ['count' => count($tickedRows)]));
    }

    /**
     * The rows (paper ids) of the ticked subjects. Only they print, so only
     * they are filled in and checked (owner, 2026-12-07).
     *
     * @return list<int|string>
     */
    private function tickedRowIds(AdmitCardService $cards): array
    {
        $picked = $this->picked($cards);

        if ($picked === null) {
            return [];
        }

        [$class, $sectionId, $exam] = $picked;
        $ticked = array_map('intval', $this->ticked);
        $paperOf = $cards->schedule($exam, $class, $sectionId, $this->streamId)
            ->filter(fn (array $paper) => in_array((int) $paper['subject_id'], $ticked, true))
            ->pluck('paper_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return array_values(array_filter(array_keys($this->rows), fn ($id) => in_array((int) $id, $paperOf, true)));
    }

    public function save(AdmitCardService $cards): void
    {
        $picked = $this->picked($cards);

        if ($picked === null) {
            $this->toastError(__('Pick the class, section and exam first.'));

            return;
        }

        [$class, $sectionId, $exam] = $picked;
        $this->resetErrorBag();

        // An unticked subject does not print: its date and time are neither
        // checked nor saved (owner, 2026-12-07).
        $tickedRows = $this->tickedRowIds($cards);

        $rows = collect($this->rows)
            ->only($tickedRows)
            ->map(fn ($row) => collect(['exam_on', 'starts_at', 'ends_at', 'room'])
                ->mapWithKeys(fn (string $key) => [$key => $this->blankToNull($row[$key] ?? null)])
                ->all())
            ->all();

        try {
            $cards->saveSchedule($exam, $class, $sectionId, $rows, auth()->user(), [
                'type' => $this->type,
                'optional' => $this->optionalId,
                'subjects' => array_values(array_map('intval', $this->ticked)),
                'stream' => $this->streamId,
            ]);
        } catch (DomainRefusal $e) {
            if ($e->field !== null) {
                $this->addError($e->field, $e->getMessage());
            }

            $this->toastError($e->getMessage());

            return;
        }

        $this->loadedFor = '';
        $this->tickedFor = '';
        $this->toast(__('Exam schedule saved.'));
    }

    /**
     * Save the exam name and instructions the exam's cards print - for every
     * class that sits it, so it is the exam setter's (exams.setup).
     */
    public function saveWording(AdmitCardService $cards): void
    {
        $exam = $this->wordingExam($cards);

        if ($exam === null) {
            return;
        }

        $this->resetErrorBag(['cardTitle', 'cardInstructions']);

        try {
            $cards->saveWording($exam, $this->cardTitle, $this->cardInstructions, auth()->user());
        } catch (DomainRefusal $e) {
            if ($e->field !== null) {
                $this->addError($e->field, $e->getMessage());
            }

            $this->toastError($e->getMessage());

            return;
        }

        $this->wordingFor = '';
        $this->toast(__('Admit card wording saved for :exam.', ['exam' => $exam->name]));
    }

    /** Number the Instructions box's points again, 1, 2, 3... (when the box is left). */
    public function numberInstructions(): void
    {
        $this->cardInstructions = AdmitCardService::numberedLines(AdmitCardService::instructionLines($this->cardInstructions));
    }

    public function askResetWording(): void
    {
        $this->resettingWording = true;
    }

    public function cancelResetWording(): void
    {
        $this->resettingWording = false;
    }

    public function confirmResetWording(AdmitCardService $cards): void
    {
        $this->resettingWording = false;
        $exam = $this->wordingExam($cards);

        if ($exam === null) {
            return;
        }

        try {
            $cards->resetWording($exam);
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->wordingFor = '';
        $this->resetErrorBag(['cardTitle', 'cardInstructions']);
        $this->toast(__(':exam admit cards are back to the usual wording.', ['exam' => $exam->name]));
    }

    /** Tick every student on the list, or none. */
    public function chooseAll(bool $on, AdmitCardService $cards): void
    {
        $picked = $this->picked($cards);

        $this->chosen = $on && $picked !== null
            ? $cards->students($picked[0], $picked[1], auth()->user(), $this->optionalId, $this->streamId)->pluck('id')->map(fn ($id) => (string) $id)->all()
            : [];
    }

    /** The picked exam, when this person may change what its cards say. */
    private function wordingExam(AdmitCardService $cards): ?Exam
    {
        if (! Gate::allows('exams.setup')) {
            $this->toastError(__('Only whoever sets exams up can change what the admit card says.'));

            return null;
        }

        $class = $this->classId ? SchoolClass::query()->find($this->classId) : null;
        $exam = $class ? $cards->exams($class)->firstWhere('id', $this->examId) : null;

        if ($exam === null) {
            $this->toastError(__('Pick the class and exam first.'));
        }

        return $exam;
    }

    /** Ask first: show to, hide from, or show to every class's parents. */
    public function ask(string $what): void
    {
        $this->authorizeRelease();

        $this->confirming = in_array($what, ['show', 'hide', 'show-all'], true) ? $what : null;
    }

    public function cancelConfirm(): void
    {
        $this->confirming = null;
    }

    public function confirmRelease(AdmitCardService $cards): void
    {
        $this->authorizeRelease();

        $what = $this->confirming;
        $this->confirming = null;
        $class = $this->classId ? SchoolClass::query()->find($this->classId) : null;
        $exam = $class ? $cards->exams($class)->firstWhere('id', $this->examId) : null;

        if ($what === null || $class === null || $exam === null) {
            $this->toastError(__('Pick the class and exam first.'));

            return;
        }

        try {
            match ($what) {
                'show' => $cards->release($exam, $class, auth()->user()),
                'hide' => $cards->hide($exam, $class, auth()->user()),
                'show-all' => $count = $cards->releaseAll($exam, auth()->user()),
            };
        } catch (DomainRefusal|AuthorizationException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toast(match ($what) {
            'show' => __('Parents of :class can now see the :exam admit card.', ['class' => $class->name, 'exam' => $exam->name]),
            'hide' => __('Parents of :class can no longer see the :exam admit card.', ['class' => $class->name, 'exam' => $exam->name]),
            default => trans_choice('{0}Every class was already shown the :exam admit card.|{1}Parents of 1 more class can now see the :exam admit card.|[2,*]Parents of :count more classes can now see the :exam admit card.', $count ?? 0, ['count' => $count ?? 0, 'exam' => $exam->name]),
        });
    }

    private function authorizeRelease(): void
    {
        if (! Gate::allows(AdmitCardService::RELEASE)) {
            throw new AuthorizationException(__('You may not show admit cards to parents.'));
        }
    }

    #[Layout('components.layouts.app')]
    public function render(AdmitCardService $cards)
    {
        $scope = app(TeachingScope::class);
        $user = auth()->user();
        $classIds = $scope->classIds($user);

        // A class this person does not teach is dropped, from the address too.
        if ($this->classId && $classIds !== null && ! in_array($this->classId, $classIds, true)) {
            $this->updatedClassId();
            $this->classId = null;
        }

        $class = $this->classId ? SchoolClass::query()->find($this->classId) : null;
        $sections = $class ? app(ClassSectionOptions::class)->sections($class->id, $user) : [];

        if ($this->sectionId !== null && ! array_key_exists($this->sectionId, $sections)) {
            $this->sectionId = null;
            $this->loadedFor = '';
        }

        // The streams of the class (or the picked section) - none outside XI and XII.
        $streams = app(ClassSectionOptions::class)->streams($class?->id, $this->sectionId);

        if ($this->streamId !== null && ! array_key_exists($this->streamId, $streams)) {
            $this->streamId = null;
        }

        $exams = $class ? $cards->exams($class) : collect();

        if ($this->examId !== null && ! $exams->contains('id', $this->examId)) {
            $this->examId = null;
            $this->loadedFor = '';
        }

        $this->tab = in_array($this->tab, ['make', 'saved'], true) ? $this->tab : 'make';
        $this->type = in_array($this->type, AdmitCardService::TYPES, true) ? $this->type : 'all';

        $picked = $this->picked($cards, $class, $sections, $exams);
        $schedule = collect();
        $visible = collect();
        $optionals = [];
        $savedTicks = [];
        $isSaved = false;

        // Whether the class's parents see this exam's card - the class's
        // own, whatever section is picked.
        $shownExam = $class && $this->examId ? $exams->firstWhere('id', $this->examId) : null;
        $release = $shownExam ? $cards->releaseOf($shownExam, $class) : null;
        $allClasses = $shownExam ? $cards->releasableClasses($shownExam, $user) : collect();
        $allShown = $shownExam ? count(array_intersect($cards->releasedClassIds($shownExam), array_map('intval', $allClasses->modelKeys()))) : 0;
        $roster = collect();

        if ($picked !== null) {
            [, $sectionId, $exam] = $picked;
            // The section's own dates - or the stream's, with one picked
            // (owner, 2026-12-21).
            $schedule = $cards->schedule($exam, $class, $sectionId, $this->streamId);
            $key = $exam->id.'-'.$class->id.'-'.($sectionId ?? 0).'-'.($this->streamId ?? 0);

            if ($this->loadedFor !== $key) {
                $this->rows = $this->rowsOf($schedule);
                $this->loadedFor = $key;
            }

            // A stream sees only its own subjects (Exam subjects' list).
            $streamSchedule = $cards->ofStream($schedule, $class, $sectionId, $this->streamId);
            $optionals = $streamSchedule->where('optional', true)->mapWithKeys(fn (array $p) => [$p['subject_id'] => $p['subject'].' ('.$p['tag'].')'])->all();

            if ($this->optionalId !== null && ! isset($optionals[$this->optionalId])) {
                $this->optionalId = null;
            }

            $visible = $cards->filtered($streamSchedule, $this->type, $this->optionalId);
            // A stream's own ticks; a stream not saved yet starts from the class's.
            $isSaved = $cards->savedSchedule($exam, $class, $sectionId, $this->type, $this->optionalId, $this->streamId) !== null;
            $record = $cards->scheduleFor($exam, $class, $sectionId, $this->type, $this->optionalId, $this->streamId);
            // Nothing saved yet: every subject is ticked, as it prints.
            $savedTicks = $visible->pluck('subject_id')
                ->filter(fn (int $id) => $record === null || in_array($id, $record->subject_ids, true))
                ->map(fn (int $id) => (string) $id)->values()->all();
            $ticksKey = $key.'-'.$this->type.'-'.($this->optionalId ?? 0).'-'.($this->streamId ?? 0);

            if ($this->tickedFor !== $ticksKey) {
                $this->ticked = $savedTicks;
                $this->tickedFor = $ticksKey;
            }

            $roster = $cards->students($class, $sectionId, $user, $this->optionalId, $this->streamId);

            // A new list starts with nobody ticked (everybody prints).
            $chosenKey = $key.'-'.($this->optionalId ?? 0).'-'.($this->streamId ?? 0);

            if ($this->chosenFor !== $chosenKey) {
                $this->chosen = [];
                $this->chosenFor = $chosenKey;
            }

            $onRoster = $roster->pluck('id')->map(fn ($id) => (string) $id)->all();
            $this->chosen = array_values(array_intersect(array_map('strval', $this->chosen), $onRoster));
        }

        // What this exam's cards say, read again when the exam changes.
        $wording = $shownExam ? $cards->wording($shownExam) : null;

        if ($shownExam && $this->wordingFor !== (string) $shownExam->id) {
            $this->cardTitle = $wording['title'];
            $this->cardInstructions = AdmitCardService::numberedLines($wording['instructions']);
            $this->wordingFor = (string) $shownExam->id;
        }

        $this->layout = in_array($this->layout, AdmitCardService::LAYOUTS, true) ? $this->layout : 'two';

        // Fees still owing past their due date, flagged on the list (as in
        // the old ERP) - for those who may see fees only.
        $defaulters = $roster->isNotEmpty() && Gate::any(['fees.dues', 'fees.collect', 'reports.fees.defaulters'])
            ? array_flip(app(FeeDuesReportService::class)->defaulterIds())
            : [];

        $saved = $this->rowsOf($schedule);
        $sectionName = $this->sectionId ? ($sections[$this->sectionId] ?? null) : null;

        return view('livewire.exams.admit-cards', [
            'classes' => app(ClassSectionOptions::class)->classes($user),
            'sections' => $sections,
            'streams' => $streams,
            'needsSection' => $class !== null && count($sections) > 0 && $this->sectionId === null,
            'exams' => $exams->pluck('name', 'id')->all(),
            'class' => $class,
            'sectionName' => $sectionName,
            'ready' => $picked !== null,
            'shownExam' => $shownExam,
            'release' => $release,
            'allClasses' => $allClasses->count(),
            'allShown' => $allShown,
            'schedule' => $visible,
            'optionals' => $optionals,
            'types' => $this->typeOptions(),
            'isSaved' => $isSaved,
            'savedSchedules' => $this->tab === 'saved' ? $cards->savedSchedules($user) : collect(),
            'subjectNames' => $this->tab === 'saved' ? Subject::query()->get()->mapWithKeys(fn (Subject $s) => [$s->id => $s->fullLabel()]) : collect(),
            'roster' => $roster,
            'undated' => $visible->whereIn('subject_id', array_map('intval', $savedTicks))->filter(fn (array $p) => $p['exam_on'] === null)->count(),
            'dirty' => $picked !== null && ($this->normalised($this->rows) !== $this->normalised($saved)
                || collect($this->ticked)->map(fn ($id) => (string) $id)->sort()->values()->all() !== collect($savedTicks)->sort()->values()->all()),
            'rooms' => $picked !== null ? $this->roomNames() : [],
            'printQuery' => $picked !== null ? array_filter([
                'exam' => $this->examId,
                'class' => $this->classId,
                'section' => $this->sectionId,
                'stream' => $this->streamId,
                'type' => $this->type === 'all' ? null : $this->type,
                'optional' => $this->optionalId,
                'layout' => $this->layout === 'two' ? null : $this->layout,
            ]) : [],
            'layouts' => [
                'two' => __('2 students on a page'),
                'one' => __('1 card on a page'),
                'copies' => __('2 copies of one card on a page'),
            ],
            'defaulters' => $defaulters,
            'canWord' => Gate::allows('exams.setup'),
            'wordingSaved' => (bool) ($wording['saved'] ?? false),
            'wordingDirty' => $wording !== null && (trim($this->cardTitle) !== $wording['title']
                || AdmitCardService::instructionLines($this->cardInstructions) !== $wording['instructions']),
            'maxInstructions' => AdmitCardService::MAX_INSTRUCTIONS,
            'principalSignature' => PrintImage::png(AdmitCardService::SIGNATURE_DISK, $cards->options()['signature'], 400, true),
        ])->title(__('Admit cards'));
    }

    /**
     * Fixed behaviours, not the school's "Examined as" names: "Theory only"
     * would be wrong here, as a subject with both is in both.
     *
     * @return array<string, string>
     */
    private function typeOptions(): array
    {
        return ['all' => __('All subjects'), 'theory' => __('Theory'), 'practical' => __('Practical')];
    }

    /**
     * The class, section and exam picked - each one this person may open -
     * or null while something is still to pick.
     *
     * @param  array<int, string>|null  $sections
     * @param  Collection<int, Exam>|null  $exams
     * @return array{0: SchoolClass, 1: ?int, 2: Exam}|null
     */
    private function picked(AdmitCardService $cards, ?SchoolClass $class = null, ?array $sections = null, ?Collection $exams = null): ?array
    {
        if (! $this->classId || ! $this->examId) {
            return null;
        }

        $classIds = app(TeachingScope::class)->classIds(auth()->user());

        if ($classIds !== null && ! in_array($this->classId, $classIds, true)) {
            return null;
        }

        $class ??= SchoolClass::query()->find($this->classId);

        if ($class === null) {
            return null;
        }

        // The sections this class runs (Settings -> Classes) - of them only
        // the ones this person teaches.
        $sections ??= app(ClassSectionOptions::class)->sections($class->id, auth()->user());

        // A class that runs sections prints a section at a time.
        if (count($sections) > 0 && ($this->sectionId === null || ! array_key_exists($this->sectionId, $sections))) {
            return null;
        }

        if (count($sections) === 0 && $this->sectionId !== null) {
            return null;
        }

        $exam = ($exams ?? $cards->exams($class))->firstWhere('id', $this->examId);

        return $exam ? [$class, $this->sectionId, $exam] : null;
    }

    /**
     * @param  Collection<int, array{paper_id: int, subject_id: int, optional: bool, subject: string, code: ?string, exam_on: ?string, starts_at: ?string, ends_at: ?string, room: ?string}>  $schedule
     * @return array<int, array{exam_on: ?string, starts_at: ?string, ends_at: ?string, room: ?string}>
     */
    private function rowsOf(Collection $schedule): array
    {
        return $schedule->mapWithKeys(fn (array $p) => [$p['paper_id'] => [
            'exam_on' => $p['exam_on'],
            'starts_at' => $p['starts_at'],
            'ends_at' => $p['ends_at'],
            'room' => $p['room'],
        ]])->all();
    }

    /**
     * Rows as strings, for telling typed from saved.
     *
     * @param  array<int|string, array<string, mixed>>  $rows
     * @return array<string, array<string, string>>
     */
    private function normalised(array $rows): array
    {
        return collect($rows)
            ->mapWithKeys(fn ($row, $id) => [(string) $id => collect(['exam_on', 'starts_at', 'ends_at', 'room'])
                ->mapWithKeys(fn (string $key) => [$key => (string) $this->blankToNull($row[$key] ?? null)])
                ->all()])
            ->sortKeys()
            ->all();
    }

    private function blankToNull(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : $value;
    }

    /**
     * Rooms to offer while typing: the school's rooms (Timetable setup), and
     * whatever is already typed on this exam's rows.
     *
     * @return list<string>
     */
    private function roomNames(): array
    {
        return Room::query()->where('is_active', true)->ordered()->pluck('name')
            ->merge(collect($this->rows)->pluck('room'))
            ->map(fn ($name) => $this->blankToNull($name))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }
}

<?php

namespace App\Livewire\Fees;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\AcademicSession;
use App\Models\RteClaim;
use App\Models\RteClaimAdjustment;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\Accounts\RteReceiptQuery;
use App\Services\RteAdjustmentService;
use App\Services\RteClaimService;
use App\Services\RteService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Lists\PageSizes;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Fees -> RTE claims (design §5.10 part 3, rte-claim-received-plan): who the
 * government owes for this session, how much, and what it has paid.
 *
 * The claim is made by the fees themselves - RteService moves an RTE
 * student's covered fees onto it as they are billed. What the government has
 * paid is read from Accounts, where the accountant enters it as a Receipt on
 * RTE fee income with "RTE claim for session". With `fees.rte:edit` this page
 * marks the claim submitted, adjusts the received money to students and
 * undoes one student's adjustment; everything else is read-only for anybody
 * with `fees.rte`. Each of those methods asks for `fees.rte:edit` itself, so a
 * hidden button pressed from the console is refused too.
 */
class RteClaims extends Component
{
    use InteractsWithToasts, WithPagination;

    #[Url]
    public ?int $session = null;

    /** A name or admission number, as on Students. */
    #[Url]
    public string $search = '';

    #[Url]
    public ?int $class = null;

    #[Url]
    public ?int $section = null;

    /** Adjusted / Part / Pending, or every row. */
    #[Url]
    public ?string $state = null;

    /**
     * The students with a claim, a shortfall or money still due
     * (RteClaimService::ONLY), set by the summary tiles; a chip says so.
     */
    #[Url]
    public ?string $only = null;

    #[Url]
    public int $perPage = PageSizes::DEFAULT;

    /** The student whose instalments are open in the drawer. */
    #[Url(as: 'student')]
    public ?int $show = null;

    /** The side panel open: receipts, adjust or submit. */
    public ?string $panel = null;

    /** @var list<int|string> the students ticked on Adjust to students */
    public array $ticked = [];

    /** Mark submitted: the date sent (Y-m-d) and the portal's reference. */
    public string $submittedOn = '';

    public string $portalRef = '';

    /** The student whose adjustment Undo is asking about. */
    public ?int $undoAsk = null;

    public function mount(): void
    {
        $this->authorize('fees.rte');

        $this->session = $this->session && AcademicSession::query()->whereKey($this->session)->exists()
            ? $this->session
            : app(SchoolContext::class)->sessionId();
        $this->perPage = PageSizes::valid($this->perPage);
        $this->state = in_array($this->state, RteClaimAdjustment::TAGS, true) ? $this->state : null;
        $this->only = in_array($this->only, RteClaimService::ONLY, true) ? $this->only : null;
        $this->dropForeignSection();
    }

    public function updated(string $property): void
    {
        if ($property === 'perPage' && ! in_array($this->perPage, PageSizes::OPTIONS, true)) {
            $this->perPage = PageSizes::DEFAULT;
        }

        // A new class brings its own sections; the old one's is always dropped.
        if ($property === 'class') {
            $this->section = null;
        }

        if ($property === 'state' && ! in_array($this->state, RteClaimAdjustment::TAGS, true)) {
            $this->state = null;
        }

        if ($property === 'only' && ! in_array($this->only, RteClaimService::ONLY, true)) {
            $this->only = null;
        }

        if ($property === 'session') {
            // A panel shows one session; another session starts with none open.
            $this->reset(['panel', 'ticked', 'undoAsk']);
            // Another session runs other sections: one it does not run is dropped.
            $this->dropForeignSection();
        }

        if (in_array($property, ['session', 'search', 'class', 'section', 'state', 'only', 'perPage'], true)) {
            $this->resetPage();
        }
    }

    /** A row (or its Instalments count) opens the student's instalments in a drawer. */
    public function showStudent(int $studentId): void
    {
        $this->show = $studentId;
    }

    public function closeDetail(): void
    {
        $this->show = null;
        $this->undoAsk = null;
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'class', 'section', 'state', 'only']);
        $this->resetPage();
    }

    // ----------------------------------------------------------------- tiles
    //
    // Each summary tile opens the students behind its figure in the list
    // below, with no reload, and the page scrolls down to it. The first row
    // of tiles counts the rows the search, class and section match, so those stay;
    // the second row is the whole session, so its tiles drop them - either
    // way the list then adds up to the figure that was pressed.

    /** "RTE students": the list as the class and section choose it, nothing else narrowing it. */
    public function showAll(): void
    {
        $this->reset(['search', 'state', 'only']);
        $this->listShown();
    }

    /** "Claim on the government", "Shortfall" and "Still due": the students behind the money. */
    public function showOnly(string $only): void
    {
        if (! in_array($only, RteClaimService::ONLY, true)) {
            return;
        }

        // The tile already picked, clicked again, lets go of it (owner, 2026-12-13).
        if ($this->only === $only) {
            $this->only = null;
            $this->resetPage();

            return;
        }

        if ($only === RteClaimService::ONLY_DUE) {
            // Still due is the whole session's, like the tiles beside it.
            $this->reset(['search', 'class', 'section', 'state']);
        }

        $this->only = $only;
        $this->listShown();
    }

    /** "Students adjusted" and "Pending": the whole session's students with that tag. */
    public function showState(string $state): void
    {
        if (! in_array($state, RteClaimAdjustment::TAGS, true)) {
            return;
        }

        // The tile already picked, clicked again, lets go of it (owner, 2026-12-13).
        if ($this->state === $state && $this->only === null) {
            $this->state = null;
            $this->resetPage();

            return;
        }

        $this->reset(['search', 'class', 'section', 'only']);
        $this->state = $state;
        $this->listShown();
    }

    /** A chip's cross above the list: `only` or `state`. */
    public function clearChip(string $chip): void
    {
        if (in_array($chip, ['only', 'state'], true)) {
            $this->{$chip} = null;
            $this->resetPage();
        }
    }

    private function listShown(): void
    {
        $this->show = null;
        $this->panel = null;
        $this->ticked = [];
        $this->resetPage();
        $this->dispatch('rte-list-shown');
    }

    // ---------------------------------------------------------------- panels

    /** "Receipts": the money behind Received. Read-only, for every viewer. */
    public function openReceipts(): void
    {
        $this->show = null;
        $this->panel = 'receipts';
    }

    /** "Adjust to students", with the system's suggestion ticked. */
    #[Can('fees.rte:edit')]
    public function openAdjust(): void
    {
        $this->show = null;
        // Strings, as the checkboxes send them back. "Tick as suggested" and
        // "Unselect all" are Alpine on the panel, with no trip to the server.
        $this->ticked = array_map('strval', app(RteAdjustmentService::class)->proposal((int) $this->session)['suggested']);
        $this->panel = 'adjust';
    }

    #[Can('fees.rte:edit')]
    public function saveAdjustment(): void
    {
        try {
            $done = app(RteAdjustmentService::class)->adjust((int) $this->session, $this->ticked);
        } catch (DomainRefusal $refusal) {
            $this->toastError(__($refusal->getMessage()));

            return;
        }

        $this->panel = null;
        $this->ticked = [];
        $this->toast(trans_choice('{1}:amount adjusted to 1 student.|[2,*]:amount adjusted to :count students.', $done['students'], [
            'amount' => Money::rupees($done['amount']),
            'count' => $done['students'],
        ]));
    }

    /** "Mark submitted", filled with what was saved before. */
    #[Can('fees.rte:edit')]
    public function openSubmit(): void
    {
        $claim = RteClaim::query()->where('academic_session_id', $this->session)->first();
        $this->show = null;
        $this->submittedOn = $claim?->submitted_on?->toDateString() ?? now()->toDateString();
        $this->portalRef = (string) ($claim?->portal_ref ?? '');
        $this->resetErrorBag();
        $this->panel = 'submit';
    }

    #[Can('fees.rte:edit')]
    public function saveSubmitted(): void
    {
        $this->resetErrorBag();

        try {
            app(RteService::class)->markSubmitted((int) $this->session, $this->submittedOn, $this->portalRef);
        } catch (DomainRefusal $refusal) {
            if ($refusal->field !== null) {
                $this->addError($refusal->field, __($refusal->getMessage()));
            } else {
                $this->toastError(__($refusal->getMessage()));
            }

            return;
        }

        $this->panel = null;
        $this->toast(__('The claim is marked as sent to the government.'));
    }

    public function closePanel(): void
    {
        $this->panel = null;
        $this->ticked = [];
        $this->resetErrorBag();
    }

    // ------------------------------------------------------------------ undo

    /** Undo on a student's drawer: asks first, naming the amount. */
    #[Can('fees.rte:edit')]
    public function askUndo(int $studentId): void
    {
        $this->undoAsk = $studentId;
    }

    public function cancelUndo(): void
    {
        $this->undoAsk = null;
    }

    #[Can('fees.rte:edit')]
    public function confirmUndo(): void
    {
        $studentId = $this->undoAsk;
        $this->undoAsk = null;

        if ($studentId === null) {
            return;
        }

        try {
            $amount = app(RteAdjustmentService::class)->undo((int) $this->session, $studentId);
        } catch (DomainRefusal $refusal) {
            $this->toastError(__($refusal->getMessage()));

            return;
        }

        $this->toast(__(':amount is no longer adjusted to this student.', ['amount' => Money::rupees($amount)]));
    }

    /** Every row the filters match, not just this page. */
    #[Can('fees.rte')]
    public function export(): StreamedResponse
    {
        $session = AcademicSession::query()->find($this->session);

        return app(RteClaimService::class)->download(
            (int) $this->session,
            $this->filters(),
            'rte-claim-'.str_replace('/', '-', (string) ($session?->name ?? $this->session)).'.xlsx',
            app(RteAdjustmentService::class)->summary((int) $this->session)['status'],
        );
    }

    /** @return array{class: int|null, section: int|null, state: string|null, only: string|null, search: string} */
    private function filters(): array
    {
        return ['class' => $this->class, 'section' => $this->class ? $this->section : null, 'state' => $this->state, 'only' => $this->only, 'search' => trim($this->search)];
    }

    private function dropForeignSection(): void
    {
        if ($this->section && ! array_key_exists($this->section, $this->sectionsOfSession($this->class))) {
            $this->section = null;
        }
    }

    /**
     * The class's sections in the session picked on this page (its own
     * session picker, not the top bar's): sections are per session.
     *
     * @return array<int, string> section id => name
     */
    private function sectionsOfSession(?int $classId): array
    {
        if (! $classId) {
            return [];
        }

        return SchoolClass::query()->find($classId)?->sectionsIn($this->session ? (int) $this->session : null)
            ->wherePivot('is_active', true)
            ->pluck('sections.name', 'sections.id')
            ->mapWithKeys(fn ($name, $id) => [(int) $id => (string) $name])
            ->all() ?? [];
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $sessionId = (int) $this->session;
        $claims = app(RteClaimService::class);
        $adjustments = app(RteAdjustmentService::class);
        $receipts = app(RteReceiptQuery::class);

        $register = $claims->register($sessionId, $this->filters(), $this->perPage, $this->getPage());
        $detail = $this->show ? $claims->studentDetail($sessionId, $this->show) : null;

        if ($detail !== null) {
            $detail['adjusted'] = $adjustments->adjustedFor($sessionId, (int) $this->show);
        }

        $unlinked = Money::paise((float) $receipts->unlinkedTotal());

        return view('livewire.fees.rte-claims', [
            ...$register,
            'detail' => $detail,
            'summary' => $adjustments->summary($sessionId),
            'allSessions' => $adjustments->allSessions(),
            'unlinked' => $unlinked,
            'receiptList' => $this->panel === 'receipts' ? $receipts->receipts($sessionId) : [],
            'unlinkedList' => $this->panel === 'receipts' && $unlinked > 0 ? $receipts->receipts(null) : [],
            'proposal' => $this->panel === 'adjust' ? $adjustments->proposal($sessionId) : null,
            'undoStudent' => $this->undoAsk ? [
                'name' => Student::query()->find($this->undoAsk)?->fullName() ?? '',
                'amount' => $adjustments->adjustedFor($sessionId, $this->undoAsk),
            ] : null,
            'states' => [
                RteClaimAdjustment::ADJUSTED => __('Adjusted'),
                RteClaimAdjustment::PART => __('Part'),
                RteClaimAdjustment::PENDING => __('Pending'),
            ],
            'sessions' => AcademicSession::query()->orderByDesc('starts_on')->pluck('name', 'id')->all(),
            'classes' => app(ClassSectionOptions::class)->classes(),
            'sections' => $this->sectionsOfSession($this->class),
            'onlyLabels' => [
                RteClaimService::ONLY_CLAIM => __('With a claim on the government'),
                RteClaimService::ONLY_SHORTFALL => __('With a shortfall'),
                RteClaimService::ONLY_DUE => __('With money still due'),
            ],
            // The government rate is set on School settings; a link only for who may open it.
            'rateUrl' => Gate::allows('settings.school') ? route('settings.school').'#rte' : null,
            'pageSizes' => PageSizes::labels(),
            'guide' => $this->guideSteps(),
        ]);
    }

    /**
     * The "Show me how" balloons. Each names a real thing on the page
     * (`data-guide`); one not on screen - a student's name and the export on
     * an empty claim, the empty note on a full one, the edit buttons for a
     * viewer without `fees.rte:edit` - is skipped by x-guide.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        return [
            ['target' => '[data-guide="rte-filters"]', 'title' => __('Choose what to see'), 'body' => __('Choose the session first. Then choose a class, and a section, to see only those students.')],
            ['target' => '[data-guide="rte-figures"]', 'title' => __('The totals'), 'body' => __('Claim on the government is the money the government owes the school. Shortfall is the fee above the government’s rate, which the school does not get.')],
            ['target' => '[data-guide="rte-received"]', 'title' => __('What the government paid'), 'body' => __('Received is the money the accountant entered in Accounts as a Receipt on RTE fee income for this session. Still due is the claim less what is received.')],
            ['target' => '[data-guide="rte-status"]', 'title' => __('Claim status'), 'body' => __('Press Mark submitted when the claim is sent to the government, with the date and the portal reference.')],
            ['target' => '[data-guide="rte-adjust"]', 'title' => __('Adjust to students'), 'body' => __('Press Adjust to students to share the received money among the students. The system ticks students in class order until the money runs out; change the ticks to match the government’s list and press Save.')],
            ['target' => '[data-guide="rte-sessions"]', 'title' => __('All sessions'), 'body' => __('One line for each session with a claim: how much was claimed, received and is still due.')],
            ['target' => '[data-guide="rte-list"]', 'title' => __('The claim list'), 'body' => __('Each row is one RTE student, with the covered fee, the claim, the money received for them and a tag: Adjusted, Part or Pending. The total at the bottom counts every page.')],
            ['target' => '[data-guide="rte-empty"]', 'title' => __('No RTE students yet?'), 'body' => __('Mark a student RTE on their admission record. Then on Collect fees, tick the fees the government pays for them. They show here after that.')],
            ['target' => '[data-guide="rte-student"]', 'title' => __('One student'), 'body' => __('Press a student’s name or the Instalments number. A panel opens with each fee the government pays, and what the parent still has to pay. Press the cross at its top to close it.')],
            ['target' => '[data-guide="rte-export"]', 'title' => __('Download the claim'), 'body' => __('Press Export to Excel to download the whole list, every page, for the government.')],
        ];
    }
}

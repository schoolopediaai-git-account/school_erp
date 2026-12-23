<?php

namespace App\Livewire\Fees\Concerns;

use App\Exceptions\DomainRefusal;
use App\Http\Requests\Api\FeeSplitRequest;
use App\Http\Requests\Api\FeeSplitUndoRequest;
use App\Models\AcademicSession;
use App\Models\FeeInstalmentSplit;
use App\Models\Student;
use App\Services\FeeInstalmentSplitService;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use Livewire\Attributes\Locked;

/**
 * "Pay monthly" and "Undo monthly" for one student - the same drawer and the
 * same confirm on the student's fee record and in the Collect fees side
 * panel (owner 2026-10-13). Everything is FeeInstalmentSplitService's; this
 * holds what was picked and typed, and asks.
 *
 * The component says whose fees are open through splitStudent().
 */
trait SplitsInstalments
{
    /** The "Pay monthly" drawer is open. */
    public bool $splitOpen = false;

    /** From which instalment on. */
    public ?int $splitFromSeq = null;

    /** Brothers and sisters as well (owner: off by default). */
    public bool $splitSiblings = false;

    public string $splitNote = '';

    /** The split "Undo monthly" is asking about. */
    #[Locked]
    public ?int $undoSplitId = null;

    public string $undoReason = '';

    abstract protected function splitStudent(): ?Student;

    public function openSplit(): void
    {
        abort_unless(auth()->user()?->can('fees.split'), 403);

        $student = $this->splitStudent();

        if ($student === null) {
            return;
        }

        $this->reset(['splitSiblings', 'splitNote']);
        $this->resetValidation();
        $this->splitFromSeq = array_key_first(app(FeeInstalmentSplitService::class)->options($this->splitSession(), $student));
        $this->splitOpen = true;
    }

    public function closeSplit(): void
    {
        $this->splitOpen = false;
        $this->reset(['splitFromSeq', 'splitSiblings', 'splitNote']);
        $this->resetValidation();
    }

    public function saveSplit(): void
    {
        abort_unless(auth()->user()?->can('fees.split'), 403);

        $student = $this->splitStudent();

        if ($student === null) {
            return;
        }

        $this->validate(FeeSplitRequest::rulesFor(true, ['from' => 'splitFromSeq', 'siblings' => 'splitSiblings', 'note' => 'splitNote']), [
            'splitFromSeq.required' => __('Pick the instalment monthly bills start from.'),
            'splitNote.required' => __('Say why this parent pays monthly.'),
        ], [
            'splitFromSeq' => __('instalment'),
            'splitNote' => __('note'),
        ]);

        try {
            $made = app(FeeInstalmentSplitService::class)->split($this->splitSession(), $student, (int) $this->splitFromSeq, $this->splitSiblings, $this->splitNote);
        } catch (DomainRefusal $refusal) {
            $refusal->field === 'note'
                ? $this->addError('splitNote', $refusal->getMessage())
                : $this->toastError($refusal->getMessage());

            return;
        }

        $this->closeSplit();
        $this->afterSplitChange();

        $this->toast(trans_choice('{1}Monthly bills made for 1 student.|[2,*]Monthly bills made for :count students.', count($made), ['count' => count($made)]));
    }

    /** "Undo monthly": asks first, with a reason. */
    public function askUndoSplit(int $splitId): void
    {
        abort_unless(auth()->user()?->can('fees.split'), 403);

        $student = $this->splitStudent();

        $this->undoSplitId = $student && FeeInstalmentSplit::query()->where('student_id', $student->id)->whereKey($splitId)->exists() ? $splitId : null;
        $this->reset('undoReason');
        $this->resetValidation('undoReason');
    }

    public function cancelUndoSplit(): void
    {
        $this->undoSplitId = null;
        $this->reset('undoReason');
    }

    public function confirmUndoSplit(): void
    {
        abort_unless(auth()->user()?->can('fees.split'), 403);

        $student = $this->splitStudent();
        $split = $student && $this->undoSplitId
            ? FeeInstalmentSplit::query()->where('student_id', $student->id)->find($this->undoSplitId)
            : null;

        if ($split === null) {
            $this->cancelUndoSplit();

            return;
        }

        $this->validate(FeeSplitUndoRequest::rulesFor('undoReason'), [
            'undoReason.required' => __('Say why the quarters are being put back.'),
        ], ['undoReason' => __('reason')]);

        try {
            app(FeeInstalmentSplitService::class)->undo($split, $this->undoReason);
        } catch (DomainRefusal $refusal) {
            $this->cancelUndoSplit();
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->cancelUndoSplit();
        $this->afterSplitChange();
        $this->toast(__('Back to the quarterly bills.'));
    }

    /**
     * What the drawer and the "Paid monthly" list show.
     *
     * @return array{can: bool, options: array<int, string>, siblings: list<string>, preview: array<string, mixed>|null, active: list<array<string, mixed>>, undo: array<string, mixed>|null}
     */
    protected function splitView(?Student $student): array
    {
        $empty = ['can' => false, 'options' => [], 'siblings' => [], 'preview' => null, 'active' => [], 'undo' => null];

        if ($student === null || ! auth()->user()?->can('fees.split')) {
            return $empty;
        }

        $service = app(FeeInstalmentSplitService::class);
        $session = $this->splitSession();
        $active = $service->activeSplits($session, $student);

        $view = [
            'can' => true,
            'options' => $service->options($session, $student),
            'siblings' => [],
            'preview' => null,
            'active' => $active,
            'undo' => null,
        ];

        if ($this->splitOpen) {
            $view['siblings'] = $student->siblings()
                ->filter(fn (Student $s) => $s->enrollments()->where('academic_session_id', $session->id)->exists())
                ->map(fn (Student $s) => $s->fullName())
                ->values()
                ->all();

            if ($this->splitFromSeq) {
                $view['preview'] = $service->preview($session, $student, (int) $this->splitFromSeq, $this->splitSiblings);
            }
        }

        if ($this->undoSplitId) {
            $row = collect($active)->first(fn (array $a) => (int) $a['split']->id === (int) $this->undoSplitId);

            $view['undo'] = $row === null ? null : [
                'months' => count($row['months']),
                'total' => Money::rupees($row['total']),
            ];
        }

        return $view;
    }

    /** The figures moved: a component refreshes what it holds. */
    protected function afterSplitChange(): void {}

    private function splitSession(): AcademicSession
    {
        return AcademicSession::query()->findOrFail(app(SchoolContext::class)->sessionId());
    }
}

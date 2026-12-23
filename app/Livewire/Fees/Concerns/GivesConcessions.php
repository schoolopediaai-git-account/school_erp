<?php

namespace App\Livewire\Fees\Concerns;

use App\Exceptions\DomainRefusal;
use App\Http\Requests\FeeCounterConcessionRequest;
use App\Models\FeeConcession;
use App\Models\FeeConcessionGrant;
use App\Models\Student;
use App\Services\FeeCalculationService;
use App\Services\FeeCounterConcessionService;
use App\Support\Context\SchoolContext;
use App\Support\Fees\FeeRules;
use App\Support\Fees\Money;
use Illuminate\Support\Facades\Gate;

/**
 * "Give one from the list" on the Collect fees side panel (owner, 2026-10-14):
 * grant one of the school's concessions while the parent is at the counter -
 * the same grant as the Concessions page, with its approval. A rupee figure
 * typed on the spot is not here: it sits inline in "Take the payment", beside
 * Waive off, and is given with the payment (CollectFees::takePayment).
 *
 * Everything is FeeCounterConcessionService's; this holds what was picked,
 * shows what it would come to, and asks before giving. The component says
 * whose fees are open (concessionStudent()) and refreshes its own figures
 * after (afterConcessionGiven()).
 */
trait GivesConcessions
{
    /** The "Give one from the list" drawer is open. */
    public bool $concessionOpen = false;

    /** Which concession from the list, and an optional note. */
    public string $concessionId = '';

    public string $concessionNote = '';

    /** The "Give" asked for, waiting on the yes. */
    public bool $concessionConfirm = false;

    abstract protected function concessionStudent(): ?Student;

    /** @return list<int> the months ticked under the payment form */
    abstract protected function concessionTicked(): array;

    abstract protected function concessionDate(): string;

    public function openConcession(): void
    {
        $this->authorizeConcession();

        $this->resetConcession();
        $this->concessionOpen = true;
    }

    public function closeConcession(): void
    {
        $this->concessionOpen = false;
        $this->resetConcession();
    }

    /** "Give": checks what was picked, then asks, naming the consequence. */
    public function askConcession(): void
    {
        $this->authorizeConcession();
        $this->validateConcession();

        $this->concessionConfirm = true;
    }

    public function cancelConcession(): void
    {
        $this->concessionConfirm = false;
    }

    /** The yes: grant it. */
    public function confirmConcession(): void
    {
        $this->concessionConfirm = false;
        $this->authorizeConcession();

        $student = $this->concessionStudent();

        if ($student === null) {
            return;
        }

        $this->validateConcession();

        try {
            // This school's list only (BelongsToSchool scopes the query).
            $concession = FeeConcession::query()->find((int) $this->concessionId);

            if ($concession === null) {
                $this->addError('concessionId', __('Pick a concession from the list.'));

                return;
            }

            $grant = app(FeeCounterConcessionService::class)->grant($student, $concession, $this->concessionNote);

            $message = $grant->status === FeeConcessionGrant::PENDING
                ? __(':name given — waiting for approval. Nothing comes off until it is approved.', ['name' => $concession->name])
                : __(':name given and applied to the fees.', ['name' => $concession->name]);
        } catch (DomainRefusal $refusal) {
            $refusal->field === 'concessionId'
                ? $this->addError('concessionId', $refusal->getMessage())
                : $this->toastError($refusal->getMessage());

            return;
        }

        $this->closeConcession();
        $this->afterConcessionGiven();
        $this->toast($message);
    }

    /**
     * What the drawer and the "Concessions this session" line show.
     *
     * @return array<string, mixed>
     */
    protected function concessionView(?Student $student): array
    {
        $session = app(SchoolContext::class)->session();
        $can = $student !== null && Gate::allows('fees.concession') && Gate::allows('fees.concession:add');
        $closed = $session === null || $session->isClosed();

        $view = [
            'can' => $can && ! $closed,
            'grants' => [],
            'given' => [],
            'options' => [],
            'listPreview' => null,
            'limit' => FeeRules::counterConcessionLimit(),
            'canApprove' => Gate::allows('fees.concession.approve'),
            'confirm' => null,
        ];

        if ($student === null || ! Gate::allows('fees.concession')) {
            return $view;
        }

        $service = app(FeeCounterConcessionService::class);
        $view['grants'] = $service->grants($student);
        $view['given'] = app(FeeCalculationService::class)->counterConcessions($student);

        // No concession in use on the Concessions page yet: the strip offers a
        // shortcut there instead of an empty list (owner, 2026-11-18).
        $view['noneSetUp'] = ! FeeConcession::query()->where('is_active', true)->exists();

        if (! $this->concessionOpen || ! $view['can']) {
            return $view;
        }

        $view['options'] = $service->options($student);

        if ($this->concessionId !== '' && isset($view['options'][(int) $this->concessionId])) {
            $concession = FeeConcession::query()->with('heads')->find((int) $this->concessionId);

            if ($concession) {
                $view['listPreview'] = ['concession' => $concession] + $service->grantPreview($student, $concession, $this->concessionDate());
            }
        }

        if ($this->concessionConfirm && $view['listPreview'] !== null) {
            $lp = $view['listPreview'];
            $view['confirm'] = $lp['needs_approval']
                ? __(':name is recorded for :student and waits for approval. Nothing comes off until somebody approves it on Concessions.', ['name' => $lp['concession']->name, 'student' => $student->fullName()])
                : __(':name is given to :student. :saves comes off the unpaid fees now, and it keeps coming off later instalments until it is revoked.', ['name' => $lp['concession']->name, 'student' => $student->fullName(), 'saves' => Money::rupees($lp['saves'])]);
        }

        return $view;
    }

    /** The figures moved: a component refreshes what it holds. */
    protected function afterConcessionGiven(): void {}

    // -------------------------------------------------------------- internal

    private function authorizeConcession(): void
    {
        abort_unless(auth()->user()?->can('fees.concession') && auth()->user()->can('fees.concession:add'), 403);
    }

    private function validateConcession(): void
    {
        $this->validate(FeeCounterConcessionRequest::listRules(['concession' => 'concessionId', 'note' => 'concessionNote']), [
            'concessionId.required' => __('Pick a concession from the list.'),
        ], [
            'concessionId' => __('concession'),
            'concessionNote' => __('note'),
        ]);
    }

    private function resetConcession(): void
    {
        $this->reset(['concessionId', 'concessionNote', 'concessionConfirm']);
        $this->resetValidation(['concessionId', 'concessionNote']);
    }
}

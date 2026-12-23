<?php

namespace App\Livewire\Fees\Concerns;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Models\Student;
use App\Services\PreviousYearDuesService;
use App\Support\Fees\Money;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;

/**
 * "Previous year fees" on the Collect fees side panel (owner, 2026-10-24): a
 * student who did not pay last year's fees gets one line, "Previous year
 * pending fees (2025-26)", in this year's fees - paid at once through the
 * normal Collect, or left owed. Removed again, with a reason, while nothing
 * is paid on it.
 *
 * Everything is PreviousYearDuesService's: the suggestion from the previous
 * session, the carry forward of its unpaid lines, the line itself and taking
 * it back. This holds what was typed and asks. The component says whose fees
 * are open (previousDuesStudent()) and refreshes its own figures after
 * (afterPreviousDuesChange()).
 */
trait AddsPreviousYearDues
{
    /** The "Previous year fees" drawer is open. */
    public bool $prevOpen = false;

    /** Bring the previous session's unpaid lines forward into this line. */
    public bool $prevCarry = false;

    public string $prevAmount = '';

    /** The year the money is for - "2025-26". */
    public string $prevYear = '';

    public string $prevNote = '';

    /**
     * What the previous session in this ERP still has owed, read when the
     * drawer opens.
     *
     * @var array{session_id: ?int, session_name: ?string, amount: string, demand_ids: list<int>}|null
     */
    #[Locked]
    public ?array $prevSuggestion = null;

    /** The line "Remove" is asking about. */
    #[Locked]
    public ?int $prevRemoveId = null;

    public string $prevRemoveReason = '';

    abstract protected function previousDuesStudent(): ?Student;

    abstract protected function afterPreviousDuesChange(): void;

    #[Can('fees.previous_dues')]
    public function openPreviousDues(): void
    {
        $student = $this->previousDuesStudent();

        if ($student === null) {
            return;
        }

        $this->resetPreviousDues();
        $suggestion = app(PreviousYearDuesService::class)->suggestion($student);
        $this->prevSuggestion = $suggestion;

        // Owed in the ERP's own previous session: that figure and that year,
        // brought forward unless the cashier unticks it. Nothing there: the
        // cashier types both (years before this ERP).
        $owed = bccomp($suggestion['amount'], '0', 2) > 0;
        $this->prevCarry = $owed;
        $this->prevAmount = $owed ? $suggestion['amount'] : '';
        $this->prevYear = (string) ($suggestion['session_name'] ?? '');
        $this->prevOpen = true;
    }

    public function closePreviousDues(): void
    {
        $this->prevOpen = false;
        $this->resetPreviousDues();
    }

    /** Ticked again: the figure and the year go back to the previous session's. */
    public function updatedPrevCarry(): void
    {
        $this->resetValidation(['prevAmount', 'prevYear', 'prevCarry']);

        if ($this->prevCarry && $this->prevSuggestion !== null) {
            $this->prevAmount = $this->prevSuggestion['amount'];
            $this->prevYear = (string) ($this->prevSuggestion['session_name'] ?? $this->prevYear);
        }
    }

    #[Can('fees.previous_dues')]
    public function savePreviousDues(): void
    {
        $student = $this->previousDuesStudent();

        if ($student === null) {
            return;
        }

        $this->validate([
            'prevAmount' => ['required', 'numeric', 'gt:0', 'max:9999999'],
            'prevYear' => ['required', 'string', 'max:40'],
            'prevNote' => ['nullable', 'string', 'max:500'],
            'prevCarry' => ['boolean'],
        ], [
            'prevAmount.required' => __('Type how much is still owed from that year.'),
            'prevAmount.gt' => __('The amount must be more than ₹0.'),
            'prevYear.required' => __('Say which year these fees are for, like 2025-26.'),
        ], [
            'prevAmount' => __('amount'),
            'prevYear' => __('year'),
            'prevNote' => __('note'),
        ]);

        $amount = number_format(Money::paise((float) $this->prevAmount), 2, '.', '');

        try {
            app(PreviousYearDuesService::class)->add($student, [
                'amount' => $amount,
                'for_year' => trim($this->prevYear),
                'note' => trim($this->prevNote) !== '' ? trim($this->prevNote) : null,
                'carry' => $this->prevCarry,
            ], (int) auth()->id());
        } catch (DomainRefusal $refusal) {
            $field = match ($refusal->field) {
                'amount' => 'prevAmount',
                'for_year' => 'prevYear',
                'note' => 'prevNote',
                'carry' => 'prevCarry',
                default => null,
            };

            $field !== null
                ? $this->addError($field, $refusal->getMessage())
                : $this->toastError($refusal->getMessage());

            return;
        }

        $year = trim($this->prevYear);
        $this->closePreviousDues();
        $this->afterPreviousDuesChange();

        $this->toast(__(':amount for :year added to the fees. It can be paid now, or later.', [
            'amount' => Money::rupees((float) $amount),
            'year' => $year,
        ]));
    }

    /** "Remove" on the line: asks first, with a reason. */
    #[Can('fees.previous_dues')]
    public function askRemovePreviousDues(int $demandId): void
    {
        $line = $this->previousDuesLine($demandId);

        $this->prevRemoveId = $line !== null && bccomp((string) $line['paid'], '0', 2) <= 0 ? $demandId : null;
        $this->reset('prevRemoveReason');
        $this->resetValidation('prevRemoveReason');
    }

    public function cancelRemovePreviousDues(): void
    {
        $this->prevRemoveId = null;
        $this->reset('prevRemoveReason');
        $this->resetValidation('prevRemoveReason');
    }

    #[Can('fees.previous_dues')]
    public function confirmRemovePreviousDues(): void
    {
        $id = $this->prevRemoveId;

        if ($id === null || $this->previousDuesLine($id) === null) {
            $this->cancelRemovePreviousDues();

            return;
        }

        $this->validate(['prevRemoveReason' => ['required', 'string', 'max:200']], [
            'prevRemoveReason.required' => __('Say why this is being taken off the fees.'),
        ], ['prevRemoveReason' => __('reason')]);

        try {
            app(PreviousYearDuesService::class)->remove($id, trim($this->prevRemoveReason), (int) auth()->id());
        } catch (DomainRefusal $refusal) {
            if ($refusal->field === 'reason') {
                $this->addError('prevRemoveReason', $refusal->getMessage());

                return;
            }

            $this->cancelRemovePreviousDues();
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->cancelRemovePreviousDues();
        $this->afterPreviousDuesChange();
        $this->toast(__('Previous year pending fees taken off.'));
    }

    /**
     * What the screen needs: whether this person may add or remove, the
     * student's previous-year lines this session keyed by bill line, and the
     * line "Remove" is asking about.
     *
     * @return array{can: bool, lines: array<int, array<string, mixed>>, removing: array<string, mixed>|null}
     */
    protected function previousDuesView(?Student $student): array
    {
        $lines = [];

        if ($student !== null) {
            foreach (app(PreviousYearDuesService::class)->lines($student) as $line) {
                $lines[(int) $line['id']] = $line;
            }
        }

        return [
            'can' => $student !== null && Gate::allows('fees.previous_dues'),
            'lines' => $lines,
            'removing' => $this->prevRemoveId !== null ? ($lines[$this->prevRemoveId] ?? null) : null,
        ];
    }

    /** @return array<string, mixed>|null one of the open student's previous-year lines */
    private function previousDuesLine(int $demandId): ?array
    {
        $student = $this->previousDuesStudent();

        if ($student === null) {
            return null;
        }

        foreach (app(PreviousYearDuesService::class)->lines($student) as $line) {
            if ((int) $line['id'] === $demandId) {
                return $line;
            }
        }

        return null;
    }

    private function resetPreviousDues(): void
    {
        $this->reset(['prevCarry', 'prevAmount', 'prevYear', 'prevNote', 'prevSuggestion']);
        $this->resetValidation(['prevAmount', 'prevYear', 'prevNote', 'prevCarry']);
    }
}

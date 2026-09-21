<?php

namespace App\Livewire\Fees;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\FeeReceipt;
use App\Models\Student;
use App\Services\FeeCalculationService;
use App\Services\FeeCollectionService;
use App\Support\Context\SchoolContext;
use App\Support\Fees\FeeRules;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The counter (M08-08).
 *
 * Three things a cashier does, and nothing else: find the student, see what is
 * owed, take a figure. **There is no field on this screen that changes what a
 * student owes** - the amounts, the concession and the fine are all computed by
 * `FeeCalculationService` and shown read-only. That is the single biggest
 * difference from the system being replaced, where the same screen let anybody
 * retype the fee, the concession and the fine, and recorded none of it.
 *
 * Relief still exists; it is simply not a cell in this table. Waiving a fine
 * and adjusting a bill are separate, reasoned, ability-gated actions (M08-26).
 *
 * The student is found by typing, not by rendering four hundred names into a
 * `<select>` - the legacy screen was a megabyte of HTML before a cashier had
 * done anything.
 */
class CollectFees extends Component
{
    use InteractsWithToasts;

    #[Url]
    public string $search = '';

    #[Url(as: 'student')]
    public ?int $studentId = null;

    /** What is being paid, and how. */
    public string $amount = '';

    public string $modeCode = 'CASH';

    public string $instrumentNo = '';

    public string $bankName = '';

    public string $remark = '';

    public string $payDate = '';

    /** The receipt just issued, so the screen can offer to print it. */
    public ?int $lastReceiptId = null;

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);

        $this->payDate = now()->toDateString();
    }

    public function updatedSearch(): void
    {
        // A new search is a new student; do not carry the old one's figures.
        if ($this->search === '') {
            $this->clearStudent();
        }
    }

    public function choose(int $id): void
    {
        $this->studentId = $id;
        $this->search = '';
        $this->reset(['amount', 'instrumentNo', 'bankName', 'remark', 'lastReceiptId']);
    }

    public function clearStudent(): void
    {
        $this->studentId = null;
        $this->reset(['amount', 'instrumentNo', 'bankName', 'remark', 'lastReceiptId']);
    }

    /** Offer the whole outstanding figure, so the common case is one click. */
    public function payAll(): void
    {
        $student = $this->student();

        if ($student === null) {
            return;
        }

        $this->amount = (string) app(FeeCalculationService::class)
            ->quote($student, $this->payDate)['total'];
    }

    public function collect(): void
    {
        abort_unless(auth()->user()?->can('fees.collect'), 403);

        $student = $this->student();

        if ($student === null) {
            $this->toastError(__('Pick a student first.'));

            return;
        }

        $this->validate([
            'amount' => ['required', 'numeric', 'min:1'],
            'modeCode' => ['required', 'string'],
            'payDate' => ['required', 'date'],
        ], attributes: [
            'amount' => __('amount'),
            'modeCode' => __('payment mode'),
            'payDate' => __('date'),
        ]);

        try {
            $receipt = app(FeeCollectionService::class)->collect($student, (float) $this->amount, [
                'mode_code' => $this->modeCode,
                'instrument_no' => $this->instrumentNo ?: null,
                'bank_name' => $this->bankName ?: null,
                'remark' => $this->remark ?: null,
                'on' => $this->payDate,
            ]);

            $this->lastReceiptId = $receipt->id;
            $this->reset(['amount', 'instrumentNo', 'bankName', 'remark']);

            $this->toast(__('Receipt :no — :amount collected.', [
                'no' => $receipt->receipt_no,
                'amount' => Money::rupees((float) $receipt->total_amount),
            ]));
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());
        }
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $student = $this->student();
        $sums = app(FeeCalculationService::class);

        return view('livewire.fees.collect-fees', [
            'matches' => $this->matches(),
            'student' => $student,
            'enrollment' => $student?->enrollments()
                ->where('academic_session_id', app(SchoolContext::class)->sessionId())
                ->with(['schoolClass', 'section'])
                ->first(),
            'quote' => $student ? $sums->quote($student, $this->payDate) : null,
            'history' => $student
                ? FeeReceipt::where('student_id', $student->id)->latest('id')->limit(8)->with('mode')->get()
                : collect(),
            'modes' => app(LookupCatalogue::class)->options('payment_mode'),
            'lastReceipt' => $this->lastReceiptId ? FeeReceipt::with('lines')->find($this->lastReceiptId) : null,
            // Shown quietly on the screen: these figures follow rules that are
            // proposed, not yet signed (M08-01).
            'unsigned' => FeeRules::unsigned(),
        ]);
    }

    // -------------------------------------------------------------- internal

    private function student(): ?Student
    {
        return $this->studentId ? Student::find($this->studentId) : null;
    }

    /**
     * Students matching what has been typed.
     *
     * Name, admission number or a mobile number - the three things a parent at
     * the counter can actually produce. The mobile is looked for on the
     * guardians as well as on the student's emergency contact, because the
     * number a parent quotes is usually their own.
     *
     * Capped, because a cashier does not read a hundred rows; they type another
     * letter.
     */
    private function matches()
    {
        if (mb_strlen(trim($this->search)) < 2 || $this->studentId !== null) {
            return collect();
        }

        $term = '%'.trim($this->search).'%';

        return Student::query()
            ->where(fn ($q) => $q->where('first_name', 'like', $term)
                ->orWhere('last_name', 'like', $term)
                ->orWhere('admission_no', 'like', $term)
                ->orWhere('emergency_mobile', 'like', $term)
                ->orWhereHas('guardians', fn ($g) => $g->where('mobile', 'like', $term)))
            ->with(['enrollments' => fn ($q) => $q->where('academic_session_id', app(SchoolContext::class)->sessionId())->with('schoolClass')])
            ->orderBy('first_name')
            ->limit(12)
            ->get();
    }
}

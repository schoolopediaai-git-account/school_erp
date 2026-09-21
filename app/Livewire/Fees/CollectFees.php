<?php

namespace App\Livewire\Fees;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\FeeReceipt;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\FeeCalculationService;
use App\Services\FeeCollectionService;
use App\Support\Context\SchoolContext;
use App\Support\Fees\FeeRules;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\DB;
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

    /**
     * Narrow the search to a class, and a section of it. With a class chosen
     * the list shows that class without anything typed - a cashier taking a
     * class's fees in turn walks down it.
     */
    #[Url]
    public ?int $class = null;

    #[Url]
    public ?int $section = null;

    /** The student open in the side panel. */
    #[Url(as: 'student')]
    public ?int $studentId = null;

    /**
     * What the side panel shows: 'collect' - take a payment, with the fees
     * assigned - or 'details', the assigned fees and dues as a report.
     */
    #[Url(as: 'view')]
    public string $panel = 'collect';

    /** What is being paid, and how. */
    public string $amount = '';

    public string $modeCode = 'CASH';

    public string $instrumentNo = '';

    public string $bankName = '';

    public string $remark = '';

    /**
     * Given up at the counter, with a reason (needs fees.waive). Taken off
     * before the payment, so the amount to pay is what is left.
     */
    public string $waive = '';

    public string $waiveReason = '';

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

    /** A new class brings its own sections; one it does not run is dropped. */
    public function updatedClass(): void
    {
        if ($this->section && ! array_key_exists($this->section, $this->sectionOptions())) {
            $this->section = null;
        }
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'class', 'section']);
    }

    /**
     * Details: the side panel open on the student's assigned fees and dues,
     * as a report. The list stays behind it - search, class and section - so
     * closing it lands the cashier where they were.
     */
    public function choose(int $id): void
    {
        $this->studentId = $id;
        $this->panel = 'details';
        $this->reset(['amount', 'instrumentNo', 'bankName', 'remark', 'lastReceiptId', 'waive', 'waiveReason']);
        $this->resetValidation();
    }

    /**
     * Collect: the side panel open on taking a payment, the amount already
     * filled with everything outstanding - the parent who pays it all.
     */
    public function collectFor(int $id): void
    {
        abort_unless(auth()->user()?->can('fees.collect'), 403);

        $student = Student::find($id);

        if (! $student) {
            return;
        }

        $this->studentId = $student->id;
        $this->panel = 'collect';
        $this->reset(['instrumentNo', 'bankName', 'remark', 'lastReceiptId', 'waive', 'waiveReason']);
        $this->resetValidation();

        $total = app(FeeCalculationService::class)->quote($student, $this->payDate)['total'];
        $this->amount = $total > 0 ? (string) $total : '';
    }

    /** Switch the open panel between taking a payment and the dues report. */
    public function showPanel(string $panel): void
    {
        $this->panel = in_array($panel, ['collect', 'details'], true) ? $panel : 'collect';
    }

    /** What is waived comes off what is paid: the amount follows it. */
    public function updatedWaive(): void
    {
        $student = $this->student();

        if ($student === null) {
            return;
        }

        $total = app(FeeCalculationService::class)->quote($student, $this->payDate)['total'];
        $left = max(0.0, Money::paise($total - (float) ($this->waive === '' ? 0 : $this->waive)));
        $this->amount = $left > 0 ? (string) $left : '0';
    }

    public function clearStudent(): void
    {
        $this->studentId = null;
        $this->reset(['amount', 'instrumentNo', 'bankName', 'remark', 'lastReceiptId', 'waive', 'waiveReason']);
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
        $this->takePayment($this->student());
    }

    /**
     * One way money is taken, whichever panel it starts from: the
     * same rules, the same service, the same receipt.
     */
    private function takePayment(?Student $student): void
    {
        abort_unless(auth()->user()?->can('fees.collect'), 403);

        if ($student === null) {
            $this->toastError(__('Pick a student first.'));

            return;
        }

        $waiving = $this->waive !== '' && (float) $this->waive > 0;

        abort_if($waiving && ! auth()->user()?->can('fees.waive'), 403);

        $this->validate([
            // Nothing to pay is fine when the whole balance is being waived.
            'amount' => ['required', 'numeric', $waiving ? 'min:0' : 'min:1'],
            'modeCode' => ['required', 'string'],
            'payDate' => ['required', 'date'],
            'waive' => ['nullable', 'numeric', 'min:0'],
            'waiveReason' => [$waiving ? 'required' : 'nullable', 'string', 'max:200'],
        ], [
            'waiveReason.required' => __('Say why this is being waived.'),
        ], [
            'amount' => __('amount'),
            'modeCode' => __('payment mode'),
            'payDate' => __('date'),
            'waive' => __('waive off'),
            'waiveReason' => __('reason'),
        ]);

        $paying = (float) $this->amount > 0;

        try {
            // The waiver and the payment stand or fall together.
            $receipt = DB::transaction(function () use ($student, $waiving, $paying) {
                if ($waiving) {
                    app(FeeCollectionService::class)->waiveOff($student, (float) $this->waive, $this->waiveReason, $this->payDate);
                }

                return $paying
                    ? app(FeeCollectionService::class)->collect($student, (float) $this->amount, [
                        'mode_code' => $this->modeCode,
                        'instrument_no' => $this->instrumentNo ?: null,
                        'bank_name' => $this->bankName ?: null,
                        'remark' => $this->remark ?: null,
                        'on' => $this->payDate,
                    ])
                    : null;
            });
        } catch (DomainRefusal $refusal) {
            $refusal->field
                ? $this->addError($refusal->field, $refusal->getMessage())
                : $this->toastError($refusal->getMessage());

            return;
        }

        $waived = $waiving ? Money::rupees((float) $this->waive) : null;
        $this->reset(['amount', 'instrumentNo', 'bankName', 'remark', 'waive', 'waiveReason']);

        if ($receipt === null) {
            $this->toast(__(':amount waived. Nothing was left to pay.', ['amount' => $waived]));

            return;
        }

        $this->lastReceiptId = $receipt->id;

        $this->toast($waived
            ? __('Receipt :no — :amount collected, :waived waived.', ['no' => $receipt->receipt_no, 'amount' => Money::rupees((float) $receipt->total_amount), 'waived' => $waived])
            : __('Receipt :no — :amount collected.', ['no' => $receipt->receipt_no, 'amount' => Money::rupees((float) $receipt->total_amount)]));
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $student = $this->student();
        $sums = app(FeeCalculationService::class);

        return view('livewire.fees.collect-fees', [
            'matches' => $this->matches(),
            'classes' => SchoolClass::query()->where('is_active', true)->ordered()->pluck('name', 'id')->all(),
            'sections' => $this->sectionOptions(),
            'student' => $student,
            // Every fee assigned this session, paid or not: the list under the
            // payment form, and the dues report under Details.
            'sheet' => $student ? $sums->sheet($student, $this->payDate) : null,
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
        $typed = mb_strlen(trim($this->search)) >= 2;

        // Something to go on: two letters, or a class to list. The list stays
        // behind the side panel and the dialog, so it is still there after.
        if (! $typed && ! $this->class) {
            return collect();
        }

        $term = '%'.trim($this->search).'%';
        $sessionId = app(SchoolContext::class)->sessionId();

        return Student::query()
            ->when($typed, fn ($query) => $query->where(fn ($q) => $q->where('first_name', 'like', $term)
                ->orWhere('last_name', 'like', $term)
                ->orWhere('admission_no', 'like', $term)
                ->orWhere('emergency_mobile', 'like', $term)
                ->orWhereHas('guardians', fn ($g) => $g->where('mobile', 'like', $term))))
            ->when($this->class, fn ($query) => $query->whereHas('enrollments', fn ($e) => $e
                ->where('academic_session_id', $sessionId)
                ->where('school_class_id', $this->class)
                ->when($this->section, fn ($e) => $e->where('section_id', $this->section))))
            ->with(['enrollments' => fn ($q) => $q->where('academic_session_id', $sessionId)->with(['schoolClass', 'section'])])
            ->orderBy('first_name')
            // A whole section fits; a typed search is read at a glance.
            ->limit($typed ? 12 : 60)
            ->get();
    }

    /**
     * The sections the chosen class runs, as it runs them.
     *
     * @return array<int, string>
     */
    private function sectionOptions(): array
    {
        if (! $this->class) {
            return [];
        }

        return SchoolClass::query()->with('sections')->find($this->class)?->sections
            ->where('pivot.is_active', true)
            ->pluck('name', 'id')
            ->all() ?? [];
    }
}

<?php

namespace App\Livewire\Payroll;

use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Payroll\PayrollDeduction;
use App\Services\LeaveService;
use App\Services\Payroll\PayrollDeductionService;
use App\Support\Fees\Money;
use App\Support\Payroll\Rupees;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use RuntimeException;

/**
 * Payroll -> Deduction approval (M16, payroll design §5.4, §16.3).
 *
 * The month's proposed cuts - absent, half day, unpaid leave, leave beyond
 * the balance, lates - one row a day, and the principal's decision on each:
 * cut it, forgive it (with a reason), or count it as paid leave. Nothing is
 * cut from a salary until it is decided here.
 *
 * Thin by ADR-002: every rule is in PayrollDeductionService.
 */
class DeductionApprovals extends Component
{
    use InteractsWithToasts, WithPagination;

    /** The status filter's "every row". */
    public const ALL = 'all';

    /** Y-m */
    #[Url(as: 'month')]
    public string $month = '';

    #[Url(as: 'staff')]
    public ?int $staffId = null;

    /** A PayrollDeduction status, or 'all' for every row. */
    #[Url(as: 'show')]
    public string $status = PayrollDeduction::STATUS_PENDING;

    /** The row being forgiven - the reason box is open for it. */
    public ?int $waivingId = null;

    public string $waiveNote = '';

    /** The row being turned into leave - the leave picker is open for it. */
    public ?int $convertingId = null;

    public ?int $convertTypeId = null;

    public bool $confirmingAll = false;

    public function mount(): void
    {
        $this->authorize('payroll.approve_deductions');

        $this->month = $this->validMonth($this->month) ?? now()->format('Y-m');

        if ($this->status !== self::ALL && ! in_array($this->status, PayrollDeduction::STATUSES, true)) {
            $this->status = PayrollDeduction::STATUS_PENDING;
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['staffId', 'status', 'month'], true)) {
            $this->month = $this->validMonth($this->month) ?? now()->format('Y-m');
            $this->resetPage();
            $this->closeDialogs();
        }
    }

    public function shiftMonth(int $by): void
    {
        $this->month = Carbon::createFromFormat('Y-m-d', $this->month.'-01')->addMonths($by)->format('Y-m');
        $this->resetPage();
        $this->closeDialogs();
    }

    // ------------------------------------------------------------ actions

    /** Read the register and the leave book again and bring the proposals in line. */
    public function refresh(PayrollDeductionService $deductions): void
    {
        $this->authorize('payroll.approve_deductions');

        [$year, $month] = $this->yearAndMonth();

        try {
            $written = $deductions->propose($year, $month);
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->resetPage();
        $this->toast(trans_choice('{0}Proposals are up to date.|{1}1 new day to decide.|[2,*]:count new days to decide.', $written, ['count' => $written]));
    }

    public function cut(int $id, PayrollDeductionService $deductions): void
    {
        $this->decide($deductions, $id, PayrollDeduction::STATUS_DEDUCT);
    }

    public function startWaive(int $id): void
    {
        $this->closeDialogs();
        $this->waivingId = $id;
    }

    public function waive(PayrollDeductionService $deductions): void
    {
        if ($this->waivingId === null) {
            return;
        }

        $this->validate(['waiveNote' => ['required', 'string', 'max:255']], [
            'waiveNote.required' => __('Say why the day is forgiven — it stays on the record.'),
        ]);

        if ($this->decide($deductions, $this->waivingId, PayrollDeduction::STATUS_WAIVE, $this->waiveNote, errorField: 'waiveNote')) {
            $this->closeDialogs();
        }
    }

    public function startConvert(int $id): void
    {
        $this->closeDialogs();
        $this->convertingId = $id;
    }

    public function convert(PayrollDeductionService $deductions): void
    {
        if ($this->convertingId === null) {
            return;
        }

        $this->validate(['convertTypeId' => ['required', 'integer']], [
            'convertTypeId.required' => __('Choose the kind of leave to count the day as.'),
        ]);

        if ($this->decide($deductions, $this->convertingId, PayrollDeduction::STATUS_CONVERT, null, (int) $this->convertTypeId, 'convertTypeId')) {
            $this->closeDialogs();
        }
    }

    public function approveAll(PayrollDeductionService $deductions): void
    {
        $this->authorize('payroll.approve_deductions');

        [$year, $month] = $this->yearAndMonth();

        try {
            $count = $deductions->decideAll($year, $month, $this->staffId ?: null);
        } catch (RuntimeException $e) {
            $this->confirmingAll = false;
            $this->toastError($e->getMessage());

            return;
        }

        $this->confirmingAll = false;
        $this->toast(trans_choice('{0}Nothing was waiting.|{1}1 day will be cut.|[2,*]:count days will be cut.', $count, ['count' => $count]));
    }

    public function closeDialogs(): void
    {
        $this->waivingId = null;
        $this->waiveNote = '';
        $this->convertingId = null;
        $this->convertTypeId = null;
        $this->confirmingAll = false;
        $this->resetValidation();
    }

    // ------------------------------------------------------------ render

    #[Layout('components.layouts.app')]
    public function render(PayrollDeductionService $deductions, LeaveService $leave): View
    {
        [$year, $month] = $this->yearAndMonth();
        $staffId = $this->staffId ?: null;

        $rows = $deductions->pageForMonth($year, $month, $staffId, $this->status === self::ALL ? null : $this->status);
        $estimates = $deductions->estimates($rows->getCollection());
        $summary = $deductions->monthSummary($year, $month, $staffId);

        $pending = $this->confirmingAll ? $deductions->forMonth($year, $month, $staffId, PayrollDeduction::STATUS_PENDING) : collect();
        $converting = $this->convertingId ? PayrollDeduction::query()->with('staff')->find($this->convertingId) : null;
        $waiving = $this->waivingId ? PayrollDeduction::query()->with('staff')->find($this->waivingId) : null;

        return view('livewire.payroll.deduction-approvals', [
            'rows' => $rows,
            'estimates' => $estimates,
            'summary' => $summary,
            'locked' => $locked = $deductions->isLocked($year, $month),
            'monthLabel' => Carbon::create($year, $month, 1)->translatedFormat('F Y'),
            'isCurrentMonth' => $this->month === now()->format('Y-m'),
            'people' => $leave->staffOnRoll()->mapWithKeys(fn ($p) => [$p->id => $p->fullName()])->all(),
            'statusOptions' => self::statusLabels() + [self::ALL => __('Every decision')],
            'reasonLabels' => self::reasonLabels(),
            'waiving' => $waiving,
            'waivingAmount' => $waiving ? ($deductions->estimates([$waiving])[$waiving->id] ?? null) : null,
            'converting' => $converting,
            'leaveOptions' => $converting?->staff ? $this->leaveOptions($leave, $converting) : [],
            'pending' => $pending,
            'pendingAmount' => $pending->isEmpty() ? null : Rupees::money(Rupees::add(...array_values(array_filter($deductions->estimates($pending), fn ($a) => $a !== null)))),
            'guide' => self::guideSteps($locked),
        ]);
    }

    /**
     * The page's "Show me how" walk-through. Everybody on this page holds
     * payroll.approve_deductions, so no step is about a button they lack.
     * A locked month has nothing left to decide, so it is told so instead
     * of how to decide - the steps' text is in the page, and naming buttons
     * a frozen month does not show would only confuse. A step whose thing
     * is not on screen - the decide buttons on an empty month, Approve all
     * with nothing waiting - is skipped by x-guide.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private static function guideSteps(bool $locked): array
    {
        return array_values(array_filter([
            ['target' => '[data-guide="deduction-month"]', 'title' => __('Pick the month'), 'body' => __('Press ‹ or › to go to the month before or after.')],
            ['target' => '[data-guide="deduction-filters"]', 'title' => __('Whose days'), 'body' => __('Choose a Person to see only their days. Choose Showing to see the days waiting, cut, forgiven or made leave.')],
            ['target' => '[data-guide="deduction-summary"]', 'title' => __('The month at a glance'), 'body' => __('How many days are waiting for you, and how many you have cut, forgiven or made leave.')],
            $locked ? null : ['target' => '[data-guide="deduction-refresh"]', 'title' => __('Read the register again'), 'body' => __('If attendance or leave changed, press Refresh proposals. The list is made again from the register.')],
            $locked ? null : ['target' => '[data-guide="deduction-decide"]', 'title' => __('Decide each day'), 'body' => __('Press Cut to cut the day from salary. Press Forgive to let it go; you must write why. Press Make it leave to count it as paid leave instead.')],
            $locked ? null : ['target' => '[data-guide="deduction-all"]', 'title' => __('Cut them all'), 'body' => __('Press Approve all to cut every waiting day at once. The total is shown before anything is cut.')],
            $locked ? ['target' => '[data-guide="deduction-locked"]', 'title' => __('Locked month'), 'body' => __('This month’s salary is approved, so its decisions can no longer change.')] : null,
        ]));
    }

    /** @return array<string, string> */
    public static function statusLabels(): array
    {
        return [
            PayrollDeduction::STATUS_PENDING => __('Waiting'),
            PayrollDeduction::STATUS_DEDUCT => __('Cut'),
            PayrollDeduction::STATUS_WAIVE => __('Forgiven'),
            PayrollDeduction::STATUS_CONVERT => __('Made leave'),
        ];
    }

    /** @return array<string, string> */
    public static function reasonLabels(): array
    {
        return [
            PayrollDeduction::REASON_ABSENT => __('Absent, no approved leave'),
            PayrollDeduction::REASON_HALF_DAY => __('Half day'),
            PayrollDeduction::REASON_LWP => __('Leave without pay'),
            PayrollDeduction::REASON_OVER_BALANCE => __('Paid leave beyond the year’s balance'),
            PayrollDeduction::REASON_LATE => __('Late marks'),
        ];
    }

    /** "₹1,000" for the screen; whole rupees. */
    public static function rupees(?string $amount): string
    {
        return $amount === null ? '—' : Money::rupees((float) $amount, false);
    }

    // ------------------------------------------------------------ internals

    /** One decision, with any refusal shown against $errorField (or as a toast). */
    private function decide(PayrollDeductionService $deductions, int $id, string $status, ?string $note = null, ?int $leaveTypeId = null, ?string $errorField = null): bool
    {
        $this->authorize('payroll.approve_deductions');

        $row = PayrollDeduction::query()->find($id);

        if ($row === null) {
            $this->toastError(__('That day is no longer on the list. Refresh the proposals.'));

            return false;
        }

        try {
            $row = $deductions->decide($row, $status, $note, $leaveTypeId);
        } catch (RuntimeException $e) {
            $errorField ? $this->addError($errorField, $e->getMessage()) : $this->toastError($e->getMessage());

            return false;
        }

        $this->toast(match ($status) {
            PayrollDeduction::STATUS_DEDUCT => __(':name, :date: will be cut.', ['name' => $row->staff?->fullName(), 'date' => $row->date->format('d/m/Y')]),
            PayrollDeduction::STATUS_WAIVE => __(':name, :date: forgiven.', ['name' => $row->staff?->fullName(), 'date' => $row->date->format('d/m/Y')]),
            default => __(':name, :date: counted as :leave.', ['name' => $row->staff?->fullName(), 'date' => $row->date->format('d/m/Y'), 'leave' => $row->leaveType?->name]),
        });

        return true;
    }

    /**
     * The paid kinds of leave this person could take the day as, with what
     * is left of each. From the school's leave types, not a fixed list.
     *
     * @return array<int, string>
     */
    private function leaveOptions(LeaveService $leave, PayrollDeduction $row): array
    {
        return $leave->balances($row->staff)
            ->filter(fn (array $b) => $b['type']->is_paid)
            ->mapWithKeys(fn (array $b) => [$b['type']->id => $b['left'] === null
                ? __(':name — no limit', ['name' => $b['type']->name])
                : __(':name — :left left', ['name' => $b['type']->name, 'left' => rtrim(rtrim(number_format($b['left'], 1), '0'), '.') ?: '0'])])
            ->all();
    }

    /** @return array{0: int, 1: int} */
    private function yearAndMonth(): array
    {
        $month = $this->validMonth($this->month) ?? now()->format('Y-m');

        return array_map('intval', explode('-', $month));
    }

    private function validMonth(string $value): ?string
    {
        return preg_match('/^(20\d\d)-(0[1-9]|1[0-2])$/', $value) ? $value : null;
    }
}

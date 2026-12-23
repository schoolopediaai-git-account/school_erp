<?php

namespace App\Livewire\Fees;

use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Concerns\ReportsProgress;
use App\Models\FeeFineRule;
use App\Models\FeePlanInstalment;
use App\Services\FeeFineResetService;
use App\Services\FeePlanDatesService;
use App\Support\Context\SchoolContext;
use App\Support\Fees\FeeRules;
use App\Support\Fees\Money;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

/**
 * Fee setup → Settings → Late fee. The school's one late fee rule - how it
 * is worked out, how many days after a due date it starts, how much, and a
 * cap. It was its own tab (?tab=fine; owner, 2026-10-14) and is mounted in
 * the Settings drawer (FeeSettingsDrawer) since 2026-11-24.
 *
 * Under the rule, read only, every due date of the session on a plan some
 * fee head uses, with the day the late fee would start by the days typed
 * above (FeePlanDatesService::calendar).
 *
 * The rule belongs to the school, not to a session, so a closed session does
 * not lock it - as before. Saving needs fees.setup:edit.
 */
class LateFeeRule extends Component
{
    use InteractsWithToasts;
    use ReportsProgress;

    /**
     * How much the school's late fee is - one rule for every plan. When it
     * starts is the grace days.
     *
     * `applies_from` (Y-m-d or blank): only an instalment due on or after it
     * takes a late fee (owner, 2026-11-25).
     *
     * @var array{mode: string, grace_days: string, applies_from: string, amount: string, percent: string, max_months: string, cap_percent: string, one_time: bool}
     */
    public array $fine = ['mode' => '', 'grace_days' => '', 'applies_from' => '', 'amount' => '', 'percent' => '', 'max_months' => '', 'cap_percent' => '', 'one_time' => false];

    /**
     * "Remove unpaid late fees" asked: what would come off, for the confirm
     * box. Null - the box is shut.
     *
     * @var array{lines: int, students: int, amount: float}|null
     */
    public ?array $removing = null;

    /** "Work out late fees now" asked - the confirm box is open. */
    public bool $applying = false;

    public function mount(): void
    {
        abort_unless(Gate::allows('fees.setup'), 403);

        $this->loadFineRule();
    }

    /**
     * Save how much the late fee is. Applies to fines worked out from now
     * on; a fine already charged on a bill line stays as it was.
     */
    #[Can('fees.setup:edit')]
    public function saveFineRule(): void
    {
        $mode = $this->fine['mode'];
        $needsAmount = in_array($mode, [FeeRules::FINE_FLAT, FeeRules::FINE_PER_DAY, FeeRules::FINE_PER_MONTH_STEP], true);
        $monthly = $mode === FeeRules::FINE_PER_MONTH_STEP;

        $this->validate([
            'fine.mode' => ['required', 'in:'.implode(',', array_keys(self::fineModes()))],
            'fine.grace_days' => [$mode === FeeRules::FINE_NONE ? 'nullable' : 'required', 'integer', 'min:0', 'max:180'],
            'fine.applies_from' => ['nullable', 'date_format:Y-m-d'],
            'fine.amount' => [$needsAmount ? 'required' : 'nullable', 'numeric', 'min:0', 'max:100000'],
            'fine.percent' => [$mode === FeeRules::FINE_PERCENT_PER_MONTH ? 'required' : 'nullable', 'numeric', 'min:0', 'max:100'],
            'fine.max_months' => ['nullable', 'integer', 'min:1', 'max:24'],
            'fine.cap_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'fine.one_time' => ['boolean'],
        ], [
            'fine.amount.required' => match ($mode) {
                FeeRules::FINE_FLAT => __('Type the late fee in rupees - charged once when a fee is late.'),
                FeeRules::FINE_PER_MONTH_STEP => __('Type how many rupees are added for each month late.'),
                default => __('Type how many rupees are added for each day late.'),
            },
            'fine.percent.required' => __('Type the percent of the unpaid fee added for each month late.'),
            'fine.grace_days.required' => __('Type how many days after the due date the late fee starts - 0 for the day after.'),
        ], [
            'fine.grace_days' => __('days'),
            'fine.applies_from' => __('from date'),
            'fine.mode' => __('late fee'),
            'fine.amount' => __('amount'),
            'fine.percent' => __('percent'),
            'fine.max_months' => __('months'),
            'fine.cap_percent' => __('cap'),
        ]);

        FeeFineRule::query()->updateOrCreate([], [
            'mode' => $mode,
            'grace_days' => $this->fine['grace_days'] === '' ? 0 : (int) $this->fine['grace_days'],
            'applies_from' => $mode === FeeRules::FINE_NONE || $this->fine['applies_from'] === '' ? null : $this->fine['applies_from'],
            'amount' => $this->fine['amount'] === '' ? 0 : (float) $this->fine['amount'],
            'percent' => $this->fine['percent'] === '' ? 0 : (float) $this->fine['percent'],
            'max_months' => ! $monthly || $this->fine['max_months'] === '' ? null : (int) $this->fine['max_months'],
            'cap_percent' => $mode === FeeRules::FINE_NONE || $this->fine['cap_percent'] === '' ? null : (float) $this->fine['cap_percent'],
            'fine_on_one_time' => $mode !== FeeRules::FINE_NONE && (bool) $this->fine['one_time'],
        ]);

        $this->loadFineRule();
        // Saving the rule does not work out every bill again (owner, 2026-11-24):
        // the counter uses it at once, the other pages after "Work out late fees now".
        $this->toast(__('Late fee saved. Collect fees uses the new rule now. Press Work out late fees now so every page and report shows it too.'));
    }

    /** Open the confirm box for "Remove unpaid late fees", with what it takes off. */
    #[Can('fees.setup:edit')]
    public function askRemoveFines(): void
    {
        $this->removing = app(FeeFineResetService::class)->preview();
    }

    public function cancelRemoveFines(): void
    {
        $this->removing = null;
    }

    /**
     * Take every unpaid late fee off - a late fee paid stays - and stop the
     * late fee until "Work out late fees now" (owner, 2026-11-24).
     */
    #[Can('fees.setup:edit')]
    public function removeFines(): void
    {
        $done = app(FeeFineResetService::class)->removeUnpaid();
        $this->removing = null;

        $this->toast(__('Late fees removed: :amount from :students students. A late fee paid stays. No late fee is added until you press Work out late fees now.', [
            'amount' => Money::rupees($done['amount']),
            'students' => number_format($done['students']),
        ]));
    }

    #[Can('fees.setup:edit')]
    public function askApplyFines(): void
    {
        $this->applying = true;
    }

    public function cancelApplyFines(): void
    {
        $this->applying = false;
    }

    /** Turn the late fee on and add it by the rule for every student this session. */
    #[Can('fees.setup:edit')]
    public function applyFines(): void
    {
        $this->applying = false;
        $session = app(SchoolContext::class)->session();

        if ($session === null) {
            return;
        }

        // "120 of 450 students" on the page's busy cover while it runs.
        $this->progressSteps([
            ['label' => __('Working out late fees'), 'unit' => __('students')],
        ]);
        $done = app(FeeFineResetService::class)->applyAll($session, $this->progressReporter(1));
        $this->progressDone();

        $this->toast(__('Late fees worked out by the rule: :amount added for :students students.', [
            'amount' => Money::rupees($done['amount']),
            'students' => number_format($done['students']),
        ]));
    }

    /**
     * How a late fee can be worked out - the ways the code knows.
     *
     * @return array<string, string>
     */
    public static function fineModes(): array
    {
        return [
            FeeRules::FINE_NONE => __('No late fee'),
            // Short, so each fits the box (owner, 2026-11-24); the boxes next to it say the rest.
            FeeRules::FINE_FLAT => __('Fixed, once'),
            FeeRules::FINE_PER_DAY => __('Per day'),
            FeeRules::FINE_PERCENT_PER_MONTH => __('% per month'),
            FeeRules::FINE_PER_MONTH_STEP => __('Grows each month'),
        ];
    }

    /** What the rule on screen charges on an instalment so many days late - the example under it. */
    public function fineExample(float $instalment, int $daysLate): float
    {
        $amount = (float) ($this->fine['amount'] ?: 0);
        $cap = $this->fine['cap_percent'] === '' ? null : (float) $this->fine['cap_percent'];

        $fine = match ($this->fine['mode']) {
            FeeRules::FINE_FLAT => $amount,
            FeeRules::FINE_PER_DAY => $amount * $daysLate,
            FeeRules::FINE_PERCENT_PER_MONTH => $instalment * ((float) ($this->fine['percent'] ?: 0) / 100) * (int) ceil($daysLate / 30),
            FeeRules::FINE_PER_MONTH_STEP => $amount * FeeRules::monthsLate($daysLate, $this->maxMonthsShown()),
            default => 0.0,
        };

        return Money::round($cap === null ? $fine : min($fine, $instalment * $cap / 100));
    }

    public function render()
    {
        $session = app(SchoolContext::class)->session();
        $grace = $this->fine['grace_days'];

        return view('livewire.fees.late-fee-rule', [
            'canEdit' => Gate::allows('fees.setup:edit'),
            // Stopped by "Remove unpaid late fees" until "Work out late fees now".
            'finesOn' => (bool) FeeFineRule::current()->is_active,
            'hasSession' => $session !== null,
            // Worked out on each render from the plans, never kept in state.
            'calendar' => $session === null ? [] : app(FeePlanDatesService::class)->calendar($session),
            // The days typed above, while they are a sensible number.
            'graceShown' => ctype_digit($grace) && (int) $grace <= 180 ? (int) $grace : null,
        ]);
    }

    /** The month limit typed above while it is a sensible number; null = none. */
    public function maxMonthsShown(): ?int
    {
        $months = $this->fine['max_months'];

        return ctype_digit($months) && (int) $months >= 1 && (int) $months <= 24 ? (int) $months : null;
    }

    /**
     * The late fee month by month for PER_MONTH_STEP - the table under the
     * boxes, so the clerk sees 100, 200, 300 ... and where it stops.
     *
     * @return list<array{month: int, fine: float}>
     */
    public function monthSteps(): array
    {
        $amount = (float) ($this->fine['amount'] ?: 0);
        $months = $this->maxMonthsShown();
        $steps = [];

        foreach (range(1, $months ?? 4) as $month) {
            $steps[] = ['month' => $month, 'fine' => Money::round($amount * $month)];
        }

        return $steps;
    }

    private function loadFineRule(): void
    {
        $rule = FeeFineRule::current();
        $figure = fn (?float $v) => $v === null ? '' : rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');

        $this->fine = [
            'mode' => (string) $rule->mode,
            // Not saved yet: what the plans of the top bar session give, the
            // newest first (instalments carry no session scope).
            'grace_days' => (string) ($rule->grace_days
                ?? FeePlanInstalment::query()
                    ->where('academic_session_id', app(SchoolContext::class)->sessionId())
                    ->latest('id')->value('grace_days')
                ?? FeeRules::FINE_GRACE_DAYS),
            'applies_from' => $rule->applies_from?->toDateString() ?? '',
            'amount' => $figure($rule->amount),
            'percent' => $figure($rule->percent),
            'max_months' => $rule->max_months === null ? '' : (string) $rule->max_months,
            'cap_percent' => $figure($rule->cap_percent),
            'one_time' => (bool) $rule->fine_on_one_time,
        ];
    }
}

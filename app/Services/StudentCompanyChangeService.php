<?php

namespace App\Services;

use App\Events\FeePaymentRecorded;
use App\Events\LwtcPaymentRecorded;
use App\Exceptions\DomainRefusal;
use App\Listeners\Accounts\FeePoster;
use App\Listeners\Accounts\LwtcPoster;
use App\Models\Accounts\AccountCompany;
use App\Models\Accounts\Voucher;
use App\Models\FeeReceipt;
use App\Models\LwtcReceipt;
use App\Models\Student;
use App\Models\StudentCompanyChange;
use App\Services\Accounts\FinancialYearService;
use App\Services\Accounts\PostingService;
use App\Services\Accounts\StudentCompanyResolver;
use App\Support\Context\AccountsContext;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A student's accounts company changes (multi-company plan §5.4): their
 * board (board mode), fee chart (fee-chart mode) or picked company (manual
 * mode) changed so that StudentCompanyResolver now names another company.
 *
 * Two rules, the school's default in schools.board_change_rule, picked again
 * on the student form's confirm box:
 *
 *   forward  (default) receipts already in the books stay where they are;
 *            from `effective_on` (default today) the money goes to the new
 *            company. Receipts of this session dated on or after
 *            `effective_on` - a date in the past - are moved.
 *   move     every receipt of this session is moved.
 *
 * Moving a receipt: its voucher in the old company is cancelled through
 * PostingService::cancel() with the reason, and the same receipt is posted
 * again in the new company (FeePoster / LwtcPoster::repostIn). The receipt
 * itself - number, date, amount - never changes. Refused, with the months
 * named, when a month either side is locked or its year closed.
 *
 * Every change is logged in student_company_changes and the activity log.
 * Receipts made after the change already post through the resolver.
 *
 * Callers: StudentService (form, quick edit, API) and StudentImportService
 * call afterSave() inside the transaction that saved the student, so a
 * refused move refuses the save. The form passes the clerk's answer with
 * withDecision().
 */
class StudentCompanyChangeService
{
    public const FORM = 'form';

    public const IMPORT = 'import';

    public const OTHER = 'other';

    /**
     * The answer from the confirm box, for the save running inside
     * withDecision(): ['rule' => .., 'effective_on' => .., 'note' => .., 'source' => ..].
     *
     * @var array{rule?: string, effective_on?: ?string, note?: ?string, source?: string}|null
     */
    private static ?array $decision = null;

    public function __construct(
        private readonly StudentCompanyResolver $resolver,
        private readonly AccountsContext $companies,
        private readonly SchoolContext $schools,
        private readonly LookupCatalogue $lookups,
        private readonly PostingService $posting,
        private readonly FinancialYearService $years,
        private readonly FeePoster $feePoster,
        private readonly LwtcPoster $lwtcPoster,
        private readonly ActivityLogger $activity,
    ) {}

    public function companyIdOf(Student|int $student): int
    {
        return $this->resolver->companyIdFor($student);
    }

    /** The school's default rule (schools.board_change_rule): forward or move. */
    public function defaultRule(): string
    {
        $rule = (string) ($this->schools->school()->board_change_rule ?? StudentCompanyChange::FORWARD);

        return in_array($rule, StudentCompanyChange::RULES, true) ? $rule : StudentCompanyChange::FORWARD;
    }

    /**
     * The company the student would be in after saving $data (form values:
     * `board_code`, `account_company_id`), without saving - so the form can
     * ask before it saves. Fee-chart mode: the chart is not on the student
     * form, so the company stays as it is.
     *
     * @param  array<string, mixed>  $data
     */
    public function companyAfter(?Student $student, array $data): int
    {
        $default = $this->companies->defaultCompanyId();
        $live = AccountCompany::query()->active()->pluck('id')->map(fn ($id) => (int) $id)->all();

        switch ($this->resolver->mode()) {
            case StudentCompanyResolver::BY_MANUAL:
                $picked = array_key_exists('account_company_id', $data)
                    ? (filled($data['account_company_id']) ? (int) $data['account_company_id'] : null)
                    : ($student?->account_company_id !== null ? (int) $student->account_company_id : null);

                return $picked !== null && in_array($picked, $live, true) ? $picked : $default;

            case StudentCompanyResolver::BY_BOARD:
                if (! array_key_exists('board_code', $data)) {
                    return $student !== null ? $this->companyIdOf($student) : $default;
                }

                $boardId = filled($data['board_code']) ? $this->lookups->find('board', (string) $data['board_code']) : null;
                $company = $boardId !== null
                    ? DB::table('account_company_boards')->where('school_id', $this->schools->schoolId())->where('lookup_id', $boardId)->value('company_id')
                    : null;

                return $company !== null && in_array((int) $company, $live, true) ? (int) $company : $default;

            default:
                return $student !== null ? $this->companyIdOf($student) : $default;
        }
    }

    /**
     * What a change would do, for the confirm box: the receipts that would
     * move and their total, and the locked months that would stop it.
     *
     * @return array{receipts: int, amount: float, locked: list<string>}
     */
    public function preview(Student $student, int $toCompanyId, string $rule, ?string $effectiveOn): array
    {
        $items = $this->receiptsToMove($student, $toCompanyId, $rule, $this->date($effectiveOn));

        return [
            'receipts' => count($items),
            'amount' => Money::paise(array_sum(array_map(fn (array $i) => (float) $i['voucher']->total_amount, $items))),
            'locked' => $this->lockedMonths($items, $toCompanyId),
        ];
    }

    /**
     * Run $save with the clerk's answer from the confirm box; afterSave()
     * inside it uses that instead of the school's default.
     *
     * @template T
     *
     * @param  array{rule?: string, effective_on?: ?string, note?: ?string, source?: string}  $decision
     * @param  callable(): T  $save
     * @return T
     */
    public function withDecision(array $decision, callable $save): mixed
    {
        $previous = self::$decision;
        self::$decision = $decision;

        try {
            return $save();
        } finally {
            self::$decision = $previous;
        }
    }

    /**
     * After a student was saved: when their company is not $fromCompanyId
     * any more, log the change and move receipts by the rule. Call inside
     * the transaction that saved the student.
     *
     * @throws DomainRefusal when a receipt to move sits in a locked month
     */
    public function afterSave(Student $student, int $fromCompanyId, string $source = self::OTHER, ?int $userId = null): ?StudentCompanyChange
    {
        $to = $this->companyIdOf($student->fresh() ?? $student);

        if ($to === $fromCompanyId) {
            return null;
        }

        $decision = self::$decision ?? [];

        return $this->apply(
            $student,
            $fromCompanyId,
            $to,
            (string) ($decision['rule'] ?? $this->defaultRule()),
            $decision['effective_on'] ?? null,
            $decision['note'] ?? null,
            (string) ($decision['source'] ?? $source),
            $userId ?? (auth()->id() !== null ? (int) auth()->id() : null),
        );
    }

    /**
     * Log the change and move the receipts the rule says.
     *
     * @throws DomainRefusal
     */
    public function apply(Student $student, int $fromCompanyId, int $toCompanyId, string $rule, ?string $effectiveOn, ?string $note, string $source, ?int $userId): StudentCompanyChange
    {
        if (! in_array($rule, StudentCompanyChange::RULES, true)) {
            throw DomainRefusal::forField('company_rule', __('Choose how the receipts already taken are treated.'));
        }

        $on = $this->date($effectiveOn);

        if ($on->isAfter(today())) {
            throw DomainRefusal::forField('company_from', __('The date cannot be in the future. Pick today or an earlier day.'));
        }

        $note = filled($note) ? mb_substr(trim((string) $note), 0, 500) : null;

        return DB::transaction(function () use ($student, $fromCompanyId, $toCompanyId, $rule, $on, $note, $source, $userId) {
            $items = $this->receiptsToMove($student, $toCompanyId, $rule, $on);
            $locked = $this->lockedMonths($items, $toCompanyId);

            if ($locked !== []) {
                throw DomainRefusal::forField('company_rule', __('The receipts cannot be moved: :months locked or closed in Accounts. Ask the principal to unlock them, or choose "From a date" with a later date.', [
                    'months' => implode(', ', $locked),
                ]));
            }

            $change = StudentCompanyChange::query()->create([
                'school_id' => $student->school_id,
                'student_id' => $student->id,
                'from_company_id' => $fromCompanyId,
                'to_company_id' => $toCompanyId,
                'effective_on' => $on->toDateString(),
                'rule' => $rule,
                'source' => mb_substr($source, 0, 20),
                'user_id' => $userId,
                'note' => $note,
            ]);

            $toName = $this->companyName($toCompanyId);
            $reason = mb_substr(__('Student moved to :company', ['company' => $toName]).($note !== null ? ': '.$note : ''), 0, 150);

            foreach ($items as $item) {
                $this->posting->cancel($item['voucher'], $reason, $userId);

                if ($item['kind'] === 'fee') {
                    /** @var FeeReceipt $receipt */
                    $receipt = $item['receipt'];
                    $this->feePoster->repostIn($toCompanyId, FeePaymentRecorded::fromReceipt($receipt), FeePoster::movedKey((int) $receipt->id, (int) $change->id));
                } else {
                    /** @var LwtcReceipt $receipt */
                    $receipt = $item['receipt'];
                    $voucher = $this->lwtcPoster->repostIn($toCompanyId, LwtcPaymentRecorded::fromReceipt($receipt), LwtcPoster::movedKey((int) $receipt->id, (int) $change->id));
                    $receipt->update(['voucher_id' => $voucher->id]);
                }
            }

            if ($items !== []) {
                $change->update(['receipts_moved' => count($items)]);
            }

            $this->activity->log('student.company_changed', sprintf(
                '%s moved from %s to %s (%s, from %s)%s',
                $student->fullName(),
                $this->companyName($fromCompanyId),
                $toName,
                $rule === StudentCompanyChange::MOVE ? 'this session\'s receipts moved' : 'from a date',
                $on->format('d/m/Y'),
                $items !== [] ? ' - '.count($items).' receipt(s) moved' : '',
            ), $student);

            return $change;
        });
    }

    /**
     * The receipts of the working session that would move: every live one
     * (move), or those dated on or after $on (forward). Only those whose
     * voucher is still posted in another company than $toCompanyId.
     *
     * @return list<array{kind: string, receipt: FeeReceipt|LwtcReceipt, voucher: Voucher}>
     */
    private function receiptsToMove(Student $student, int $toCompanyId, string $rule, Carbon $on): array
    {
        $sessionId = $this->schools->sessionId();

        if ($sessionId === null) {
            return [];
        }

        $forward = $rule !== StudentCompanyChange::MOVE;
        $items = [];

        $fees = FeeReceipt::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->where('status', FeeReceipt::ISSUED)
            ->when($forward, fn ($q) => $q->whereDate('receipt_date', '>=', $on->toDateString()))
            ->orderBy('id')
            ->with('lines')
            ->get();

        foreach ($fees as $receipt) {
            $voucher = $this->feePoster->liveVoucher((int) $receipt->id);

            if ($voucher !== null && ! $voucher->isCancelled() && (int) $voucher->company_id !== $toCompanyId) {
                $items[] = ['kind' => 'fee', 'receipt' => $receipt, 'voucher' => $voucher];
            }
        }

        $lwtc = LwtcReceipt::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->whereNull('cancelled_at')
            ->when($forward, fn ($q) => $q->where('received_at', '>=', $on->toDateString().' 00:00:00'))
            ->orderBy('id')
            ->get();

        foreach ($lwtc as $receipt) {
            $voucher = $this->lwtcPoster->liveVoucher((int) $receipt->id);

            if ($voucher !== null && ! $voucher->isCancelled() && (int) $voucher->company_id !== $toCompanyId) {
                $items[] = ['kind' => 'lwtc', 'receipt' => $receipt, 'voucher' => $voucher];
            }
        }

        return $items;
    }

    /**
     * "April 2026 (Sunrise School)" for every month where a moved receipt
     * cannot be cancelled (old company) or posted (new company).
     *
     * @param  list<array{kind: string, receipt: FeeReceipt|LwtcReceipt, voucher: Voucher}>  $items
     * @return list<string>
     */
    private function lockedMonths(array $items, int $toCompanyId): array
    {
        $locked = [];

        foreach ($items as $item) {
            $date = Carbon::parse($item['voucher']->voucher_date)->toDateString();

            foreach ([(int) $item['voucher']->company_id, $toCompanyId] as $companyId) {
                $key = $companyId.':'.substr($date, 0, 7);

                if (isset($locked[$key])) {
                    continue;
                }

                try {
                    $this->companies->forCompany($companyId, fn () => $this->years->assertOpen($date));
                } catch (DomainRefusal) {
                    $locked[$key] = Carbon::parse($date)->format('F Y').' ('.$this->companyName($companyId).')';
                }
            }
        }

        return array_values($locked);
    }

    private function companyName(int $companyId): string
    {
        return (string) (AccountCompany::query()->whereKey($companyId)->value('name') ?? '');
    }

    private function date(?string $value): Carbon
    {
        return filled($value) ? Carbon::parse((string) $value)->startOfDay() : today();
    }
}

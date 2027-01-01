<?php

namespace App\Services\Library;

use App\Exceptions\DomainRefusal;
use App\Models\FeeDemand;
use App\Models\FeeHead;
use App\Models\FeeLedgerEntry;
use App\Models\Library\Library;
use App\Models\Library\LibraryFine;
use App\Models\Library\LibraryIssue;
use App\Models\Library\LibraryIssueEvent;
use App\Models\Library\LibraryMember;
use App\Services\FeeLedgerService;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Library fines (L-20, LIBRARY_PLAN.md §9).
 *
 * **What is charged.** Only where the library's "Late fine" switch is on:
 *
 *   - late    days past the due date × fine_per_day, never more than
 *             fine_max (when one is set). Charged when the book comes back -
 *             fine, damaged or lost alike, because it was late all the same.
 *   - lost /  the book's price, or the amount the librarian types at the
 *     damaged counter (it may be less, or nothing). No price and nothing
 *             typed charges nothing.
 *
 * **Where the money goes (ADR-009).** A student's fine becomes a one-off
 * bill line on the "Library fine" fee head - no fee assignment, due the day
 * it is charged - with a charge entry in the fee ledger. The parent pays it
 * with the fees; it shows on Collect fees and Fee dues like any other line;
 * concessions and the school's late fee never reach it (FeeDemand::isOneOff).
 * Staff have no fee account: their fine is recorded here and collected in
 * cash at the library ("Mark paid in cash").
 *
 * **Waiving** goes through the fee system's own waiver (a waiver entry with
 * the reason) for a student, and writes a `fine_waived` event on the lending
 * either way. Nothing is ever edited or deleted.
 *
 * Like every library service it does not check LibraryScope; the screen does.
 */
class LibraryFineService
{
    /** `reference_type` of the fee ledger entries a library fine posts. */
    public const LEDGER_REFERENCE = 'library_issue';

    private const HEAD_CODE = 'LIBRARY_FINE';

    public function __construct(
        private readonly SchoolContext $context,
        private readonly FeeLedgerService $ledger,
        private readonly LookupCatalogue $lookups,
    ) {}

    // ============================================================ amounts

    /**
     * Whole days past the due date on $on (default today) - for a book
     * already back, on the day it came back.
     */
    public function lateDays(LibraryIssue $issue, ?Carbon $on = null): int
    {
        $on ??= $issue->returned_at !== null
            ? Carbon::parse($issue->returned_at->copy()->timezone(LibraryReportService::TZ)->toDateString())
            : today();

        $on = $on->copy()->startOfDay();

        return $on->greaterThan($issue->due_on) ? (int) $issue->due_on->diffInDays($on) : 0;
    }

    /** The late fine for so many days, or null when this library charges none. */
    public function lateFine(Library $library, int $days): ?string
    {
        if (! $library->fine_enabled || $days <= 0 || bccomp((string) $library->fine_per_day, '0', 2) <= 0) {
            return null;
        }

        $amount = bcmul((string) $library->fine_per_day, (string) $days, 2);

        if ($library->fine_max !== null && bccomp((string) $library->fine_max, '0', 2) > 0 && bccomp($amount, (string) $library->fine_max, 2) > 0) {
            $amount = bcadd((string) $library->fine_max, '0', 2);
        }

        return $amount;
    }

    /** The book's price - what a lost or damaged copy is charged by default. */
    public function bookPrice(LibraryIssue $issue): ?string
    {
        $price = $issue->copy?->book?->price;

        return $price !== null && bccomp((string) $price, '0', 2) > 0 ? bcadd((string) $price, '0', 2) : null;
    }

    /**
     * What taking this book back on $on (default today) would charge - the
     * counter shows it before anybody presses a button.
     *
     * @return array{enabled: bool, days: int, late: ?string, price: ?string, in_fees: bool}
     */
    public function preview(Library $library, LibraryIssue $issue, ?Carbon $on = null): array
    {
        $days = $this->lateDays($issue, $on ?? today());

        return [
            'enabled' => (bool) $library->fine_enabled,
            'days' => $days,
            'late' => $this->lateFine($library, $days),
            'price' => $library->fine_enabled ? $this->bookPrice($issue) : null,
            'in_fees' => (bool) $issue->member?->isStudent(),
        ];
    }

    /**
     * An amount as the librarian typed it: "350", "₹350.50" - or null for
     * blank. Refused when it is not money.
     */
    public function typedAmount(?string $typed): ?string
    {
        if ($typed === null || trim($typed) === '') {
            return null;
        }

        $value = Money::parse($typed);

        if ($value === null || $value < 0 || $value > 99999.99) {
            throw DomainRefusal::forField('fine_amount', __('Type the amount in rupees, up to ₹99,999.'));
        }

        return number_format($value, 2, '.', '');
    }

    // ============================================================ charging

    /**
     * Charge what taking the book back costs. Called by
     * LibraryCirculationService::return() inside its transaction, after the
     * lending is closed.
     *
     * @param  ?string  $bookAmount  what the librarian typed for a lost or damaged copy; null = the price
     * @return Collection<int, LibraryFine>
     */
    public function chargeOnReturn(LibraryIssue $issue, string $condition, ?string $bookAmount = null): Collection
    {
        $library = Library::query()->findOrFail($issue->library_id);
        $fines = collect();

        if (! $library->fine_enabled) {
            return $fines;
        }

        // Up to the day it came back, which may be before today.
        $days = $this->lateDays($issue);

        if ($late = $this->lateFine($library, $days)) {
            $fines->push($this->charge($issue, LibraryFine::KIND_LATE, $late, $days));
        }

        if ($condition !== LibraryIssue::CONDITION_OK) {
            $amount = $bookAmount !== null ? $this->typedAmount($bookAmount) : $this->bookPrice($issue);

            if ($amount !== null && bccomp($amount, '0', 2) > 0) {
                $fines->push($this->charge($issue, $condition === LibraryIssue::CONDITION_LOST ? LibraryFine::KIND_LOST : LibraryFine::KIND_DAMAGED, $amount));
            }
        }

        return $fines;
    }

    /**
     * One fine on a lending. A student's goes to the fees as a bill line;
     * a second call for the same lending and kind returns the first.
     */
    public function charge(LibraryIssue $issue, string $kind, string $amount, ?int $days = null): LibraryFine
    {
        if (! in_array($kind, LibraryFine::KINDS, true)) {
            throw new DomainRefusal(__('This is not a type of library fine.'));
        }

        if (bccomp($amount, '0', 2) <= 0) {
            throw DomainRefusal::forField('fine_amount', __('The fine must be more than ₹0.'));
        }

        return DB::transaction(function () use ($issue, $kind, $amount, $days) {
            $existing = LibraryFine::query()->where('library_issue_id', $issue->id)->where('kind', $kind)->first();

            if ($existing !== null) {
                return $existing;
            }

            $member = LibraryMember::query()->with(['student', 'staff'])->findOrFail($issue->library_member_id);
            $demand = $member->isStudent() ? $this->raiseDemand($issue, $member, $kind, $amount, $days) : null;

            return LibraryFine::create([
                'school_id' => $issue->school_id,
                'library_id' => $issue->library_id,
                'library_issue_id' => $issue->id,
                'library_member_id' => $member->id,
                'kind' => $kind,
                'days_late' => $kind === LibraryFine::KIND_LATE ? $days : null,
                'amount' => $amount,
                'fee_demand_id' => $demand?->id,
                'created_by' => auth()->id(),
                'created_at' => now(),
            ]);
        });
    }

    /**
     * The head a library fine is billed on - made the first time it is
     * needed. The school may rename it; it is found by its key.
     */
    public function feeHead(): FeeHead
    {
        $head = FeeHead::query()->where('system_key', FeeHead::SYSTEM_LIBRARY_FINE)->first();

        if ($head !== null) {
            return $head;
        }

        // A head the school made with this code becomes the system's own.
        $own = FeeHead::query()->where('code', self::HEAD_CODE)->first();

        if ($own !== null) {
            $own->update(['system_key' => FeeHead::SYSTEM_LIBRARY_FINE]);

            return $own;
        }

        try {
            return FeeHead::create([
                'code' => self::HEAD_CODE,
                'system_key' => FeeHead::SYSTEM_LIBRARY_FINE,
                'name' => __('Library fine'),
                'kind_id' => $this->lookups->id('fee_head_kind', 'OTHER'),
                'applies_to_code' => $this->lookups->firstMappedTo('fee_applies_to', FeeHead::FOR_EVERYONE),
                'is_refundable' => false,
                'charge_once' => false,
                'sort_order' => 900,
                'is_active' => true,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Made at another counter a moment ago.
            return FeeHead::query()->where('system_key', FeeHead::SYSTEM_LIBRARY_FINE)->firstOrFail();
        }
    }

    /** Rename the fee head fines are billed on - what the parent reads on the bill. */
    public function renameHead(string $name): FeeHead
    {
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');

        if (mb_strlen($name) < 2 || mb_strlen($name) > 80) {
            throw DomainRefusal::forField('headName', __('Give the fee head a name of 2 to 80 letters.'));
        }

        $head = $this->feeHead();

        $clash = FeeHead::query()->whereKeyNot($head->id)->where('is_active', true)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->first();

        if ($clash !== null) {
            throw DomainRefusal::forField('headName', __('“:name” is already a fee head. Choose another name.', ['name' => $clash->name]));
        }

        $head->update(['name' => $name]);

        return $head->refresh();
    }

    // ============================================================ settling

    /**
     * Waive a fine, with a reason. A student's goes through the fee
     * system's waiver for whatever is still owed on the bill line.
     */
    public function waive(LibraryFine $fine, string $reason): LibraryFine
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw DomainRefusal::forField('waiveReason', __('Write why you are removing the fine.'));
        }

        return DB::transaction(function () use ($fine, $reason) {
            $locked = LibraryFine::query()->whereKey($fine->id)->lockForUpdate()->firstOrFail();

            if ($locked->waived_at !== null) {
                throw new DomainRefusal(__('This fine has already been removed.'));
            }

            if ($locked->collected_at !== null) {
                throw new DomainRefusal(__('This fine has already been paid.'));
            }

            $waived = (string) $locked->amount;

            if ($locked->fee_demand_id !== null) {
                $demand = FeeDemand::query()->whereKey($locked->fee_demand_id)->lockForUpdate()->firstOrFail();
                $balance = $demand->balance();

                if ($balance <= 0.004 || ! $demand->isOpen()) {
                    throw new DomainRefusal(__('Nothing is left to pay on this fine. It has been paid or settled in the fees.'));
                }

                $this->ledger->waive($demand, $balance, mb_substr(__('Library fine removed: :reason', ['reason' => $reason]), 0, 200));
                $waived = number_format($balance, 2, '.', '');
            }

            $locked->update([
                'waived_at' => now(),
                'waived_by' => auth()->id(),
                'waive_reason' => mb_substr($reason, 0, 255),
            ]);

            LibraryIssueEvent::create([
                'library_issue_id' => $locked->library_issue_id,
                'action' => LibraryIssueEvent::ACTION_FINE_WAIVED,
                'user_id' => auth()->id(),
                'note' => mb_substr(__(':amount :kind fine removed — :reason', [
                    'amount' => Money::rupees((float) $waived),
                    'kind' => mb_strtolower(LibraryFine::kindLabel($locked->kind)),
                    'reason' => $reason,
                ]), 0, 255),
                'created_at' => now(),
            ]);

            return $locked;
        });
    }

    /** A fine with no bill line (staff), paid in cash at the library. */
    public function markCollected(LibraryFine $fine): LibraryFine
    {
        return DB::transaction(function () use ($fine) {
            $locked = LibraryFine::query()->whereKey($fine->id)->lockForUpdate()->firstOrFail();

            if ($locked->fee_demand_id !== null) {
                throw new DomainRefusal(__('This fine is in the student’s fees. Pay it at Collect fees.'));
            }

            if ($locked->waived_at !== null || $locked->collected_at !== null) {
                throw new DomainRefusal(__('This fine is already settled.'));
            }

            $locked->update(['collected_at' => now(), 'collected_by' => auth()->id()]);

            return $locked;
        });
    }

    // ============================================================= reading

    /**
     * Charged, paid, waived and still owed on each fine - a student's from
     * the fee ledger, a staff member's from its own stamps.
     *
     * @param  iterable<LibraryFine>  $fines
     * @return array<int, array{charged: float, paid: float, waived: float, outstanding: float, state: string}>
     */
    public function figures(iterable $fines): array
    {
        $fines = collect($fines);
        $ledger = $this->ledgerSums($fines->pluck('fee_demand_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all());
        $figures = [];

        foreach ($fines as $fine) {
            $charged = (float) $fine->amount;

            if ($fine->fee_demand_id !== null) {
                $sums = $ledger[(int) $fine->fee_demand_id] ?? [];
                $paid = Money::paise(-($sums[FeeLedgerEntry::PAYMENT] ?? 0.0));
                $waived = Money::paise(-(($sums[FeeLedgerEntry::WAIVER] ?? 0.0) + ($sums[FeeLedgerEntry::ADJUSTMENT] ?? 0.0) + ($sums[FeeLedgerEntry::CONCESSION] ?? 0.0)));
                $outstanding = Money::paise(max(0.0, array_sum($sums)));
            } else {
                $paid = $fine->collected_at !== null ? $charged : 0.0;
                $waived = $fine->waived_at !== null ? $charged : 0.0;
                $outstanding = Money::paise(max(0.0, $charged - $paid - $waived));
            }

            $figures[(int) $fine->id] = [
                'charged' => $charged,
                'paid' => $paid,
                'waived' => $waived,
                'outstanding' => $outstanding,
                'state' => match (true) {
                    $outstanding > 0.004 && ($paid > 0.004 || $waived > 0.004) => 'part',
                    $outstanding > 0.004 => 'due',
                    $waived > 0.004 && $paid <= 0.004 => 'waived',
                    default => 'paid',
                },
            ];
        }

        return $figures;
    }

    public static function stateLabel(string $state): string
    {
        return match ($state) {
            'paid' => __('Paid'),
            'waived' => __('Fine removed'),
            'part' => __('Partly paid'),
            default => __('Due'),
        };
    }

    /**
     * A member's fines still owed, newest first, each with its figures in
     * `figures`.
     *
     * @return Collection<int, LibraryFine>
     */
    public function owedBy(LibraryMember $member): Collection
    {
        if (! $member->exists) {
            return collect();
        }

        $fines = LibraryFine::query()
            ->where('library_member_id', $member->id)
            ->whereNull('waived_at')
            ->whereNull('collected_at')
            ->with('issue.copy.book')
            ->latest('created_at')
            ->latest('id')
            ->limit(50)
            ->get();

        $figures = $this->figures($fines);

        return $fines
            ->each(fn (LibraryFine $f) => $f->setAttribute('figures', $figures[$f->id]))
            ->filter(fn (LibraryFine $f) => $figures[$f->id]['outstanding'] > 0.004)
            ->values();
    }

    /**
     * Ledger totals per bill line, by kind of entry - a reversal counted as
     * the kind it reverses, so a cancelled receipt takes its payment back out.
     *
     * @param  list<int>  $demandIds
     * @return array<int, array<string, float>>
     */
    private function ledgerSums(array $demandIds): array
    {
        if ($demandIds === []) {
            return [];
        }

        $sums = [];

        foreach (array_chunk($demandIds, 500) as $chunk) {
            // The query builder: one grouped read for a page of fines, the
            // kind of each reversal taken from the entry it reverses.
            $rows = DB::table('fee_ledger_entries as e')
                ->leftJoin('fee_ledger_entries as o', 'o.id', '=', 'e.reversal_of_id')
                ->where('e.school_id', $this->context->schoolId())
                ->whereIn('e.fee_demand_id', $chunk)
                ->groupBy('e.fee_demand_id')
                ->groupByRaw('COALESCE(o.type, e.type)')
                ->selectRaw('e.fee_demand_id AS demand_id, COALESCE(o.type, e.type) AS kind, SUM(e.amount) AS total')
                ->get();

            foreach ($rows as $row) {
                $sums[(int) $row->demand_id][(string) $row->kind] = (float) $row->total;
            }
        }

        return $sums;
    }

    /** A student's fine as a one-off bill line, with its charge in the ledger. */
    private function raiseDemand(LibraryIssue $issue, LibraryMember $member, string $kind, string $amount, ?int $days): ?FeeDemand
    {
        $sessionId = $this->context->sessionId();

        if ($sessionId === null || $member->student_id === null) {
            return null;
        }

        $head = $this->feeHead();
        $title = (string) ($issue->copy?->book?->title ?? '');
        $bookNo = (string) ($issue->copy?->accession_no ?? '');

        $demand = FeeDemand::create([
            'school_id' => $issue->school_id,
            'academic_session_id' => $sessionId,
            'student_id' => $member->student_id,
            'fee_assignment_id' => null,
            'fee_head_id' => $head->id,
            'instalment_seq' => 1,
            'fee_plan_instalment_id' => null,
            'due_date' => today()->toDateString(),
            'grace_days' => 0,
            'gross_amount' => $amount,
            'status' => FeeDemand::OPEN,
        ]);

        $reason = match ($kind) {
            LibraryFine::KIND_LOST => __('Library: lost “:title” (:no)', ['title' => $title, 'no' => $bookNo]),
            LibraryFine::KIND_DAMAGED => __('Library: damaged “:title” (:no)', ['title' => $title, 'no' => $bookNo]),
            default => trans_choice('{1}Library: “:title” (:no) returned 1 day late|[2,*]Library: “:title” (:no) returned :count days late', (int) $days, ['title' => $title, 'no' => $bookNo, 'count' => (int) $days]),
        };

        $this->ledger->post(
            FeeLedgerEntry::CHARGE,
            $demand,
            (float) $amount,
            today(),
            mb_substr($reason, 0, 200),
            self::LEDGER_REFERENCE,
            $issue->id,
        );

        return $demand;
    }
}

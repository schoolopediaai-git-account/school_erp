<?php

namespace App\Services\Inventory;

use App\Events\FeePaymentRecorded;
use App\Events\FeeReceiptCancelled;
use App\Events\FeeRefunded;
use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Inventory\InventorySetting;
use App\Models\Inventory\ItemKit;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\StockBalance;
use App\Models\Inventory\StockHandoverDue;
use App\Models\User;
use App\Services\FeeOneOffChargeService;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * "Dena baaki" - a kit paid through fees, owed until handed over
 * (inventory-module.md §5.9, M19-34, M19-35, M19-36).
 *
 * Made from the fee events alone (ADR-008: never a fee table) - the listener
 * App\Listeners\Inventory\RecordHandoverDues calls:
 *
 *   recordPayment(FeePaymentRecorded)   a receipt cleared money on a fee head
 *                                       linked to a kit: the student is owed
 *                                       each item of it
 *   receiptCancelled(FeeReceiptCancelled)  that receipt's dues not given are
 *                                       cancelled - unless the head is still
 *                                       paid by another receipt
 *   refunded(FeeRefunded)               the student's open dues are flagged
 *                                       for a look (a refund names no head)
 *
 * The rules:
 *
 *   - Which kit: the active kits linked to the head (InventoryKitService);
 *     the one for the student's class this session, else the one with no
 *     class. None, or more than one: nothing is owed, and a warning is
 *     logged with the receipt number.
 *   - **When:** with settings' handover_needs_full_payment on (the default),
 *     only once nothing is left owing on that head this session
 *     (FeeOneOffChargeService::headStanding) - a concession or waiver that
 *     clears it counts as paid, so the kit is given in full. Off: on the
 *     first rupee paid.
 *   - Once per student, kit and item per session: a retried event, or the
 *     next instalment of the head, adds nothing (the table's unique key).
 *     A cancelled row frees the key, so paying again owes it again.
 *   - A cancelled receipt: rows with nothing given are cancelled; rows
 *     partly given are cancelled for the rest and flagged; rows given in
 *     full stay closed and are flagged - the things are with the child,
 *     the school decides.
 *   - A refund: open rows are flagged `refunded`, not cancelled - a refund
 *     today names no fee head, and it may be of an advance. cancelDue() is
 *     the school's own "not owed any more".
 *
 * Screens: openDues($filters) is the "Dena baaki" list, duesFor($student)
 * what one child is owed, duesShortfall($storeId) "how much to order",
 * noteSize() the size noted for a child ahead of handover. Giving is
 * StockService::handOver().
 */
class HandoverDueService
{
    public function __construct(
        private readonly InventoryKitService $kits,
        private readonly FeeOneOffChargeService $fees,
        private readonly SchoolContext $context,
    ) {}

    // ------------------------------------------------------------ from the fee events

    /** @return int how many rows were made */
    public function recordPayment(FeePaymentRecorded $event): int
    {
        if ($event->studentId === null) {
            return 0;
        }

        $sessionId = $this->context->sessionId();
        if ($sessionId === null) {
            return 0;
        }

        $settings = null;
        $made = 0;

        foreach ($event->heads as $head) {
            $headId = $head['fee_head_id'] ?? null;
            if ($headId === null || bccomp((string) $head['amount'], '0', 2) <= 0) {
                continue;
            }

            // Most receipts pay no kit: nothing more is read for them.
            $linked = $this->kits->kitsForFeeHead((int) $headId);
            if ($linked->isEmpty()) {
                continue;
            }

            $settings ??= InventorySetting::current();
            if (! $this->headCovered($event->studentId, (int) $headId, (bool) $settings->handover_needs_full_payment)) {
                continue;
            }

            $kit = $this->kitFor($linked, $event->studentId, $sessionId);
            if ($kit === null) {
                Log::warning("Inventory: fee receipt {$event->receiptNo} paid “{$head['head_name']}”, which more than one kit (or none for the student's class) is linked to. No kit recorded as owed.", ['receipt_id' => $event->receiptId, 'fee_head_id' => $headId]);

                continue;
            }

            $now = now();
            $rows = $kit->lines->map(fn ($line) => [
                'school_id' => $event->schoolId,
                'academic_session_id' => $sessionId,
                'student_id' => $event->studentId,
                'item_kit_id' => $kit->id,
                'item_id' => $line->item_id,
                'qty_due' => (string) $line->qty,
                'qty_given' => '0.000',
                'fee_head_id' => (int) $headId,
                'fee_receipt_id' => $event->receiptId,
                'fee_receipt_no' => mb_substr($event->receiptNo, 0, 40),
                'status' => StockHandoverDue::OPEN,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all();

            // The live unique key makes a second delivery, or the head's next
            // instalment, add nothing.
            $made += StockHandoverDue::query()->insertOrIgnore($rows);
        }

        return $made;
    }

    /** @return int how many rows were cancelled or flagged */
    public function receiptCancelled(FeeReceiptCancelled $event): int
    {
        return DB::transaction(function () use ($event) {
            $dues = StockHandoverDue::query()->where('fee_receipt_id', $event->receiptId)
                ->where('status', '!=', StockHandoverDue::CANCELLED)->orderBy('id')->lockForUpdate()->get();
            if ($dues->isEmpty()) {
                return 0;
            }

            $setting = (bool) InventorySetting::current()->handover_needs_full_payment;
            $changed = 0;
            $stillPaid = [];

            foreach ($dues as $due) {
                // Another receipt may still pay for the head.
                $key = $due->student_id.':'.$due->fee_head_id;
                $stillPaid[$key] ??= $due->fee_head_id !== null && $this->headCovered($due->student_id, (int) $due->fee_head_id, $setting, $due->academic_session_id);
                if ($stillPaid[$key]) {
                    continue;
                }

                $why = mb_substr(__('Fee receipt :no was cancelled: :reason', ['no' => $event->receiptNo, 'reason' => $event->reason]), 0, 300);
                $given = bccomp((string) $due->qty_given, '0', 3) > 0;

                if ($due->status === StockHandoverDue::OPEN) {
                    $due->status = StockHandoverDue::CANCELLED;
                    $due->cancelled_at = now();
                    $due->cancelled_reason = $why;
                }
                if ($given) {
                    $due->flag = StockHandoverDue::FLAG_RECEIPT_CANCELLED;
                    $due->flagged_at = now();
                    $due->flag_note = mb_substr(__(':qty already given before the receipt was cancelled.', ['qty' => $this->trimQty((string) $due->qty_given)]), 0, 300);
                }

                $due->save();
                $changed++;
            }

            return $changed;
        });
    }

    /** @return int how many rows were flagged */
    public function refunded(FeeRefunded $event): int
    {
        $note = mb_substr(__('A fee refund of :amount was made on :date. Check before handing over.', [
            'amount' => Money::rupees((float) $event->amount), 'date' => date('d/m/Y', (int) strtotime($event->refundedOn)),
        ]), 0, 300);

        return StockHandoverDue::query()->where('student_id', $event->studentId)->where('status', StockHandoverDue::OPEN)
            ->update(['flag' => StockHandoverDue::FLAG_REFUNDED, 'flagged_at' => now(), 'flag_note' => $note, 'updated_at' => now()]);
    }

    // ------------------------------------------------------------ the school's own changes

    /**
     * "Not owed any more" - the child left, or the school settled it some
     * other way. What was given stays given.
     *
     * @throws DomainRefusal
     */
    public function cancelDue(StockHandoverDue $due, string $reason, User $user): StockHandoverDue
    {
        $this->mayEnter($user);
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > 300) {
            throw DomainRefusal::forField('reason', __('Write, in under 300 letters, why it is no longer owed.'));
        }

        return DB::transaction(function () use ($due, $reason) {
            $locked = StockHandoverDue::query()->whereKey($due->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== StockHandoverDue::OPEN) {
                throw new DomainRefusal(__('This is not owed any more.'));
            }

            $locked->update(['status' => StockHandoverDue::CANCELLED, 'cancelled_at' => now(), 'cancelled_reason' => $reason]);

            return $locked;
        });
    }

    /**
     * Note the size a child needs before handover (null clears it) - it is
     * what "how much to order" counts by.
     *
     * @throws DomainRefusal
     */
    public function noteSize(StockHandoverDue $due, ?int $variantId, User $user): StockHandoverDue
    {
        $this->mayEnter($user);

        if ($variantId !== null && ! ItemVariant::query()->whereKey($variantId)->where('item_id', $due->item_id)->where('is_active', true)->exists()) {
            throw DomainRefusal::forField('item_variant_id', __('Choose a size of the item that is owed.'));
        }

        $due->update(['item_variant_id' => $variantId]);

        return $due;
    }

    /** Clear a flag once the school has looked at it. */
    public function clearFlag(StockHandoverDue $due, User $user): StockHandoverDue
    {
        $this->mayEnter($user);
        $due->update(['flag' => null, 'flagged_at' => null, 'flag_note' => null]);

        return $due;
    }

    // ------------------------------------------------------------ reading

    /**
     * The "Dena baaki" list: open dues, by student. Class and section are
     * two filters, as everywhere (this session's enrolment).
     *
     * Session (owner, 2026-12-06): the top bar session's dues, plus every
     * still-open due of an earlier session - a thing paid for and not yet
     * handed over carries forward until it is given or cancelled. A closed
     * or cancelled due of another session is not listed. The screen names
     * each row's session so a carried due is plain to see.
     *
     * @param  array{class_id?: int|null, section_id?: int|null, student_id?: int|null, kit_id?: int|null, item_id?: int|null, flagged?: bool, include_closed?: bool}  $filters
     * @return Builder<StockHandoverDue>
     */
    public function openDues(array $filters = []): Builder
    {
        $sessionId = $this->context->sessionId();
        $classId = $filters['class_id'] ?? null;
        $sectionId = $filters['section_id'] ?? null;

        $current = $this->context->session();
        $earlier = AcademicSession::query()
            ->when($current !== null, fn ($q) => $q->where('starts_on', '<', $current->starts_on->toDateString()))
            ->when($current === null, fn ($q) => $q->whereRaw('1 = 0'))
            ->select('id');

        return StockHandoverDue::query()
            ->where(fn (Builder $q) => $q
                ->where('stock_handover_dues.academic_session_id', $sessionId)
                ->orWhere(fn (Builder $carried) => $carried
                    ->where('stock_handover_dues.status', StockHandoverDue::OPEN)
                    ->whereIn('stock_handover_dues.academic_session_id', $earlier)))
            ->when(! ($filters['include_closed'] ?? false), fn (Builder $q) => $q->where('status', StockHandoverDue::OPEN))
            ->with(['student', 'kit:id,name', 'item.unit', 'variant:id,item_id,size'])
            ->when($classId !== null || $sectionId !== null, fn (Builder $q) => $q->whereIn('student_id', Enrollment::query()
                ->where('academic_session_id', $sessionId)
                ->when($classId !== null, fn ($e) => $e->where('school_class_id', (int) $classId))
                ->when($sectionId !== null, fn ($e) => $e->where('section_id', (int) $sectionId))
                ->select('student_id')))
            ->when(($filters['student_id'] ?? null) !== null, fn (Builder $q) => $q->where('student_id', (int) $filters['student_id']))
            ->when(($filters['kit_id'] ?? null) !== null, fn (Builder $q) => $q->where('item_kit_id', (int) $filters['kit_id']))
            ->when(($filters['item_id'] ?? null) !== null, fn (Builder $q) => $q->where('item_id', (int) $filters['item_id']))
            ->when((bool) ($filters['flagged'] ?? false), fn (Builder $q) => $q->whereNotNull('flag'))
            ->orderBy('student_id')->orderBy('item_kit_id')->orderBy('id');
    }

    /**
     * What one child is owed, with each item's sizes to choose from - the
     * Handover drawer.
     *
     * @return Collection<int, StockHandoverDue>
     */
    public function duesFor(int $studentId): Collection
    {
        return StockHandoverDue::query()->where('student_id', $studentId)->where('status', StockHandoverDue::OPEN)
            ->with(['kit:id,name', 'item.unit', 'item.variants' => fn ($q) => $q->where('is_active', true), 'variant:id,item_id,size'])
            ->orderBy('item_kit_id')->orderBy('id')->get();
    }

    /**
     * "Kitna mangwana hai" (M19-36): what is still to be handed over, size
     * by size, against what the store (or every store, null) holds.
     *
     * A due with a size noted counts against that size; one without is
     * shown on its item's "size not noted" row (variant null), counted
     * against whatever stock of the item is left once the noted sizes are
     * covered.
     *
     * @return list<array{item_id: int, item: string, unit: string, item_variant_id: int|null, size: string|null, pending: string, in_stock: string, to_order: string}>
     */
    public function duesShortfall(?int $storeId = null): array
    {
        $pending = StockHandoverDue::query()->where('status', StockHandoverDue::OPEN)
            ->groupBy('item_id', 'item_variant_id')
            ->selectRaw('item_id, item_variant_id, SUM(qty_due - qty_given) AS pending')
            ->get();

        if ($pending->isEmpty()) {
            return [];
        }

        $itemIds = $pending->pluck('item_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $variants = ItemVariant::query()->withTrashed()->whereIn('item_id', $itemIds)->with(['item' => fn ($q) => $q->withTrashed()->with('unit')])->get()->keyBy('id');
        $stock = StockBalance::query()->whereIn('item_variant_id', $variants->keys())
            ->when($storeId !== null, fn ($q) => $q->where('store_id', $storeId))
            ->groupBy('item_variant_id')->selectRaw('item_variant_id, SUM(qty) AS qty')
            ->pluck('qty', 'item_variant_id')->map(fn ($q) => bcadd((string) $q, '0', 3));

        $rows = [];
        foreach ($itemIds as $itemId) {
            $mine = $pending->where('item_id', $itemId);
            $itemVariants = $variants->where('item_id', $itemId);
            $item = $itemVariants->first()?->item;
            $spare = '0.000';

            foreach ($mine->whereNotNull('item_variant_id') as $p) {
                $variant = $variants[(int) $p->item_variant_id] ?? null;
                $held = $stock[(int) $p->item_variant_id] ?? '0.000';
                $want = bcadd((string) $p->pending, '0', 3);
                $rows[] = $this->shortRow($item, $variant, $want, $held);
            }

            // Stock of every size not already spoken for by a noted size.
            foreach ($itemVariants as $variant) {
                $held = $stock[$variant->id] ?? '0.000';
                $noted = bcadd((string) ($mine->firstWhere('item_variant_id', $variant->id)?->pending ?? '0'), '0', 3);
                if (bccomp($held, $noted, 3) > 0) {
                    $spare = bcadd($spare, bcsub($held, $noted, 3), 3);
                }
            }

            $unnoted = $mine->whereNull('item_variant_id')->first();
            if ($unnoted !== null) {
                $rows[] = $this->shortRow($item, null, bcadd((string) $unnoted->pending, '0', 3), $spare);
            }
        }

        usort($rows, fn ($a, $b) => [$a['item'], $a['size'] ?? '~'] <=> [$b['item'], $b['size'] ?? '~']);

        return $rows;
    }

    // ------------------------------------------------------------ internals

    /**
     * Is the head paid enough for the kit: in full (nothing left owing), or
     * - with the setting off - in part (less owing than was billed).
     */
    private function headCovered(int $studentId, int $headId, bool $needsFull, ?int $sessionId = null): bool
    {
        $standing = $this->fees->headStanding($studentId, $headId, $sessionId);

        if ($standing === null) {
            return false;
        }

        return $needsFull
            ? bccomp($standing['outstanding'], '0', 2) <= 0
            : bccomp($standing['outstanding'], $standing['billed'], 2) < 0;
    }

    /** @param Collection<int, ItemKit> $linked */
    private function kitFor(Collection $linked, int $studentId, int $sessionId): ?ItemKit
    {
        $classId = Enrollment::query()->where('student_id', $studentId)->where('academic_session_id', $sessionId)->value('school_class_id');

        $forClass = $classId !== null ? $linked->where('class_id', (int) $classId) : collect();
        if ($forClass->count() === 1) {
            return $forClass->first();
        }
        if ($forClass->count() > 1) {
            return null;
        }

        $general = $linked->whereNull('class_id');

        return $general->count() === 1 ? $general->first() : null;
    }

    /** @return array{item_id: int, item: string, unit: string, item_variant_id: int|null, size: string|null, pending: string, in_stock: string, to_order: string} */
    private function shortRow(mixed $item, ?ItemVariant $variant, string $pending, string $held): array
    {
        $short = bcsub($pending, $held, 3);

        return [
            'item_id' => (int) ($item?->id ?? $variant?->item_id ?? 0),
            'item' => (string) ($item?->name ?? ''),
            'unit' => (string) ($item?->unit?->code ?? ''),
            'item_variant_id' => $variant?->id !== null ? (int) $variant->id : null,
            'size' => $variant?->size,
            'pending' => $pending,
            'in_stock' => $held,
            'to_order' => bccomp($short, '0', 3) > 0 ? $short : '0.000',
        ];
    }

    private function mayEnter(User $user): void
    {
        if (! $user->can('inventory.entry')) {
            throw new DomainRefusal(__('This needs the “Stock in / Stock out” permission.'));
        }
    }

    private function trimQty(string $qty): string
    {
        return str_contains($qty, '.') ? rtrim(rtrim($qty, '0'), '.') : $qty;
    }
}

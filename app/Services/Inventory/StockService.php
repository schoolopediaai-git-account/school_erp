<?php

namespace App\Services\Inventory;

use App\Events\StockAdjusted;
use App\Events\StockHandedOver;
use App\Events\StockIssued;
use App\Events\StockReceived;
use App\Events\StockReturned;
use App\Events\StockReversed;
use App\Events\StockSold;
use App\Events\StockWrittenOff;
use App\Exceptions\DomainRefusal;
use App\Models\Accounts\Ledger;
use App\Models\Inventory\InventorySetting;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\StockBalance;
use App\Models\Inventory\StockCount;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockEntryLine;
use App\Models\Inventory\StockHandoverDue;
use App\Models\Inventory\StockLoan;
use App\Models\Inventory\StockMovement;
use App\Models\Inventory\Store;
use App\Models\Inventory\Unit;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Services\Accounts\FinancialYearService;
use App\Services\DocumentNumberService;
use App\Services\FeeOneOffChargeService;
use App\Support\Context\SchoolContext;
use App\Support\Files\Attachment;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Every movement of stock goes through here (inventory-module.md §5, §9;
 * M19-02, M19-08, M19-10, M19-24, M19-11, M19-27, M19-12, M19-34) - every
 * inventory screen, the opening stock import, the API and the console call
 * these methods. Nothing else writes stock_entries, stock_movements,
 * stock_balances or stock_loans.
 *
 * Posting - each validates $data with rules($type), refuses with a
 * DomainRefusal on the field at fault, and returns the entry made:
 *
 *   receive($data, $user)      Stock in: bought, from a vendor or for cash
 *   openingStock($data, $user) what a store already held on day one
 *   issue($data, $user)        Stock out to a department / member of staff.
 *                              A returnable item's line opens a stock loan
 *   transfer($data, $user)     from one store to another
 *   sell($data, $user)         Sold to a student - paid now, or to fee dues
 *   handOver($data, $user)     a kit paid through fees, given ("Dena baaki")
 *   receiveReturn($data, $user)  back from staff / a department (closes
 *                              loans), from a student (refund or size
 *                              exchange), or back to a vendor
 *   writeOff($data, $user)     damaged or lost - pending over the limit
 *   approve($entry, $user)     post a pending write-off   (inventory.approve)
 *   reject($entry, $reason, $user)  refuse it, nothing moves (inventory.approve)
 *   adjust($data, $user)       a count's differences, + and - (inventory.approve;
 *                              StockCountService::approve calls it)
 *   closeLoan($loan, $note, $user)  what is still out will not come back
 *   reverse($entry, $reason, $user)  "Correct a mistake": the opposite entry,
 *                              undoing loans, dues and the fee line with it
 *
 * Reading:
 *
 *   inStock, stockFor, pendingOut, entriesOn, lastPurchaseRate, saleRate
 *   openLoans($filters)        the "still to come back" list (a Builder)
 *   returnableLines($studentId)  what a student bought that can come back
 *   pendingApprovals()         write-offs and counts waiting for approval
 *
 * Kits are InventoryKitService's, counts StockCountService's, and the
 * "Dena baaki" rows (made from fee payments) HandoverDueService's.
 *
 * The rules, all inside one transaction per entry:
 *
 *   - Stock is SUM(stock_movements.qty) per store x item size. Movements are
 *     never changed or deleted; stock_balances is a fast copy kept in step
 *     here and rebuildable by rebuildBalances().
 *   - The balance rows are taken FOR UPDATE, always in (store, variant)
 *     order, before anything is read from them - two people issuing the last
 *     ten pieces at once queue, and the second is refused.
 *   - **Stock never goes below zero.** An issue for more than is there is a
 *     DomainRefusal on that line's qty field, naming what is there.
 *   - Value is **weighted average cost**: 10 at ₹20 and 10 at ₹22 make 20 at
 *     ₹21. A receipt moves the average; an issue takes stock out at it and
 *     leaves it where it was. The last pieces out take the whole remaining
 *     value, so a store at zero is worth exactly ₹0.
 *   - A line may be typed in a pack ("2 Box" of an item counted in pcs);
 *     it moves 20 pcs. The rate typed is per pack.
 *   - Nothing is edited after posting. reverse() posts the opposite
 *     movements as a new entry, links the two, and marks the original
 *     "reversed" - both stay on the record (§2.8).
 *
 * Numbers come from DocumentNumberService inside the same transaction:
 * IN/2026-27/0012, OUT/..., TRF/..., OPN/..., REV/..., SALE/..., HND/...,
 * RET/..., WO/..., ADJ/... - prefixes from inventory settings, one series
 * per kind per financial year. A sale paid now is its own receipt: its
 * number is what the parent is handed.
 *
 * The second part's rules (M19-11, M19-27, M19-12, M19-34):
 *
 *   - **A sale to fee dues never writes a fee table.** It raises a one-off
 *     bill line through the Fees module's FeeOneOffChargeService (the path
 *     library fines take) on the system head `inventory_sale`, made the
 *     first time. Correcting the sale withdraws that line through the same
 *     service - refused once any of it is paid at Collect fees (cancel the
 *     receipt there first). Off when settings say the school does not sell,
 *     or does not add sales to the fees.
 *   - **A sale is valued twice:** `amount` / `total_amount` at the sale rate
 *     (variant's, else the item's, unless typed), `cost_amount` at average
 *     cost - what the stock was worth.
 *   - **Returns come back at the cost they went out at**: a loan at the
 *     issue's cost, a student's return at the sale line's cost. A vendor
 *     return goes out at average cost.
 *   - **A student's return** names the sale (or handover) line it was bought
 *     on, never more than is left of it. Without an exchange, money goes
 *     back (payment `refund`, a mode) - only for a sale paid now; a fee-dues
 *     or handed-over line is exchanged or corrected instead. With an
 *     exchange, the new size goes out on a sale with no money (payment
 *     `exchange`, linked to the return): same item, and for a sale the same
 *     price.
 *   - **A write-off worth more than the approval limit** waits `pending` and
 *     moves nothing until approve(); someone who may approve posts it
 *     straight away. While pending, its quantity is held back from further
 *     write-offs (pendingOut), but other entries may still use the stock -
 *     approve() checks the store again and refuses when it is no longer
 *     there. Rejected write-offs keep their number; nothing moved.
 *   - **Loans:** a returnable item given out opens a stock_loans row per
 *     line. Correcting the Stock out is refused once any of it came back.
 *
 * Not yet here: refusing a money entry in a month Accounts has locked
 * (M19-30), and the Accounts postings themselves (M19-03 - every posting
 * raises an event with what it needs: StockSold, StockHandedOver,
 * StockReturned, StockWrittenOff, StockAdjusted; see StockEntryPosted).
 */
class StockService
{
    /** Most lines one entry takes. */
    private const MAX_LINES = 200;

    /** The fee head a sale to fee dues is billed on, found by this key. */
    public const FEE_SYSTEM_KEY = 'inventory_sale';

    /** Its code and starting name, when it is made the first time. */
    private const FEE_HEAD_CODE = 'INVENTORY_SALE';

    /** `reference_type` of the fee ledger entry a sale to fee dues posts. */
    public const FEE_REFERENCE = 'stock_entry';

    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly LookupCatalogue $lookups,
        private readonly SchoolContext $context,
        private readonly Attachment $attachments,
        private readonly FeeOneOffChargeService $fees,
    ) {}

    // ------------------------------------------------------------ rules

    /**
     * The fields of an entry of this kind - for the Livewire forms and the
     * API's FormRequests to share, so both surfaces validate the same way.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(string $type): array
    {
        $rules = [
            'entry_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'store_id' => ['required', 'integer'],
            'notes' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1', 'max:'.self::MAX_LINES],
            'lines.*.item_variant_id' => ['required', 'integer'],
            'lines.*.unit_id' => ['nullable', 'integer'],
            'lines.*.qty' => ['required', 'numeric', 'gt:0', 'max:999999999', 'decimal:0,3'],
            'lines.*.notes' => ['nullable', 'string', 'max:200'],
        ];

        return match ($type) {
            StockEntry::RECEIVE => [
                ...$rules,
                'vendor_ledger_id' => ['nullable', 'integer'],
                // Multi-company: the school whose accounts it goes in (StoreCompanies); empty = the default.
                'account_company_id' => ['nullable', 'integer'],
                'bill_no' => ['nullable', 'string', 'max:40'],
                'bill_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
                'attachment' => ['nullable', 'file', 'max:10240'],
                'lines.*.rate' => ['nullable', 'numeric', 'min:0', 'max:9999999999', 'decimal:0,2'],
            ],
            StockEntry::OPENING => [
                ...$rules,
                'lines.*.rate' => ['nullable', 'numeric', 'min:0', 'max:9999999999', 'decimal:0,2'],
            ],
            StockEntry::ISSUE => [
                ...$rules,
                'account_company_id' => ['nullable', 'integer'],
                'department_code' => ['nullable', 'string', 'max:20', 'required_without:staff_id'],
                'staff_id' => ['nullable', 'integer', 'required_without:department_code'],
                'lines.*.due_back_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:entry_date'],
            ],
            StockEntry::TRANSFER => [
                ...$rules,
                'to_store_id' => ['required', 'integer', 'different:store_id'],
            ],
            // lines: item_variant_id, unit_id?, qty, rate? (per unit typed; the sale rate when blank)
            StockEntry::SALE => [
                ...$rules,
                'student_id' => ['required', 'integer'],
                'payment' => ['required', 'string', 'in:'.StockEntry::PAY_NOW.','.StockEntry::PAY_FEE_DUES],
                'payment_mode_code' => ['nullable', 'string', 'max:20', 'required_if:payment,'.StockEntry::PAY_NOW],
                'payment_ref' => ['nullable', 'string', 'max:60'],
                'lines.*.rate' => ['nullable', 'numeric', 'min:0', 'max:9999999999', 'decimal:0,2'],
            ],
            // lines: stock_handover_due_id, item_variant_id (any size of the due's item), qty in the item's unit
            StockEntry::HANDOVER => [
                ...$rules,
                'student_id' => ['required', 'integer'],
                'lines.*.stock_handover_due_id' => ['required', 'integer'],
                'lines.*.unit_id' => ['prohibited'],
            ],
            // lines by return_from - staff/department: stock_loan_id, qty;
            // student: return_of_line_id, qty, exchange_variant_id?;
            // vendor: item_variant_id, unit_id?, qty. qty in the item's unit
            // except for a vendor's lines.
            StockEntry::RETURN => [
                ...$rules,
                'return_from' => ['required', 'string', 'in:'.implode(',', [StockEntry::FROM_STAFF, StockEntry::FROM_DEPARTMENT, StockEntry::FROM_STUDENT, StockEntry::FROM_VENDOR])],
                'student_id' => ['nullable', 'integer', 'required_if:return_from,'.StockEntry::FROM_STUDENT],
                'vendor_ledger_id' => ['nullable', 'integer', 'required_if:return_from,'.StockEntry::FROM_VENDOR],
                'bill_no' => ['nullable', 'string', 'max:40'],
                'refund_mode_code' => ['nullable', 'string', 'max:20'],
                'payment_ref' => ['nullable', 'string', 'max:60'],
                'lines.*.item_variant_id' => ['nullable', 'integer', 'required_if:return_from,'.StockEntry::FROM_VENDOR],
                'lines.*.stock_loan_id' => ['nullable', 'integer', 'required_if:return_from,'.StockEntry::FROM_STAFF.','.StockEntry::FROM_DEPARTMENT],
                'lines.*.return_of_line_id' => ['nullable', 'integer', 'required_if:return_from,'.StockEntry::FROM_STUDENT],
                'lines.*.exchange_variant_id' => ['nullable', 'integer'],
            ],
            // lines: item_variant_id, unit_id?, qty, reason_code (inventory_writeoff_reason), notes?
            StockEntry::WRITEOFF => [
                ...$rules,
                'attachment' => ['nullable', 'file', 'max:10240'],
                'lines.*.reason_code' => ['required', 'string', 'max:20'],
            ],
            // lines: item_variant_id, qty SIGNED in the item's unit (+ found more, - found less), notes?
            StockEntry::ADJUSTMENT => [
                ...$rules,
                'lines.*.unit_id' => ['prohibited'],
                'lines.*.qty' => ['required', 'numeric', 'not_in:0', 'min:-999999999', 'max:999999999', 'decimal:0,3'],
            ],
            default => $rules,
        };
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'lines.required' => __('Add at least one item.'),
            'lines.min' => __('Add at least one item.'),
            'lines.*.item_variant_id.required' => __('Choose the item.'),
            'lines.*.qty.required' => __('Enter how many.'),
            'lines.*.qty.gt' => __('Enter how many - more than zero.'),
            'lines.*.qty.decimal' => __('Up to 3 digits after the point.'),
            'lines.*.rate.decimal' => __('Rupees and up to two digits of paise.'),
            'department_code.required_without' => __('Choose the department or the member of staff it is given to.'),
            'staff_id.required_without' => __('Choose the department or the member of staff it is given to.'),
            'to_store_id.different' => __('Choose a different store to move it to.'),
            'entry_date.before_or_equal' => __('The date cannot be in the future.'),
            'lines.*.due_back_date.after_or_equal' => __('The return date cannot be before the entry date.'),
            'student_id.required' => __('Choose the student.'),
            'student_id.required_if' => __('Choose the student.'),
            'payment.required' => __('Choose how it is paid: now, or added to the fees.'),
            'payment_mode_code.required_if' => __('Choose how the money was paid - cash, UPI...'),
            'vendor_ledger_id.required_if' => __('Choose the shop it goes back to.'),
            'return_from.required' => __('Choose where it is coming back from.'),
            'lines.*.stock_loan_id.required_if' => __('Choose what is coming back from the list.'),
            'lines.*.return_of_line_id.required_if' => __('Choose what is coming back from the list.'),
            'lines.*.item_variant_id.required_if' => __('Choose the item.'),
            'lines.*.stock_handover_due_id.required' => __('Choose what is being handed over from the list.'),
            'lines.*.reason_code.required' => __('Choose why it is damaged or lost.'),
            'lines.*.qty.not_in' => __('Enter the difference - more or less than zero.'),
        ];
    }

    // ------------------------------------------------------------ posting

    /**
     * Stock in (Maal aaya). Raises stock and moves the average cost.
     *
     * $purchaseOrderId names the order to a shop the goods came against
     * (M19-09) - stored on the entry, nothing else. Only
     * PurchaseOrderService::receive() passes it, inside its own transaction
     * with the order locked; it is never read from $data, so a form or the
     * API cannot tie a Stock in to an order behind that service's back.
     *
     * @param  array<string, mixed>  $data  fields of rules('receive'); lines carry item_variant_id, unit_id?, qty, rate?
     *
     * @throws DomainRefusal
     */
    public function receive(array $data, User $user, ?int $purchaseOrderId = null): StockEntry
    {
        return $this->postIn(StockEntry::RECEIVE, $data, $user, $purchaseOrderId);
    }

    /**
     * What a store already held when inventory started - an `opening` entry,
     * at the rate given (or ₹0). Used by the Excel import too.
     *
     * @param  array<string, mixed>  $data  fields of rules('opening')
     *
     * @throws DomainRefusal
     */
    public function openingStock(array $data, User $user): StockEntry
    {
        return $this->postIn(StockEntry::OPENING, $data, $user);
    }

    /**
     * Stock out (Maal diya) to a department or a member of staff, at average
     * cost. Refused, line by line, for more than the store holds.
     *
     * @param  array<string, mixed>  $data  fields of rules('issue')
     *
     * @throws DomainRefusal
     */
    public function issue(array $data, User $user): StockEntry
    {
        $this->mayEnter($user);
        $values = $this->validate(StockEntry::ISSUE, $data);
        $store = $this->activeStore((int) $values['store_id'], 'store_id');
        $companyId = app(StoreCompanies::class)->stored($values['account_company_id'] ?? null);

        $departmentId = null;
        if (($values['department_code'] ?? null) !== null && $values['department_code'] !== '') {
            $departmentId = $this->lookups->find('department', (string) $values['department_code'])
                ?? throw DomainRefusal::forField('department_code', __('Choose the department from the list.'));
        }

        $staffId = null;
        if (($values['staff_id'] ?? null) !== null) {
            $staffId = Staff::query()->whereKey((int) $values['staff_id'])->value('id')
                ?? throw DomainRefusal::forField('staff_id', __('Choose the member of staff from the list.'));
        }

        $lines = $this->resolveLines($values['lines']);

        $entry = DB::transaction(function () use ($values, $store, $departmentId, $staffId, $lines, $user, $companyId) {
            $balances = $this->lock(array_map(fn ($l) => [$store->id, $l['variant']->id], $lines));

            $total = '0.00';
            foreach ($lines as $i => $line) {
                $key = $this->key($store->id, $line['variant']->id);
                $line['value'] = $this->takeOut($balances[$key], $line, $i, $store);
                $line['unit_cost'] = $balances[$key]->avg_cost;
                $line['rate'] = $this->ratePerTyped($line['value'], $line['qty']);
                $line['amount'] = $line['value'];
                $lines[$i] = $line;
                $total = bcadd($total, $line['value'], 2);
            }

            $entry = $this->createEntry(StockEntry::ISSUE, $values, $user, [
                'store_id' => $store->id,
                'department_id' => $departmentId,
                'staff_id' => $staffId,
                'total_amount' => $total,
                'account_company_id' => $companyId,
            ]);

            foreach ($lines as $i => $line) {
                $row = $this->createLine($entry, $line, $i, [
                    'due_back_date' => $values['lines'][$i]['due_back_date'] ?? null,
                ]);
                $this->move($entry, $row, $store->id, $line['variant']->id, '-'.$line['base_qty'], $line['unit_cost'], '-'.$line['value']);

                // Lab and sports things come back: who has them is a loan (M19-27).
                if ($line['variant']->item->is_returnable) {
                    StockLoan::query()->create([
                        'stock_entry_id' => $entry->id,
                        'stock_entry_line_id' => $row->id,
                        'store_id' => $store->id,
                        'item_variant_id' => $line['variant']->id,
                        'staff_id' => $staffId,
                        'department_id' => $departmentId,
                        'issued_on' => $entry->entry_date,
                        'due_back_date' => $row->due_back_date,
                        'qty_out' => $line['base_qty'],
                        'unit_cost' => $line['unit_cost'],
                        'status' => StockLoan::OPEN,
                    ]);
                }
            }

            $this->saveBalances($balances, $entry->entry_date);

            return $entry;
        });

        event(StockIssued::fromEntry($entry));

        return $entry;
    }

    /**
     * From one store to another, at the source store's average cost.
     *
     * @param  array<string, mixed>  $data  fields of rules('transfer')
     *
     * @throws DomainRefusal
     */
    public function transfer(array $data, User $user): StockEntry
    {
        $this->mayEnter($user);
        $values = $this->validate(StockEntry::TRANSFER, $data);
        $from = $this->activeStore((int) $values['store_id'], 'store_id');
        $to = $this->activeStore((int) $values['to_store_id'], 'to_store_id');

        // `different` compares strictly, so "3" and 3 pass it - check the stores themselves.
        if ($from->id === $to->id) {
            throw DomainRefusal::forField('to_store_id', __('Choose a different store to move it to.'));
        }
        $lines = $this->resolveLines($values['lines']);

        return DB::transaction(function () use ($values, $from, $to, $lines, $user) {
            $pairs = [];
            foreach ($lines as $line) {
                $pairs[] = [$from->id, $line['variant']->id];
                $pairs[] = [$to->id, $line['variant']->id];
            }
            $balances = $this->lock($pairs);

            $total = '0.00';
            foreach ($lines as $i => $line) {
                $source = $balances[$this->key($from->id, $line['variant']->id)];
                $line['unit_cost'] = $source->avg_cost;
                $line['value'] = $this->takeOut($source, $line, $i, $from);
                $this->putIn($balances[$this->key($to->id, $line['variant']->id)], $line['base_qty'], $line['value']);
                $line['rate'] = $this->ratePerTyped($line['value'], $line['qty']);
                $line['amount'] = $line['value'];
                $lines[$i] = $line;
                $total = bcadd($total, $line['value'], 2);
            }

            $entry = $this->createEntry(StockEntry::TRANSFER, $values, $user, [
                'store_id' => $from->id,
                'to_store_id' => $to->id,
                'total_amount' => $total,
            ]);

            foreach ($lines as $i => $line) {
                $row = $this->createLine($entry, $line, $i);
                $this->move($entry, $row, $from->id, $line['variant']->id, '-'.$line['base_qty'], $line['unit_cost'], '-'.$line['value']);
                $this->move($entry, $row, $to->id, $line['variant']->id, $line['base_qty'], $line['unit_cost'], $line['value']);
            }

            $this->saveBalances($balances, $entry->entry_date);

            return $entry;
        });
    }

    /**
     * "Correct a mistake" (§2.8). Posts the exact opposite of every movement
     * of the entry as a new `reversal` entry, links the two both ways, and
     * marks the original reversed. Refused when the stock it would take back
     * has already gone out - reverse the later issue first.
     *
     * A reversed receipt takes out the value it brought in (never more than
     * the store's remaining value), so a later issue's cost stays as posted.
     *
     * @throws DomainRefusal
     */
    public function reverse(StockEntry $entry, string $reason, User $user): StockEntry
    {
        $this->mayEnter($user);

        $reason = trim($reason);
        if ($reason === '') {
            throw DomainRefusal::forField('reason', __('Write why this entry is being corrected.'));
        }
        if (mb_strlen($reason) > 300) {
            throw DomainRefusal::forField('reason', __('Keep the reason under 300 letters.'));
        }

        $reversal = DB::transaction(function () use ($entry, $reason, $user) {
            // The entry's own row is the lock against two corrections at once.
            $original = StockEntry::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();

            if ($original->isReversal()) {
                throw new DomainRefusal(__(':number is itself a correction. Enter the stock again instead.', ['number' => $original->number]));
            }
            if ($original->status === StockEntry::PENDING) {
                throw new DomainRefusal(__(':number is waiting to be passed and has moved no stock. Refuse it instead.', ['number' => $original->number]));
            }
            if ($original->status === StockEntry::REJECTED) {
                throw new DomainRefusal(__(':number was refused and moved no stock. There is nothing to correct.', ['number' => $original->number]));
            }
            if ($original->status !== StockEntry::POSTED) {
                throw new DomainRefusal(__(':number has already been corrected.', ['number' => $original->number]));
            }

            // Loans, "Dena baaki" and the fee line go back with it - locked
            // and checked before any balance row, the order every path takes.
            $this->undoAround($original, $reason);

            $movements = StockMovement::query()->where('stock_entry_id', $original->id)->orderBy('id')->get();
            $balances = $this->lock($movements->map(fn (StockMovement $m) => [$m->store_id, $m->item_variant_id])->all());
            $variants = ItemVariant::query()->withTrashed()->with(['item' => fn ($q) => $q->withTrashed()->with('unit')])
                ->whereIn('id', $movements->pluck('item_variant_id'))->get()->keyBy('id');

            $planned = [];
            foreach ($movements as $m) {
                $balance = $balances[$this->key($m->store_id, $m->item_variant_id)];
                $qty = $this->neg((string) $m->qty);
                $value = $this->neg((string) $m->value);

                if (bccomp($qty, '0', 3) < 0) {
                    $out = $this->abs($qty);
                    if (bccomp((string) $balance->qty, $out, 3) < 0) {
                        $variant = $variants[$m->item_variant_id];
                        $unit = $variant->item->unit->code ?? '';

                        throw new DomainRefusal(__('Only :have :unit of :item are left in the store, and this correction takes back :want. Correct the entries that gave them out first.', [
                            'have' => $this->trimQty((string) $balance->qty), 'unit' => $unit,
                            'item' => $variant->label(), 'want' => $this->trimQty($out),
                        ]));
                    }

                    // Never more value than the store has left; all of it with the last pieces.
                    $outValue = bccomp((string) $balance->qty, $out, 3) === 0
                        ? (string) $balance->value
                        : $this->min($this->abs($value), (string) $balance->value);
                    $balance->qty = bcsub((string) $balance->qty, $out, 3);
                    $balance->value = bcsub((string) $balance->value, $outValue, 2);
                    // Taking back a receipt at its own cost moves the average back.
                    if (bccomp((string) $balance->qty, '0', 3) > 0) {
                        $balance->avg_cost = $this->round(bcdiv((string) $balance->value, (string) $balance->qty, 8), 4);
                    }
                    $value = '-'.$outValue;
                } else {
                    $this->putIn($balance, $qty, $value);
                }

                $planned[] = [$m, $qty, $value];
            }

            $reversal = $this->createEntry(StockEntry::REVERSAL, [
                'entry_date' => Carbon::today()->toDateString(),
                'notes' => $reason,
            ], $user, [
                'store_id' => $original->store_id,
                'to_store_id' => $original->to_store_id,
                'vendor_ledger_id' => $original->vendor_ledger_id,
                'bill_no' => $original->bill_no,
                'department_id' => $original->department_id,
                'staff_id' => $original->staff_id,
                'student_id' => $original->student_id,
                'payment' => $original->payment,
                'payment_mode_id' => $original->payment_mode_id,
                'return_from' => $original->return_from,
                'total_amount' => (string) $original->total_amount,
                'cost_amount' => (string) $original->cost_amount,
                'reversal_of_id' => $original->id,
                'account_company_id' => $original->account_company_id,
            ]);

            $lineMap = [];
            foreach (StockEntryLine::query()->where('stock_entry_id', $original->id)->orderBy('sort_order')->orderBy('id')->get() as $i => $line) {
                $lineMap[$line->id] = StockEntryLine::query()->create([
                    'stock_entry_id' => $reversal->id,
                    'item_variant_id' => $line->item_variant_id,
                    'unit_id' => $line->unit_id,
                    'qty' => $line->qty,
                    'factor' => $line->factor,
                    'base_qty' => $line->base_qty,
                    'rate' => $line->rate,
                    'amount' => $line->amount,
                    'cost_amount' => $line->cost_amount,
                    'reason_id' => $line->reason_id,
                    'notes' => $line->notes,
                    'sort_order' => $i,
                ]);
            }

            foreach ($planned as [$m, $qty, $value]) {
                $this->move($reversal, $lineMap[$m->stock_entry_line_id], $m->store_id, $m->item_variant_id, $qty, (string) $m->unit_cost, $value);
            }

            $this->saveBalances($balances, $reversal->entry_date);

            $original->update([
                'status' => StockEntry::REVERSED,
                'reversed_by_id' => $reversal->id,
                'reversal_reason' => $reason,
                'reversed_at' => now(),
            ]);

            return [$original, $reversal];
        });

        [$original, $made] = $reversal;
        event(StockReversed::between($original, $made));

        return $made;
    }

    // ------------------------------------------------------------ sale (M19-11)

    /**
     * Sold to a student (Becha, §5.3). Stock goes out at average cost; the
     * student is charged the sale rate.
     *
     * $data: entry_date, store_id, student_id, payment ('now' | 'fee_dues'),
     *   payment_mode_code (the payment_mode list - CASH, UPI...; required
     *   for 'now'), payment_ref?, notes?,
     *   lines: [{item_variant_id, unit_id?, qty, rate?}] - rate per unit
     *   typed; blank takes the size's sale rate, else the item's.
     *
     * 'now': the entry's number (SALE/2026-27/0001) is the receipt.
     * 'fee_dues': a one-off fee line for the total is raised in the same
     * transaction (FeeOneOffChargeService, head `inventory_sale`); the
     * entry's fee_demand_id names it and it shows on Collect fees.
     *
     * Refused when settings switch selling (or adding to the fees) off.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws DomainRefusal
     */
    public function sell(array $data, User $user): StockEntry
    {
        $this->mayEnter($user);
        $settings = InventorySetting::current();

        if (! $settings->sells_to_students) {
            throw new DomainRefusal(__('Selling to students is switched off in store settings.'));
        }

        $values = $this->validate(StockEntry::SALE, $data);

        if ($values['payment'] === StockEntry::PAY_FEE_DUES && ! $settings->allow_sale_to_fee_dues) {
            throw DomainRefusal::forField('payment', __('Adding a sale to the fees is switched off in store settings. Take the money now.'));
        }

        $store = $this->activeStore((int) $values['store_id'], 'store_id');
        $student = $this->student((int) $values['student_id']);
        $modeId = $values['payment'] === StockEntry::PAY_NOW ? $this->paymentMode($values['payment_mode_code'] ?? null, 'payment_mode_code') : null;

        $lines = $this->resolveLines($values['lines']);
        foreach ($lines as $i => $line) {
            $typed = $values['lines'][$i]['rate'] ?? null;
            $rate = $typed === null || $typed === '' ? $this->saleRate($line['variant'], $line['factor']) : $this->round((string) $typed, 2);

            if ($rate === null) {
                throw DomainRefusal::forField("lines.{$i}.rate", __('“:item” has no sale price. Enter the price.', ['item' => $line['variant']->label()]));
            }

            $lines[$i]['rate'] = $rate;
            $lines[$i]['amount'] = $this->round(bcmul($line['qty'], $rate, 6), 2);
        }

        $entry = DB::transaction(function () use ($values, $store, $student, $modeId, $lines, $user) {
            $balances = $this->lock(array_map(fn ($l) => [$store->id, $l['variant']->id], $lines));

            $total = '0.00';
            $cost = '0.00';
            foreach ($lines as $i => $line) {
                $key = $this->key($store->id, $line['variant']->id);
                $line['value'] = $this->takeOut($balances[$key], $line, $i, $store);
                $line['unit_cost'] = $balances[$key]->avg_cost;
                $lines[$i] = $line;
                $total = bcadd($total, $line['amount'], 2);
                $cost = bcadd($cost, $line['value'], 2);
            }

            if ($values['payment'] === StockEntry::PAY_FEE_DUES && bccomp($total, '0', 2) <= 0) {
                throw DomainRefusal::forField('payment', __('Nothing to add to the fees: the total is ₹0.'));
            }

            $entry = $this->createEntry(StockEntry::SALE, $values, $user, [
                'store_id' => $store->id,
                'student_id' => $student->id,
                'payment' => $values['payment'],
                'payment_mode_id' => $modeId,
                'payment_ref' => $this->blank($values['payment_ref'] ?? null),
                'total_amount' => $total,
                'cost_amount' => $cost,
            ]);

            foreach ($lines as $i => $line) {
                $row = $this->createLine($entry, $line, $i);
                $this->move($entry, $row, $store->id, $line['variant']->id, '-'.$line['base_qty'], (string) $line['unit_cost'], '-'.$line['value']);
            }

            $this->saveBalances($balances, $entry->entry_date);

            if ($values['payment'] === StockEntry::PAY_FEE_DUES) {
                $demandId = $this->fees->raise(
                    $student->id, self::FEE_SYSTEM_KEY, self::FEE_HEAD_CODE, __('Store sale'),
                    $total, $this->feeReason($entry, $lines), self::FEE_REFERENCE, $entry->id, $entry->entry_date->toDateString(),
                );
                $entry->update(['fee_demand_id' => $demandId]);
            }

            return $entry;
        });

        event(StockSold::fromEntry($entry));

        return $entry;
    }

    // ------------------------------------------------------------ handover (M19-34)

    /**
     * A kit paid for through fees, handed over against "Dena baaki" (§5.9).
     * A sale with no money ("paid via fees", payment fees_paid, numbered
     * HND/...): stock goes out at average cost, the dues are given against,
     * partly or in full. A due closes when all of it is given.
     *
     * $data: entry_date, store_id, student_id, notes?,
     *   lines: [{stock_handover_due_id, item_variant_id, qty}] - any size of
     *   the due's item, qty in the item's own unit, never more than is
     *   still to give.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws DomainRefusal
     */
    public function handOver(array $data, User $user): StockEntry
    {
        $this->mayEnter($user);
        $values = $this->validate(StockEntry::HANDOVER, $data);
        $store = $this->activeStore((int) $values['store_id'], 'store_id');
        $student = $this->student((int) $values['student_id']);
        $lines = $this->resolveLines($values['lines']);

        $entry = DB::transaction(function () use ($values, $store, $student, $lines, $user) {
            $dueIds = collect($values['lines'])->pluck('stock_handover_due_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            $dues = StockHandoverDue::query()->whereIn('id', $dueIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $want = [];
            foreach ($lines as $i => $line) {
                $due = $dues[(int) $values['lines'][$i]['stock_handover_due_id']] ?? null;

                if ($due === null || (int) $due->student_id !== (int) $student->id) {
                    throw DomainRefusal::forField("lines.{$i}.stock_handover_due_id", __('Choose what is being handed over from the list.'));
                }
                if ($due->status !== StockHandoverDue::OPEN) {
                    throw DomainRefusal::forField("lines.{$i}.stock_handover_due_id", $due->status === StockHandoverDue::CLOSED
                        ? __('This has already been handed over in full.')
                        : __('This is no longer owed: :why', ['why' => (string) $due->cancelled_reason]));
                }
                if ((int) $line['variant']->item_id !== (int) $due->item_id) {
                    throw DomainRefusal::forField("lines.{$i}.item_variant_id", __('Give a size of the item that is owed.'));
                }

                $want[$due->id] = bcadd($want[$due->id] ?? '0', $line['base_qty'], 3);
                if (bccomp($want[$due->id], $due->outstanding(), 3) > 0) {
                    throw DomainRefusal::forField("lines.{$i}.qty", __('Only :n :unit of “:item” is still to be given.', [
                        'n' => $this->trimQty($due->outstanding()), 'unit' => $line['variant']->item->unit->code, 'item' => $line['variant']->item->name,
                    ]));
                }
            }

            $balances = $this->lock(array_map(fn ($l) => [$store->id, $l['variant']->id], $lines));

            $cost = '0.00';
            foreach ($lines as $i => $line) {
                $key = $this->key($store->id, $line['variant']->id);
                $line['value'] = $this->takeOut($balances[$key], $line, $i, $store);
                $line['unit_cost'] = $balances[$key]->avg_cost;
                $line['rate'] = '0.00';
                $line['amount'] = '0.00';
                $lines[$i] = $line;
                $cost = bcadd($cost, $line['value'], 2);
            }

            $entry = $this->createEntry(StockEntry::SALE, $values, $user, [
                'store_id' => $store->id,
                'student_id' => $student->id,
                'payment' => StockEntry::PAY_FEES_PAID,
                'total_amount' => '0.00',
                'cost_amount' => $cost,
            ], StockEntry::HANDOVER);

            foreach ($lines as $i => $line) {
                $row = $this->createLine($entry, $line, $i, ['stock_handover_due_id' => (int) $values['lines'][$i]['stock_handover_due_id']]);
                $this->move($entry, $row, $store->id, $line['variant']->id, '-'.$line['base_qty'], (string) $line['unit_cost'], '-'.$line['value']);
            }

            $this->saveBalances($balances, $entry->entry_date);

            foreach ($want as $dueId => $qty) {
                $due = $dues[$dueId];
                $due->qty_given = bcadd((string) $due->qty_given, $qty, 3);
                if (bccomp((string) $due->qty_given, (string) $due->qty_due, 3) >= 0) {
                    $due->status = StockHandoverDue::CLOSED;
                }
                $due->save();
            }

            return $entry;
        });

        event(StockHandedOver::fromEntry($entry));

        return $entry;
    }

    // ------------------------------------------------------------ returns (M19-27)

    /**
     * Wapas aaya (§5.4) - one return, from one source:
     *
     *   return_from 'staff' | 'department': lines [{stock_loan_id, qty}] -
     *     the open loans of ONE holder; part or all of each. Comes back at
     *     the cost it went out at; a loan closes when all of it is back.
     *   return_from 'student': student_id, lines [{return_of_line_id, qty,
     *     exchange_variant_id?}] - a line of this student's sale or handover
     *     (returnableLines()). Without exchange_variant_id, money goes back
     *     at the line's sale rate (only for a sale paid now; needs
     *     refund_mode_code, payment_ref?). With it, a size exchange: the new
     *     size of the same item goes out on a sale with no money (payment
     *     'exchange', linked_entry_id -> this return); for a sale, the new
     *     size must have the same price.
     *   return_from 'vendor': vendor_ledger_id, bill_no?, lines
     *     [{item_variant_id, unit_id?, qty}] - stock OUT at average cost.
     *
     * Common: entry_date, store_id (where it comes back to / goes from), notes?.
     * qty is in the item's own unit, except a vendor's lines (any pack).
     *
     * @param  array<string, mixed>  $data
     *
     * @throws DomainRefusal
     */
    public function receiveReturn(array $data, User $user): StockEntry
    {
        $this->mayEnter($user);
        $values = $this->validate(StockEntry::RETURN, $data);
        $store = $this->activeStore((int) $values['store_id'], 'store_id');

        return match ($values['return_from']) {
            StockEntry::FROM_STUDENT => $this->returnFromStudent($values, $store, $user),
            StockEntry::FROM_VENDOR => $this->returnToVendor($values, $store, $user),
            default => $this->returnLoans($values, $store, $user),
        };
    }

    /**
     * What is still out will not come back - lost or used up while with the
     * borrower. Closes the loan as `lost`; no stock moves (it left the store
     * when it was given).
     *
     * @throws DomainRefusal
     */
    public function closeLoan(StockLoan $loan, string $note, User $user): StockLoan
    {
        $this->mayEnter($user);
        $note = trim($note);

        if ($note === '' || mb_strlen($note) > 300) {
            throw DomainRefusal::forField('note', __('Write, in under 300 letters, why it will not come back.'));
        }

        return DB::transaction(function () use ($loan, $note) {
            $locked = StockLoan::query()->whereKey($loan->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== StockLoan::OPEN) {
                throw new DomainRefusal(__('This is not out any more.'));
            }

            $locked->update(['status' => StockLoan::LOST, 'closed_at' => now(), 'closed_note' => $note]);

            return $locked;
        });
    }

    // ------------------------------------------------------------ write-off (M19-12)

    /**
     * Kharab / Kho gaya (§5.5): damaged or lost, out at average cost.
     *
     * $data: entry_date, store_id, notes?, attachment? (photo or PDF),
     *   lines: [{item_variant_id, unit_id?, qty, reason_code, notes?}] -
     *   reason_code from the inventory_writeoff_reason list.
     *
     * Worth more than inventory settings' writeoff_approval_limit, and
     * entered by someone without inventory.approve: saved `pending` with its
     * estimated value, **moving nothing**, until approve() or reject().
     * Otherwise posted at once (approved_by set when it was over the limit).
     * Either way it may not take more than the store holds less what other
     * pending write-offs already hold back.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws DomainRefusal
     */
    public function writeOff(array $data, User $user): StockEntry
    {
        $this->mayEnter($user);
        $values = $this->validate(StockEntry::WRITEOFF, $data);
        $store = $this->activeStore((int) $values['store_id'], 'store_id');
        $lines = $this->resolveLines($values['lines']);

        foreach ($lines as $i => $line) {
            $lines[$i]['reason_id'] = $this->lookups->find('inventory_writeoff_reason', (string) $values['lines'][$i]['reason_code'])
                ?? throw DomainRefusal::forField("lines.{$i}.reason_code", __('Choose from the list why it is damaged or lost.'));
        }

        $file = $data['attachment'] ?? null;
        $stored = $file instanceof UploadedFile
            ? $this->attachments->store($file, 'inventory/writeoffs', Attachment::DOCUMENTS + Attachment::PHOTOS, 10240, __('Attach a photo or a PDF.'))
            : [];

        try {
            $entry = DB::transaction(function () use ($values, $store, $lines, $user, $stored) {
                $balances = $this->lock(array_map(fn ($l) => [$store->id, $l['variant']->id], $lines));
                $held = $this->pendingOut($store->id, array_map(fn ($l) => $l['variant']->id, $lines));

                // What it is worth today, and whether that much is free to write off.
                $free = [];
                $estimate = '0.00';
                foreach ($lines as $i => $line) {
                    $key = $this->key($store->id, $line['variant']->id);
                    $balance = $balances[$key];
                    $free[$key] ??= bcsub((string) $balance->qty, $held[$line['variant']->id] ?? '0', 3);

                    if (bccomp($line['base_qty'], $free[$key], 3) > 0) {
                        $unit = $line['variant']->item->unit->code;
                        $pending = $held[$line['variant']->id] ?? null;

                        throw DomainRefusal::forField("lines.{$i}.qty", $pending !== null && bccomp($pending, '0', 3) > 0
                            ? __('Only :have :unit of :item can be marked damaged or lost: :held more are in an entry waiting to be passed.', ['have' => $this->trimQty(bccomp($free[$key], '0', 3) > 0 ? $free[$key] : '0'), 'unit' => $unit, 'item' => $line['variant']->label(), 'held' => $this->trimQty($pending)])
                            : __('Only :have :unit of :item in :store.', ['have' => $this->trimQty((string) $balance->qty), 'unit' => $unit, 'item' => $line['variant']->label(), 'store' => $store->name]));
                    }

                    $free[$key] = bcsub($free[$key], $line['base_qty'], 3);
                    $value = $this->min($this->round(bcmul($line['base_qty'], (string) $balance->avg_cost, 8), 2), (string) $balance->value);
                    $lines[$i]['estimate'] = $value;
                    $estimate = bcadd($estimate, $value, 2);
                }

                $over = bccomp($estimate, (string) InventorySetting::current()->writeoff_approval_limit, 2) > 0;

                if ($over && ! $user->can('inventory.approve')) {
                    $entry = $this->createEntry(StockEntry::WRITEOFF, $values, $user, [
                        'store_id' => $store->id,
                        'status' => StockEntry::PENDING,
                        'total_amount' => $estimate,
                        ...$stored,
                    ]);

                    foreach ($lines as $i => $line) {
                        $line['value'] = $line['estimate'];
                        $line['rate'] = $this->ratePerTyped($line['estimate'], $line['qty']);
                        $line['amount'] = $line['estimate'];
                        $this->createLine($entry, $line, $i, ['reason_id' => $line['reason_id']]);
                    }

                    return $entry;
                }

                $total = '0.00';
                foreach ($lines as $i => $line) {
                    $key = $this->key($store->id, $line['variant']->id);
                    $line['value'] = $this->takeOut($balances[$key], $line, $i, $store);
                    $line['unit_cost'] = $balances[$key]->avg_cost;
                    $line['rate'] = $this->ratePerTyped($line['value'], $line['qty']);
                    $line['amount'] = $line['value'];
                    $lines[$i] = $line;
                    $total = bcadd($total, $line['value'], 2);
                }

                $entry = $this->createEntry(StockEntry::WRITEOFF, $values, $user, [
                    'store_id' => $store->id,
                    'total_amount' => $total,
                    'approved_by' => $over ? $user->id : null,
                    'approved_at' => $over ? now() : null,
                    ...$stored,
                ]);

                foreach ($lines as $i => $line) {
                    $row = $this->createLine($entry, $line, $i, ['reason_id' => $line['reason_id']]);
                    $this->move($entry, $row, $store->id, $line['variant']->id, '-'.$line['base_qty'], (string) $line['unit_cost'], '-'.$line['value']);
                }

                $this->saveBalances($balances, $entry->entry_date);

                return $entry;
            });
        } catch (Throwable $e) {
            $this->attachments->forget($stored['attachment_disk'] ?? null, $stored['attachment_path'] ?? null);

            throw $e;
        }

        if ($entry->status === StockEntry::POSTED) {
            event(StockWrittenOff::fromEntry($entry));
        } else {
            // Waiting on the Approvals page: whoever may pass it hears at
            // once (owner, 2026-12-13); never the person who entered it.
            app(StoreWaitingService::class)->writeOffWaiting($entry);
        }

        return $entry;
    }

    /**
     * Pass a pending write-off (needs inventory.approve): the stock goes out
     * now, at today's average cost, dated the write-off's own date. Refused
     * when the store no longer holds it - something else used it meanwhile.
     *
     * @throws DomainRefusal
     */
    public function approve(StockEntry $entry, User $user): StockEntry
    {
        $this->mayApprove($user);

        $posted = DB::transaction(function () use ($entry, $user) {
            $locked = StockEntry::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();

            if ($locked->type !== StockEntry::WRITEOFF || $locked->status !== StockEntry::PENDING) {
                throw new DomainRefusal(__(':number is not waiting to be passed.', ['number' => $locked->number]));
            }

            $store = Store::query()->withTrashed()->findOrFail($locked->store_id);
            $rows = StockEntryLine::query()->where('stock_entry_id', $locked->id)
                ->with(['variant' => fn ($q) => $q->with(['item' => fn ($i) => $i->withTrashed()->with('unit')])])
                ->orderBy('sort_order')->orderBy('id')->get();
            $balances = $this->lock($rows->map(fn (StockEntryLine $r) => [$locked->store_id, $r->item_variant_id])->all());

            $total = '0.00';
            foreach ($rows as $i => $row) {
                $key = $this->key($locked->store_id, $row->item_variant_id);
                $line = ['variant' => $row->variant, 'base_qty' => (string) $row->base_qty];

                try {
                    $value = $this->takeOut($balances[$key], $line, $i, $store);
                } catch (DomainRefusal $e) {
                    throw new DomainRefusal(__(':number cannot be passed: :why', ['number' => $locked->number, 'why' => $e->getMessage()]));
                }

                $row->update(['rate' => $this->ratePerTyped($value, (string) $row->qty), 'amount' => $value, 'cost_amount' => $value]);
                $this->move($locked, $row, $locked->store_id, $row->item_variant_id, '-'.$row->base_qty, (string) $balances[$key]->avg_cost, '-'.$value);
                $total = bcadd($total, $value, 2);
            }

            $this->saveBalances($balances, $locked->entry_date);

            $locked->update([
                'status' => StockEntry::POSTED,
                'approved_by' => $user->id,
                'approved_at' => now(),
                'total_amount' => $total,
                'cost_amount' => $total,
            ]);

            return $locked;
        });

        event(StockWrittenOff::fromEntry($posted));

        return $posted;
    }

    /**
     * Refuse a pending write-off (needs inventory.approve). Nothing moved
     * and nothing will; the entry stays, marked rejected, with the reason.
     *
     * @throws DomainRefusal
     */
    public function reject(StockEntry $entry, string $reason, User $user): StockEntry
    {
        $this->mayApprove($user);
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > 300) {
            throw DomainRefusal::forField('reason', __('Write, in under 300 letters, why it is refused.'));
        }

        return DB::transaction(function () use ($entry, $reason, $user) {
            $locked = StockEntry::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== StockEntry::PENDING) {
                throw new DomainRefusal(__(':number is not waiting to be passed.', ['number' => $locked->number]));
            }

            $locked->update([
                'status' => StockEntry::REJECTED,
                'rejected_by' => $user->id,
                'rejected_at' => now(),
                'rejected_reason' => $reason,
            ]);

            return $locked;
        });
    }

    // ------------------------------------------------------------ adjustment (M19-12)

    /**
     * Put stock right by a count (needs inventory.approve) - one `adjustment`
     * entry, + lines in at today's average cost (the last cost, or the
     * item's purchase rate, when there is none), - lines out at average cost.
     * StockCountService::approve() calls it with a count's differences.
     *
     * $data: entry_date, store_id, notes?, lines: [{item_variant_id, qty
     *   SIGNED in the item's own unit, notes?}].
     *
     * The entry's total_amount is the value moved both ways (in + out);
     * lines keep the size of the difference, its sign is on the movement.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws DomainRefusal
     */
    public function adjust(array $data, User $user): StockEntry
    {
        $this->mayApprove($user);
        $values = $this->validate(StockEntry::ADJUSTMENT, $data);
        $store = Store::query()->whereKey((int) $values['store_id'])->first()
            ?? throw DomainRefusal::forField('store_id', __('Choose the store from the list.'));

        $lines = [];
        foreach (array_values($values['lines']) as $i => $typed) {
            $variant = ItemVariant::query()->withTrashed()->with(['item' => fn ($q) => $q->withTrashed()->with('unit')])->find((int) $typed['item_variant_id'])
                ?? throw DomainRefusal::forField("lines.{$i}.item_variant_id", __('Choose the item from the list.'));
            $signed = $this->round((string) $typed['qty'], 3);
            $line = $this->plainLine($variant, $this->abs($signed), $i, $typed['notes'] ?? null);
            $line['in'] = ! str_starts_with($signed, '-');
            $lines[] = $line;
        }

        $entry = DB::transaction(function () use ($values, $store, $lines, $user) {
            $balances = $this->lock(array_map(fn ($l) => [$store->id, $l['variant']->id], $lines));

            $total = '0.00';
            foreach ($lines as $i => $line) {
                $key = $this->key($store->id, $line['variant']->id);
                $balance = $balances[$key];

                if ($line['in']) {
                    $cost = bccomp((string) $balance->avg_cost, '0', 4) > 0
                        ? (string) $balance->avg_cost
                        : $this->fallbackCost($store->id, $line['variant']);
                    $line['unit_cost'] = $cost;
                    $line['value'] = $this->round(bcmul($line['base_qty'], $cost, 8), 2);
                    $this->putIn($balance, $line['base_qty'], $line['value']);
                } else {
                    $line['unit_cost'] = (string) $balance->avg_cost;
                    $line['value'] = $this->takeOut($balance, $line, $i, $store);
                }

                $line['rate'] = $this->ratePerTyped($line['value'], $line['qty']);
                $line['amount'] = $line['value'];
                $lines[$i] = $line;
                $total = bcadd($total, $line['value'], 2);
            }

            $entry = $this->createEntry(StockEntry::ADJUSTMENT, $values, $user, [
                'store_id' => $store->id,
                'total_amount' => $total,
                'approved_by' => $user->id,
                'approved_at' => now(),
            ]);

            foreach ($lines as $i => $line) {
                $row = $this->createLine($entry, $line, $i);
                $sign = $line['in'] ? '' : '-';
                $this->move($entry, $row, $store->id, $line['variant']->id, $sign.$line['base_qty'], (string) $line['unit_cost'], $sign.$line['value']);
            }

            $this->saveBalances($balances, $entry->entry_date);

            return $entry;
        });

        event(StockAdjusted::fromEntry($entry));

        return $entry;
    }

    // ------------------------------------------------------------ reading

    /**
     * The quantity pending write-offs hold back in a store, per size - what
     * a new write-off may not take as well.
     *
     * @param  list<int>  $variantIds
     * @return array<int, string> variant id => qty in the item's unit
     */
    public function pendingOut(int $storeId, array $variantIds): array
    {
        if ($variantIds === []) {
            return [];
        }

        return StockEntryLine::query()
            ->join('stock_entries', 'stock_entries.id', '=', 'stock_entry_lines.stock_entry_id')
            ->where('stock_entries.store_id', $storeId)
            ->where('stock_entries.type', StockEntry::WRITEOFF)
            ->where('stock_entries.status', StockEntry::PENDING)
            ->whereIn('stock_entry_lines.item_variant_id', $variantIds)
            ->groupBy('stock_entry_lines.item_variant_id')
            ->selectRaw('stock_entry_lines.item_variant_id AS variant_id, SUM(stock_entry_lines.base_qty) AS qty')
            ->pluck('qty', 'variant_id')
            ->mapWithKeys(fn ($q, $id) => [(int) $id => bcadd((string) $q, '0', 3)])
            ->all();
    }

    /**
     * What a size sells for, per the unit given by its factor (per the
     * item's own unit by default): the size's sale rate, else the item's.
     * Null when neither is set.
     */
    public function saleRate(ItemVariant $variant, string $factor = '1'): ?string
    {
        $rate = $variant->sale_rate ?? $variant->item?->sale_rate;

        return $rate === null ? null : $this->round(bcmul((string) $rate, $factor, 6), 2);
    }

    /**
     * "Wapas lena baaki" (still to come back) - the open loans, overdue
     * first, then by due date. A Builder: the screen paginates it.
     *
     * @param  array{store_id?: int|null, staff_id?: int|null, department_code?: string|null, overdue?: bool, q?: string|null}  $filters
     * @return Builder<StockLoan>
     */
    public function openLoans(array $filters = []): Builder
    {
        $department = ($filters['department_code'] ?? null) ? $this->lookups->find('department', (string) $filters['department_code']) : null;
        $term = trim((string) ($filters['q'] ?? ''));

        return StockLoan::query()
            ->open()
            ->with(['variant.item.unit', 'staff:id,first_name,middle_name,last_name', 'department:id,code,name', 'store:id,name', 'entry:id,number,entry_date'])
            ->when(($filters['store_id'] ?? null) !== null, fn (Builder $q) => $q->where('store_id', (int) $filters['store_id']))
            ->when(($filters['staff_id'] ?? null) !== null, fn (Builder $q) => $q->where('staff_id', (int) $filters['staff_id']))
            ->when(($filters['department_code'] ?? null) ? true : false, fn (Builder $q) => $q->where('department_id', $department ?? 0))
            ->when((bool) ($filters['overdue'] ?? false), fn (Builder $q) => $q->whereNotNull('due_back_date')->whereDate('due_back_date', '<', Carbon::today()))
            ->when($term !== '', fn (Builder $q) => $q->whereHas('variant.item', fn (Builder $i) => $i->search($term)))
            ->orderByRaw('due_back_date IS NULL')
            ->orderBy('due_back_date')
            ->orderBy('id');
    }

    /**
     * What a student was sold or handed and can still bring back, newest
     * first - the lines a student's return picks from.
     *
     * @return list<array{line_id: int, entry_id: int, number: string, date: string, payment: string|null, item_id: int, item_variant_id: int, label: string, unit: string, qty_left: string, sale_rate: string, exchange_only: bool}>
     */
    public function returnableLines(int $studentId): array
    {
        $lines = StockEntryLine::query()
            ->join('stock_entries', 'stock_entries.id', '=', 'stock_entry_lines.stock_entry_id')
            ->where('stock_entries.type', StockEntry::SALE)
            ->where('stock_entries.status', StockEntry::POSTED)
            ->where('stock_entries.student_id', $studentId)
            ->orderByDesc('stock_entries.entry_date')->orderByDesc('stock_entry_lines.id')
            ->limit(300)
            ->with(['variant' => fn ($q) => $q->with(['item' => fn ($i) => $i->withTrashed()->with('unit')])])
            ->get(['stock_entry_lines.*', 'stock_entries.number AS entry_number', 'stock_entries.entry_date AS entry_day', 'stock_entries.payment AS entry_payment']);

        $returned = $this->returnedSoFar($lines->pluck('id')->map(fn ($id) => (int) $id)->all());
        $out = [];

        foreach ($lines as $line) {
            $left = bcsub((string) $line->base_qty, $returned[$line->id] ?? '0', 3);

            if (bccomp($left, '0', 3) <= 0) {
                continue;
            }

            $payment = $line->getAttribute('entry_payment');
            $out[] = [
                'line_id' => (int) $line->id,
                'entry_id' => (int) $line->stock_entry_id,
                'number' => (string) $line->getAttribute('entry_number'),
                'date' => Carbon::parse((string) $line->getAttribute('entry_day'))->toDateString(),
                'payment' => $payment === null ? null : (string) $payment,
                'item_id' => (int) $line->variant->item_id,
                'item_variant_id' => (int) $line->item_variant_id,
                'label' => $line->variant->label(),
                'unit' => (string) $line->variant->item->unit->code,
                'qty_left' => $left,
                'sale_rate' => $this->round(bcdiv((string) $line->rate, (string) $line->factor, 8), 2),
                // Money back only for a sale paid there and then.
                'exchange_only' => $payment !== StockEntry::PAY_NOW,
            ];
        }

        return $out;
    }

    /**
     * What waits for the principal: pending write-offs and submitted
     * counts, oldest first.
     *
     * @return array{entries: Collection<int, StockEntry>, counts: Collection<int, StockCount>, total: int}
     */
    public function pendingApprovals(): array
    {
        $entries = StockEntry::query()->where('status', StockEntry::PENDING)
            ->with(['store:id,name', 'creator:id,name', 'lines.variant.item.unit', 'lines.reason:id,name'])
            ->orderBy('entry_date')->orderBy('id')->get();
        $counts = StockCount::query()->where('status', StockCount::SUBMITTED)
            ->with(['store:id,name', 'counter:id,name'])->withCount(['lines as differences_count' => fn ($q) => $q->where('difference', '!=', 0)])
            ->orderBy('counted_on')->orderBy('id')->get();

        return ['entries' => $entries, 'counts' => $counts, 'total' => $entries->count() + $counts->count()];
    }

    /** How much of one size a store holds, in the item's own unit ("45.000"). */
    public function inStock(int $variantId, int $storeId): string
    {
        return (string) (StockBalance::query()->where('store_id', $storeId)->where('item_variant_id', $variantId)->value('qty') ?? '0.000');
    }

    /**
     * The same for many sizes at once - one query for a whole form.
     *
     * @param  list<int>  $variantIds
     * @return array<int, string> variant id => qty
     */
    public function stockFor(array $variantIds, int $storeId): array
    {
        if ($variantIds === []) {
            return [];
        }

        return StockBalance::query()->where('store_id', $storeId)->whereIn('item_variant_id', $variantIds)
            ->pluck('qty', 'item_variant_id')->map(fn ($q) => (string) $q)->all();
    }

    /**
     * The entries of these kinds dated on one day, newest first, with what
     * a list or a slip shows of them (stores, who, lines and their items).
     *
     * @param  list<string>  $types  StockEntry::ISSUE, StockEntry::TRANSFER...
     * @return Collection<int, StockEntry>
     */
    public function entriesOn(string $date, array $types, int $limit = 100): Collection
    {
        return StockEntry::query()
            ->whereDate('entry_date', $date)
            ->whereIn('type', $types)
            ->with(['store:id,name', 'toStore:id,name', 'staff:id,first_name,middle_name,last_name', 'creator:id,name', 'lines.variant.item.unit', 'lines.unit'])
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /**
     * The rate this size was last bought at, per the unit asked for (per the
     * item's own unit when none) - what Stock in fills the rate with (§2.4).
     * Falls back to the item's purchase rate.
     */
    public function lastPurchaseRate(int $variantId, ?int $unitId = null): ?string
    {
        $last = StockEntryLine::query()
            ->join('stock_entries', 'stock_entries.id', '=', 'stock_entry_lines.stock_entry_id')
            ->where('stock_entry_lines.item_variant_id', $variantId)
            ->where('stock_entries.type', StockEntry::RECEIVE)
            ->where('stock_entries.status', StockEntry::POSTED)
            ->orderByDesc('stock_entries.entry_date')->orderByDesc('stock_entry_lines.id')
            ->first(['stock_entry_lines.rate', 'stock_entry_lines.factor']);

        $variant = ItemVariant::query()->with('item')->find($variantId);
        $factor = $unitId !== null ? (string) (Unit::query()->whereKey($unitId)->value('factor') ?? '1') : '1';

        if ($last !== null) {
            // Per base unit, then per the unit asked for.
            $perBase = bcdiv((string) $last->rate, (string) $last->factor, 6);

            return $this->round(bcmul($perBase, $factor, 6), 2);
        }

        $rate = $variant?->item?->purchase_rate;

        return $rate === null ? null : $this->round(bcmul((string) $rate, $factor, 6), 2);
    }

    /**
     * Rebuild stock_balances from stock_movements: qty and value are the
     * sums, the average is value / qty. Returns how many rows changed.
     * scope-exempt: run for every school, or for the one given.
     */
    public function rebuildBalances(?int $schoolId = null): int
    {
        return DB::transaction(function () use ($schoolId) {
            $sums = StockMovement::query()->withoutGlobalScopes()
                ->when($schoolId !== null, fn ($q) => $q->where('school_id', $schoolId))
                ->groupBy('school_id', 'store_id', 'item_variant_id')
                ->selectRaw('school_id, store_id, item_variant_id, SUM(qty) AS qty, SUM(value) AS value, MAX(moved_on) AS last_moved_on')
                ->get();

            $changed = 0;
            $seen = [];

            foreach ($sums as $sum) {
                $qty = $this->round((string) $sum->qty, 3);
                $value = $this->round((string) $sum->value, 2);
                $seen[] = $this->key((int) $sum->store_id, (int) $sum->item_variant_id);

                $row = StockBalance::query()->withoutGlobalScopes()
                    ->where('store_id', $sum->store_id)->where('item_variant_id', $sum->item_variant_id)
                    ->lockForUpdate()->first();

                $avg = bccomp($qty, '0', 3) > 0
                    ? $this->round(bcdiv($value, $qty, 8), 4)
                    : (string) ($row->avg_cost ?? $this->lastCost((int) $sum->store_id, (int) $sum->item_variant_id));

                if ($row !== null && bccomp((string) $row->qty, $qty, 3) === 0 && bccomp((string) $row->value, $value, 2) === 0) {
                    continue;
                }

                $changed++;
                StockBalance::query()->withoutGlobalScopes()->updateOrInsert(
                    ['store_id' => $sum->store_id, 'item_variant_id' => $sum->item_variant_id],
                    ['school_id' => $sum->school_id, 'qty' => $qty, 'value' => $value, 'avg_cost' => $avg,
                        'last_moved_on' => $sum->last_moved_on, 'updated_at' => now(), 'created_at' => $row->created_at ?? now()],
                );
            }

            // Rows with no movements behind them at all hold nothing.
            $orphans = StockBalance::query()->withoutGlobalScopes()
                ->when($schoolId !== null, fn ($q) => $q->where('school_id', $schoolId))
                ->where(fn ($q) => $q->where('qty', '!=', 0)->orWhere('value', '!=', 0))
                ->get()
                ->reject(fn (StockBalance $b) => in_array($this->key($b->store_id, $b->item_variant_id), $seen, true));

            foreach ($orphans as $orphan) {
                $changed++;
                StockBalance::query()->withoutGlobalScopes()->whereKey($orphan->id)->update(['qty' => 0, 'value' => 0, 'updated_at' => now()]);
            }

            return $changed;
        });
    }

    // ------------------------------------------------------------ internals

    /** Receive and opening: stock in at the rate typed. */
    private function postIn(string $type, array $data, User $user, ?int $purchaseOrderId = null): StockEntry
    {
        $this->mayEnter($user);
        $values = $this->validate($type, $data);
        $store = $this->activeStore((int) $values['store_id'], 'store_id');

        $companies = app(StoreCompanies::class);
        $companyId = $type === StockEntry::RECEIVE ? $companies->stored($values['account_company_id'] ?? null) : null;

        $vendorId = null;
        if ($type === StockEntry::RECEIVE && ($values['vendor_ledger_id'] ?? null) !== null) {
            // The vendor must be one of that company's ledgers.
            $vendorId = $companies->within($companyId, fn () => Ledger::query()->where('kind', Ledger::PARTY)->whereKey((int) $values['vendor_ledger_id'])->value('id'))
                ?? throw DomainRefusal::forField('vendor_ledger_id', __('Choose the shop from the list.'));
        }

        $lines = $this->resolveLines($values['lines']);
        $total = '0.00';
        foreach ($lines as $i => $line) {
            $rate = $this->round((string) ($values['lines'][$i]['rate'] ?? '0'), 2);
            $line['rate'] = $rate;
            $line['amount'] = $this->round(bcmul($line['qty'], $rate, 6), 2);
            $line['value'] = $line['amount'];
            $line['unit_cost'] = $this->round(bcdiv($line['amount'], $line['base_qty'], 8), 4);
            $lines[$i] = $line;
            $total = bcadd($total, $line['amount'], 2);
        }

        $file = $data['attachment'] ?? null;
        $stored = $file instanceof UploadedFile
            ? $this->attachments->store($file, 'inventory/bills', Attachment::DOCUMENTS + Attachment::PHOTOS, 10240, __('Attach a photo or a PDF of the bill.'))
            : [];

        try {
            $entry = DB::transaction(function () use ($type, $values, $store, $vendorId, $lines, $total, $user, $stored, $purchaseOrderId, $companyId) {
                $balances = $this->lock(array_map(fn ($l) => [$store->id, $l['variant']->id], $lines));

                $entry = $this->createEntry($type, $values, $user, [
                    'store_id' => $store->id,
                    'vendor_ledger_id' => $vendorId,
                    // M19-09: the order to a shop this Stock in came against.
                    'purchase_order_id' => $type === StockEntry::RECEIVE ? $purchaseOrderId : null,
                    'bill_no' => $type === StockEntry::RECEIVE ? $this->blank($values['bill_no'] ?? null) : null,
                    'bill_date' => $type === StockEntry::RECEIVE ? ($values['bill_date'] ?? null) : null,
                    'total_amount' => $total,
                    'account_company_id' => $companyId,
                    ...$stored,
                ]);

                foreach ($lines as $i => $line) {
                    $row = $this->createLine($entry, $line, $i);
                    $this->putIn($balances[$this->key($store->id, $line['variant']->id)], $line['base_qty'], $line['value']);
                    $this->move($entry, $row, $store->id, $line['variant']->id, $line['base_qty'], $line['unit_cost'], $line['value']);
                }

                $this->saveBalances($balances, $entry->entry_date);

                return $entry;
            });
        } catch (Throwable $e) {
            $this->attachments->forget($stored['attachment_disk'] ?? null, $stored['attachment_path'] ?? null);

            throw $e;
        }

        if ($type === StockEntry::RECEIVE) {
            event(StockReceived::fromEntry($entry));
        }

        return $entry;
    }

    private function mayEnter(User $user): void
    {
        if (! $user->can('inventory.entry')) {
            throw new DomainRefusal(__('Entering stock needs the “Stock in / Stock out” permission.'));
        }
    }

    private function mayApprove(User $user): void
    {
        if (! $user->can('inventory.approve')) {
            throw new DomainRefusal(__('This needs the “Pass or refuse store entries” permission.'));
        }
    }

    /**
     * Back from staff or a department: the open loans of one holder.
     *
     * @param  array<string, mixed>  $values
     */
    private function returnLoans(array $values, Store $store, User $user): StockEntry
    {
        $entry = DB::transaction(function () use ($values, $store, $user) {
            $ids = collect($values['lines'])->pluck('stock_loan_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            $loans = StockLoan::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()
                ->with(['variant' => fn ($q) => $q->with(['item' => fn ($i) => $i->withTrashed()->with('unit')])])
                ->get()->keyBy('id');

            $holder = null;
            $first = null;
            $want = [];
            $lines = [];
            foreach (array_values($values['lines']) as $i => $typed) {
                $loan = $loans[(int) $typed['stock_loan_id']] ?? null;

                if ($loan === null || $loan->status !== StockLoan::OPEN) {
                    throw DomainRefusal::forField("lines.{$i}.stock_loan_id", __('This has already come back, or is not out.'));
                }

                $from = $loan->staff_id !== null ? StockEntry::FROM_STAFF : StockEntry::FROM_DEPARTMENT;
                if ($from !== $values['return_from']) {
                    throw DomainRefusal::forField("lines.{$i}.stock_loan_id", $from === StockEntry::FROM_STAFF
                        ? __('This was given to a member of staff. Choose “From staff”.')
                        : __('This was given to a department. Choose “From a department”.'));
                }

                $who = $from.':'.($loan->staff_id ?? $loan->department_id);
                $holder ??= $who;
                $first ??= $loan;
                if ($holder !== $who) {
                    throw DomainRefusal::forField("lines.{$i}.stock_loan_id", __('One return is from one person or one department. Enter the others separately.'));
                }

                $line = $this->plainLine($loan->variant, $typed['qty'], $i, $typed['notes'] ?? null);
                $want[$loan->id] = bcadd($want[$loan->id] ?? '0', $line['base_qty'], 3);
                if (bccomp($want[$loan->id], $loan->outstanding(), 3) > 0) {
                    throw DomainRefusal::forField("lines.{$i}.qty", __('Only :n :unit of “:item” are still out with them.', [
                        'n' => $this->trimQty($loan->outstanding()), 'unit' => $line['unit']->code, 'item' => $loan->variant->label(),
                    ]));
                }

                $line['loan_id'] = $loan->id;
                $line['unit_cost'] = (string) $loan->unit_cost;
                $line['value'] = $this->round(bcmul($line['base_qty'], (string) $loan->unit_cost, 8), 2);
                $line['rate'] = $this->ratePerTyped($line['value'], $line['qty']);
                $line['amount'] = $line['value'];
                $lines[] = $line;
            }

            $balances = $this->lock(array_map(fn ($l) => [$store->id, $l['variant']->id], $lines));

            $total = '0.00';
            foreach ($lines as $line) {
                $this->putIn($balances[$this->key($store->id, $line['variant']->id)], $line['base_qty'], $line['value']);
                $total = bcadd($total, $line['value'], 2);
            }

            $entry = $this->createEntry(StockEntry::RETURN, $values, $user, [
                'store_id' => $store->id,
                'return_from' => $values['return_from'],
                'staff_id' => $first?->staff_id,
                'department_id' => $first?->department_id,
                'total_amount' => $total,
            ]);

            foreach ($lines as $i => $line) {
                $row = $this->createLine($entry, $line, $i, ['stock_loan_id' => $line['loan_id']]);
                $this->move($entry, $row, $store->id, $line['variant']->id, $line['base_qty'], $line['unit_cost'], $line['value']);
            }

            $this->saveBalances($balances, $entry->entry_date);

            foreach ($want as $loanId => $qty) {
                $loan = $loans[$loanId];
                $loan->qty_returned = bcadd((string) $loan->qty_returned, $qty, 3);
                if (bccomp((string) $loan->qty_returned, (string) $loan->qty_out, 3) >= 0) {
                    $loan->status = StockLoan::CLOSED;
                    $loan->closed_at = now();
                }
                $loan->save();
            }

            return $entry;
        });

        event(StockReturned::fromEntry($entry));

        return $entry;
    }

    /**
     * Back from a student: money back, or a size exchange.
     *
     * @param  array<string, mixed>  $values
     */
    private function returnFromStudent(array $values, Store $store, User $user): StockEntry
    {
        $student = $this->student((int) $values['student_id']);
        $refundModeId = $this->blank($values['refund_mode_code'] ?? null) !== null
            ? $this->paymentMode((string) $values['refund_mode_code'], 'refund_mode_code')
            : null;

        [$return, $exchange] = DB::transaction(function () use ($values, $store, $student, $refundModeId, $user) {
            $ids = collect($values['lines'])->pluck('return_of_line_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            // The sale lines are the lock against two returns of the same thing at once.
            $originals = StockEntryLine::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()
                ->with(['entry', 'variant' => fn ($q) => $q->with(['item' => fn ($i) => $i->withTrashed()->with('unit')])])
                ->get()->keyBy('id');
            $returned = $this->returnedSoFar($ids);

            $back = [];
            $out = [];
            $want = [];
            $refund = false;
            foreach (array_values($values['lines']) as $i => $typed) {
                $orig = $originals[(int) $typed['return_of_line_id']] ?? null;
                $sale = $orig?->entry;

                if ($orig === null || $sale === null || $sale->type !== StockEntry::SALE || $sale->status !== StockEntry::POSTED || (int) $sale->student_id !== (int) $student->id) {
                    throw DomainRefusal::forField("lines.{$i}.return_of_line_id", __('Choose what is coming back from what this student was given.'));
                }

                $line = $this->plainLine($orig->variant, $typed['qty'], $i, $typed['notes'] ?? null);
                $want[$orig->id] = bcadd($want[$orig->id] ?? '0', $line['base_qty'], 3);
                $left = bcsub((string) $orig->base_qty, $returned[$orig->id] ?? '0', 3);
                if (bccomp($want[$orig->id], $left, 3) > 0) {
                    throw DomainRefusal::forField("lines.{$i}.qty", __('Only :n :unit of “:item” from :number can come back.', [
                        'n' => $this->trimQty($left), 'unit' => $line['unit']->code, 'item' => $orig->variant->label(), 'number' => $sale->number,
                    ]));
                }

                $line['orig_id'] = $orig->id;
                $line['unit_cost'] = $this->lineUnitCost($orig->id);
                $line['value'] = $this->round(bcmul($line['base_qty'], $line['unit_cost'], 8), 2);
                $soldAt = $this->round(bcdiv((string) $orig->rate, (string) $orig->factor, 8), 2);

                $exchangeId = (int) ($typed['exchange_variant_id'] ?? 0);
                if ($exchangeId > 0) {
                    $new = ItemVariant::query()->with('item.unit')->whereKey($exchangeId)->where('is_active', true)->first();

                    if ($new === null || $new->item === null || ! $new->item->is_active) {
                        throw DomainRefusal::forField("lines.{$i}.exchange_variant_id", __('Choose the new size from the list.'));
                    }
                    if ((int) $new->item_id !== (int) $orig->variant->item_id) {
                        throw DomainRefusal::forField("lines.{$i}.exchange_variant_id", __('Exchange it for another size of “:item” only. For something else, take it back and sell the new thing.', ['item' => $orig->variant->item->name]));
                    }
                    if (in_array($sale->payment, [StockEntry::PAY_NOW, StockEntry::PAY_FEE_DUES], true)) {
                        $price = $this->saleRate($new);
                        if ($price === null || bccomp($price, $soldAt, 2) !== 0) {
                            throw DomainRefusal::forField("lines.{$i}.exchange_variant_id", __('“:new” sells at :price but this was sold at :sold. Take it back and sell the new size instead.', [
                                'new' => $new->label(), 'price' => $price === null ? __('no price') : '₹'.$price, 'sold' => '₹'.$soldAt,
                            ]));
                        }
                    }

                    $line['rate'] = '0.00';
                    $line['amount'] = '0.00';
                    $out[] = [
                        'index' => $i,
                        'variant' => $new,
                        'unit' => $new->item->unit,
                        'qty' => $line['base_qty'],
                        'factor' => '1.000',
                        'base_qty' => $line['base_qty'],
                        'notes' => null,
                        'rate' => '0.00',
                        'amount' => '0.00',
                    ];
                } else {
                    if ($sale->payment !== StockEntry::PAY_NOW) {
                        throw DomainRefusal::forField("lines.{$i}.return_of_line_id", $sale->payment === StockEntry::PAY_FEE_DUES
                            ? __('This was added to the fees, so no money is handed back here. Exchange the size, or correct :number.', ['number' => $sale->number])
                            : __('This was paid through the fees, so no money is handed back here. Exchange the size instead.'));
                    }

                    $line['rate'] = $soldAt;
                    $line['amount'] = $this->round(bcmul($line['base_qty'], $soldAt, 6), 2);
                    $refund = true;
                }

                $back[] = $line;
            }

            if ($refund && $refundModeId === null) {
                throw DomainRefusal::forField('refund_mode_code', __('Choose how the money was handed back - cash, UPI...'));
            }

            $pairs = [];
            foreach ([...$back, ...$out] as $l) {
                $pairs[] = [$store->id, $l['variant']->id];
            }
            $balances = $this->lock($pairs);

            $refundTotal = '0.00';
            $cost = '0.00';
            foreach ($back as $line) {
                $this->putIn($balances[$this->key($store->id, $line['variant']->id)], $line['base_qty'], $line['value']);
                $refundTotal = bcadd($refundTotal, $line['amount'], 2);
                $cost = bcadd($cost, $line['value'], 2);
            }

            $outCost = '0.00';
            foreach ($out as $j => $line) {
                $key = $this->key($store->id, $line['variant']->id);
                $line['value'] = $this->takeOut($balances[$key], $line, $line['index'], $store);
                $line['unit_cost'] = (string) $balances[$key]->avg_cost;
                $out[$j] = $line;
                $outCost = bcadd($outCost, $line['value'], 2);
            }

            $return = $this->createEntry(StockEntry::RETURN, $values, $user, [
                'store_id' => $store->id,
                'student_id' => $student->id,
                'return_from' => StockEntry::FROM_STUDENT,
                'payment' => $refund ? StockEntry::PAY_REFUND : null,
                'payment_mode_id' => $refund ? $refundModeId : null,
                'payment_ref' => $refund ? $this->blank($values['payment_ref'] ?? null) : null,
                'total_amount' => $refundTotal,
                'cost_amount' => $cost,
            ]);

            foreach ($back as $i => $line) {
                $row = $this->createLine($return, $line, $i, ['return_of_line_id' => $line['orig_id']]);
                $this->move($return, $row, $store->id, $line['variant']->id, $line['base_qty'], $line['unit_cost'], $line['value']);
            }

            $exchange = null;
            if ($out !== []) {
                $exchange = $this->createEntry(StockEntry::SALE, [
                    'entry_date' => $values['entry_date'],
                    'notes' => __('Size exchange for :number', ['number' => $return->number]),
                ], $user, [
                    'store_id' => $store->id,
                    'student_id' => $student->id,
                    'payment' => StockEntry::PAY_EXCHANGE,
                    'linked_entry_id' => $return->id,
                    'total_amount' => '0.00',
                    'cost_amount' => $outCost,
                ]);

                foreach ($out as $j => $line) {
                    $row = $this->createLine($exchange, $line, $j);
                    $this->move($exchange, $row, $store->id, $line['variant']->id, '-'.$line['base_qty'], $line['unit_cost'], '-'.$line['value']);
                }
            }

            $this->saveBalances($balances, $return->entry_date);

            return [$return, $exchange];
        });

        event(StockReturned::fromEntry($return));
        if ($exchange !== null) {
            event(StockSold::fromEntry($exchange));
        }

        return $return;
    }

    /**
     * Back to a vendor: stock out at average cost.
     *
     * @param  array<string, mixed>  $values
     */
    private function returnToVendor(array $values, Store $store, User $user): StockEntry
    {
        // scope-exempt: a vendor of any accounts company of this school; the return posts in the vendor's company (StoreCompanies).
        $vendorId = Ledger::query()->withoutGlobalScope('company')->where('kind', Ledger::PARTY)->whereKey((int) $values['vendor_ledger_id'])->value('id')
            ?? throw DomainRefusal::forField('vendor_ledger_id', __('Choose the shop from the list.'));
        $lines = $this->resolveLines($values['lines']);

        $entry = DB::transaction(function () use ($values, $store, $vendorId, $lines, $user) {
            $balances = $this->lock(array_map(fn ($l) => [$store->id, $l['variant']->id], $lines));

            $total = '0.00';
            foreach ($lines as $i => $line) {
                $key = $this->key($store->id, $line['variant']->id);
                $line['value'] = $this->takeOut($balances[$key], $line, $i, $store);
                $line['unit_cost'] = $balances[$key]->avg_cost;
                $line['rate'] = $this->ratePerTyped($line['value'], $line['qty']);
                $line['amount'] = $line['value'];
                $lines[$i] = $line;
                $total = bcadd($total, $line['value'], 2);
            }

            $entry = $this->createEntry(StockEntry::RETURN, $values, $user, [
                'store_id' => $store->id,
                'return_from' => StockEntry::FROM_VENDOR,
                'vendor_ledger_id' => $vendorId,
                'bill_no' => $this->blank($values['bill_no'] ?? null),
                'total_amount' => $total,
            ]);

            foreach ($lines as $i => $line) {
                $row = $this->createLine($entry, $line, $i);
                $this->move($entry, $row, $store->id, $line['variant']->id, '-'.$line['base_qty'], (string) $line['unit_cost'], '-'.$line['value']);
            }

            $this->saveBalances($balances, $entry->entry_date);

            return $entry;
        });

        event(StockReturned::fromEntry($entry));

        return $entry;
    }

    /**
     * What correcting an entry must undo besides its stock, checked and done
     * inside reverse()'s transaction, before any balance row is locked:
     *
     *   issue    its loans are cancelled - refused once any came back
     *   return   its loans are opened again; refused while the size exchange
     *            made with it stands (correct that first)
     *   sale     refused while something was returned against it; to fee
     *            dues: the fee line is withdrawn (refused once paid);
     *            handover: the "Dena baaki" rows are owed again
     */
    private function undoAround(StockEntry $original, string $reason): void
    {
        if ($original->type === StockEntry::ISSUE) {
            $loans = StockLoan::query()->where('stock_entry_id', $original->id)->orderBy('id')->lockForUpdate()->get();

            if ($loans->contains(fn (StockLoan $l) => bccomp((string) $l->qty_returned, '0', 3) > 0 || $l->status === StockLoan::LOST)) {
                throw new DomainRefusal(__('Some of :number has come back already, or was marked lost. Correct that return first.', ['number' => $original->number]));
            }

            foreach ($loans as $loan) {
                $loan->update(['status' => StockLoan::CANCELLED, 'closed_at' => now(), 'closed_note' => mb_substr($reason, 0, 300)]);
            }

            return;
        }

        if ($original->type === StockEntry::RETURN) {
            $exchange = StockEntry::query()->where('linked_entry_id', $original->id)->where('status', StockEntry::POSTED)->value('number');
            if ($exchange !== null) {
                throw new DomainRefusal(__('The size exchange :exchange was made with :number. Correct the exchange first.', ['exchange' => $exchange, 'number' => $original->number]));
            }

            $rows = StockEntryLine::query()->where('stock_entry_id', $original->id)->whereNotNull('stock_loan_id')->get();
            $loans = StockLoan::query()->whereIn('id', $rows->pluck('stock_loan_id')->unique()->sort()->values())->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            foreach ($rows as $row) {
                $loan = $loans[$row->stock_loan_id];
                $loan->qty_returned = bcsub((string) $loan->qty_returned, (string) $row->base_qty, 3);
                $loan->status = StockLoan::OPEN;
                $loan->closed_at = null;
                $loan->closed_note = null;
                $loan->save();
            }

            return;
        }

        if ($original->type !== StockEntry::SALE) {
            return;
        }

        $lineIds = StockEntryLine::query()->where('stock_entry_id', $original->id)->orderBy('id')->lockForUpdate()->pluck('id')->all();
        $returnedOn = StockEntryLine::query()
            ->join('stock_entries', 'stock_entries.id', '=', 'stock_entry_lines.stock_entry_id')
            ->whereIn('stock_entry_lines.return_of_line_id', $lineIds)
            ->where('stock_entries.type', StockEntry::RETURN)
            ->where('stock_entries.status', StockEntry::POSTED)
            ->value('stock_entries.number');

        if ($returnedOn !== null) {
            throw new DomainRefusal(__('Some of :number came back on :return. Correct the return first.', ['number' => $original->number, 'return' => $returnedOn]));
        }

        if ($original->payment === StockEntry::PAY_FEE_DUES && $original->fee_demand_id !== null) {
            // Through the Fees module's own door; refused once paid there.
            $this->fees->withdraw((int) $original->fee_demand_id, mb_substr(__('Store sale :number corrected: :reason', ['number' => $original->number, 'reason' => $reason]), 0, 200));
        }

        if ($original->payment === StockEntry::PAY_FEES_PAID) {
            $rows = StockEntryLine::query()->where('stock_entry_id', $original->id)->whereNotNull('stock_handover_due_id')->get();
            $dues = StockHandoverDue::query()->whereIn('id', $rows->pluck('stock_handover_due_id')->unique()->sort()->values())->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            foreach ($rows as $row) {
                $due = $dues[$row->stock_handover_due_id];
                $due->qty_given = bcsub((string) $due->qty_given, (string) $row->base_qty, 3);
                if ($due->status === StockHandoverDue::CLOSED) {
                    $due->status = StockHandoverDue::OPEN;
                }
                $due->save();
            }
        }
    }

    private function student(int $id): Student
    {
        return Student::query()->whereKey($id)->first()
            ?? throw DomainRefusal::forField('student_id', __('Choose the student from the list.'));
    }

    private function paymentMode(?string $code, string $field): int
    {
        return $this->lookups->find('payment_mode', $code)
            ?? throw DomainRefusal::forField($field, __('Choose how the money was paid from the list.'));
    }

    /**
     * A line in the item's own unit for a size already chosen elsewhere (a
     * loan, a sale line, a count) - removed sizes allowed, since what comes
     * back may have been taken off the list since.
     *
     * @return array{variant: ItemVariant, unit: Unit, qty: string, factor: string, base_qty: string, notes: ?string}
     */
    private function plainLine(ItemVariant $variant, mixed $qty, int $index, mixed $notes): array
    {
        $unit = $variant->item->unit;
        $qty = $this->round((string) $qty, 3);

        if (! $unit->allows_fraction && bccomp($qty, $this->round($qty, 0), 3) !== 0) {
            throw DomainRefusal::forField("lines.{$index}.qty", __(':unit are counted whole. Enter a whole number.', ['unit' => $unit->code]));
        }

        return ['variant' => $variant, 'unit' => $unit, 'qty' => $qty, 'factor' => '1.000', 'base_qty' => $qty, 'notes' => $this->blank($notes)];
    }

    /**
     * What the parent reads on the fee statement: "Store sale SALE/2026-27/0001:
     * School shirt · 28 x 2, Tie x 1".
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private function feeReason(StockEntry $entry, array $lines): string
    {
        $parts = array_map(fn ($l) => $l['variant']->label().' × '.$this->trimQty($l['qty']), $lines);

        return mb_substr(__('Store sale :number: :items', ['number' => $entry->number, 'items' => implode(', ', $parts)]), 0, 200);
    }

    /**
     * How much has come back on posted returns, per sale line.
     *
     * @param  list<int>  $lineIds
     * @return array<int, string>
     */
    private function returnedSoFar(array $lineIds): array
    {
        if ($lineIds === []) {
            return [];
        }

        return StockEntryLine::query()
            ->join('stock_entries', 'stock_entries.id', '=', 'stock_entry_lines.stock_entry_id')
            ->whereIn('stock_entry_lines.return_of_line_id', $lineIds)
            ->where('stock_entries.type', StockEntry::RETURN)
            ->where('stock_entries.status', StockEntry::POSTED)
            ->groupBy('stock_entry_lines.return_of_line_id')
            ->selectRaw('stock_entry_lines.return_of_line_id AS line_id, SUM(stock_entry_lines.base_qty) AS qty')
            ->pluck('qty', 'line_id')
            ->mapWithKeys(fn ($q, $id) => [(int) $id => bcadd((string) $q, '0', 3)])
            ->all();
    }

    /** The cost per unit a line's stock moved at. */
    private function lineUnitCost(int $lineId): string
    {
        return (string) (StockMovement::query()->where('stock_entry_line_id', $lineId)->orderBy('id')->value('unit_cost') ?? '0');
    }

    /** A cost for stock found where the store has none to average: the last cost, else the purchase rate. */
    private function fallbackCost(int $storeId, ItemVariant $variant): string
    {
        $last = StockMovement::query()->where('store_id', $storeId)->where('item_variant_id', $variant->id)->orderByDesc('id')->value('unit_cost');

        if ($last !== null && bccomp((string) $last, '0', 4) > 0) {
            return (string) $last;
        }

        return bcadd((string) ($variant->item->purchase_rate ?? '0'), '0', 4);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function validate(string $type, array $data): array
    {
        $rules = self::rules($type);
        unset($rules['attachment']);

        return Validator::make($data, $rules, self::messages(), [
            'store_id' => __('store'),
            'to_store_id' => __('store'),
            'entry_date' => __('date'),
            'lines.*.qty' => __('quantity'),
            'lines.*.rate' => __('rate'),
        ])->validate();
    }

    private function activeStore(int $id, string $field): Store
    {
        return Store::query()->whereKey($id)->where('is_active', true)->first()
            ?? throw DomainRefusal::forField($field, __('Choose the store from the list.'));
    }

    /**
     * Each line's size, unit and quantity in the item's own unit.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array{variant: ItemVariant, unit: Unit, qty: string, factor: string, base_qty: string, notes: ?string}>
     */
    private function resolveLines(array $lines): array
    {
        $variants = ItemVariant::query()->with('item.unit')->whereIn('id', array_map(fn ($l) => (int) $l['item_variant_id'], $lines))
            ->get()->keyBy('id');
        $units = Unit::query()->whereIn('id', array_filter(array_map(fn ($l) => (int) ($l['unit_id'] ?? 0), $lines)))->get()->keyBy('id');

        $resolved = [];
        foreach (array_values($lines) as $i => $line) {
            $variant = $variants[(int) $line['item_variant_id']] ?? null;

            if ($variant === null || ! $variant->is_active || $variant->item === null || ! $variant->item->is_active) {
                throw DomainRefusal::forField("lines.{$i}.item_variant_id", __('Choose the item from the list.'));
            }

            $itemUnit = $variant->item->unit;
            $unit = ($line['unit_id'] ?? null) ? ($units[(int) $line['unit_id']] ?? null) : $itemUnit;

            if ($unit === null || ($unit->id !== $itemUnit->id && $unit->base_unit_id !== $itemUnit->id)) {
                throw DomainRefusal::forField("lines.{$i}.unit_id", __('“:item” is counted in :unit. Choose that, or a pack of it.', ['item' => $variant->label(), 'unit' => $itemUnit->code]));
            }

            $qty = $this->round((string) $line['qty'], 3);
            $factor = $unit->id === $itemUnit->id ? '1.000' : (string) $unit->factor;
            $baseQty = $this->round(bcmul($qty, $factor, 6), 3);

            if (! $itemUnit->allows_fraction && bccomp($baseQty, $this->round($baseQty, 0), 3) !== 0) {
                throw DomainRefusal::forField("lines.{$i}.qty", __(':unit are counted whole. Enter a whole number.', ['unit' => $itemUnit->code]));
            }

            $resolved[] = [
                'variant' => $variant,
                'unit' => $unit,
                'qty' => $qty,
                'factor' => $factor,
                'base_qty' => $baseQty,
                'notes' => $this->blank($line['notes'] ?? null),
            ];
        }

        return $resolved;
    }

    /**
     * Lock the balance rows of these (store, variant) pairs, making the
     * missing ones first. Always in the same order, so two entries never
     * wait on each other in a circle.
     *
     * @param  list<array{0: int, 1: int}>  $pairs
     * @return array<string, StockBalance> keyed "store:variant"
     */
    private function lock(array $pairs): array
    {
        $unique = collect($pairs)->unique(fn ($p) => $this->key($p[0], $p[1]))
            ->sortBy([[0, 'asc'], [1, 'asc']])->values();

        $schoolId = $this->context->schoolId();
        $now = now();
        StockBalance::query()->insertOrIgnore($unique->map(fn ($p) => [
            'school_id' => $schoolId, 'store_id' => $p[0], 'item_variant_id' => $p[1],
            'qty' => 0, 'avg_cost' => 0, 'value' => 0, 'created_at' => $now, 'updated_at' => $now,
        ])->all());

        $rows = [];
        foreach ($unique as [$store, $variant]) {
            $rows[$this->key($store, $variant)] = StockBalance::query()
                ->where('store_id', $store)->where('item_variant_id', $variant)
                ->lockForUpdate()->firstOrFail();
        }

        return $rows;
    }

    /** Add stock: the average moves to (old value + value) / (old qty + qty). */
    private function putIn(StockBalance $balance, string $qty, string $value): void
    {
        $newQty = bcadd((string) $balance->qty, $qty, 3);
        $newValue = bcadd((string) $balance->value, $value, 2);

        $balance->qty = $newQty;
        $balance->value = $newValue;
        if (bccomp($newQty, '0', 3) > 0) {
            $balance->avg_cost = $this->round(bcdiv($newValue, $newQty, 8), 4);
        }
    }

    /**
     * Take a line's stock out at average cost; refuses more than is there.
     * Returns the value taken.
     *
     * @param  array{variant: ItemVariant, unit: Unit, qty: string, base_qty: string}  $line
     */
    private function takeOut(StockBalance $balance, array $line, int $index, Store $store): string
    {
        $have = (string) $balance->qty;
        $want = $line['base_qty'];

        if (bccomp($have, $want, 3) < 0) {
            $unit = $line['variant']->item->unit->code;

            throw DomainRefusal::forField("lines.{$index}.qty", bccomp($have, '0', 3) === 0
                ? __('There is no :item in :store.', ['item' => $line['variant']->label(), 'store' => $store->name])
                : __('Only :have :unit of :item in :store.', ['have' => $this->trimQty($have), 'unit' => $unit, 'item' => $line['variant']->label(), 'store' => $store->name]));
        }

        // The last pieces take all the value left, so an empty store is worth ₹0.
        $value = bccomp($have, $want, 3) === 0
            ? (string) $balance->value
            : $this->min($this->round(bcmul($want, (string) $balance->avg_cost, 8), 2), (string) $balance->value);

        $balance->qty = bcsub($have, $want, 3);
        $balance->value = bcsub((string) $balance->value, $value, 2);

        return $value;
    }

    /** @param array<string, StockBalance> $balances */
    private function saveBalances(array $balances, Carbon $on): void
    {
        foreach ($balances as $balance) {
            if ($balance->isDirty()) {
                $balance->last_moved_on = $on;
                $balance->save();
            }
        }
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $columns
     */
    private function createEntry(string $type, array $values, User $user, array $columns, ?string $numberAs = null): StockEntry
    {
        $date = (string) $values['entry_date'];
        [, , $yearName] = FinancialYearService::bounds($date);
        $startYear = (int) substr($yearName, 0, 4);

        // A handover is a sale, numbered in a series of its own (HND/...).
        $series = $numberAs ?? $type;
        $settings = InventorySetting::current();
        $n = $this->numbers->next('INV-'.strtoupper($series), $startYear);

        // Multi-company (StoreCompanies): a student's entry posts in the
        // student's company, a vendor return in the vendor's; the rest in
        // the default company unless the form picked one.
        if (! array_key_exists('account_company_id', $columns)) {
            $columns['account_company_id'] = match (true) {
                ($columns['student_id'] ?? null) !== null => app(StoreCompanies::class)->forStudent((int) $columns['student_id']),
                ($columns['vendor_ledger_id'] ?? null) !== null => app(StoreCompanies::class)->ofLedger((int) $columns['vendor_ledger_id']),
                default => null,
            };
        }

        return StockEntry::query()->create([
            'type' => $type,
            'status' => StockEntry::POSTED,
            'number' => sprintf('%s/%s/%04d', $settings->prefixFor($series), $yearName, $n),
            'entry_date' => $date,
            'notes' => $this->blank($values['notes'] ?? null),
            'created_by' => $user->id,
            // At cost, unless the kind values it otherwise (a sale).
            'cost_amount' => $columns['total_amount'] ?? '0.00',
            ...$columns,
        ]);
    }

    /**
     * @param  array<string, mixed>  $line
     * @param  array<string, mixed>  $extra
     */
    private function createLine(StockEntry $entry, array $line, int $index, array $extra = []): StockEntryLine
    {
        return StockEntryLine::query()->create([
            'stock_entry_id' => $entry->id,
            'item_variant_id' => $line['variant']->id,
            'unit_id' => $line['unit']->id,
            'qty' => $line['qty'],
            'factor' => $line['factor'],
            'base_qty' => $line['base_qty'],
            'rate' => $line['rate'],
            'amount' => $line['amount'],
            // At cost: what the stock moved was worth (a sale's amount is its price).
            'cost_amount' => $line['value'] ?? $line['amount'],
            'notes' => $line['notes'],
            'sort_order' => $index,
            ...$extra,
        ]);
    }

    private function move(StockEntry $entry, StockEntryLine $line, int $storeId, int $variantId, string $qty, string $unitCost, string $value): void
    {
        StockMovement::query()->create([
            'store_id' => $storeId,
            'item_variant_id' => $variantId,
            'stock_entry_id' => $entry->id,
            'stock_entry_line_id' => $line->id,
            'moved_on' => $entry->entry_date,
            'qty' => $this->clean($qty, 3),
            'unit_cost' => $unitCost,
            'value' => $this->clean($value, 2),
        ]);
    }

    /** The cost per unit typed, for a line valued at average cost. */
    private function ratePerTyped(string $value, string $qty): string
    {
        return $this->round(bcdiv($value, $qty, 8), 2);
    }

    private function lastCost(int $storeId, int $variantId): string
    {
        return (string) (StockMovement::query()->withoutGlobalScopes() // scope-exempt: called from rebuildBalances for any school
            ->where('store_id', $storeId)->where('item_variant_id', $variantId)
            ->orderByDesc('id')->value('unit_cost') ?? '0');
    }

    private function key(int $store, int $variant): string
    {
        return $store.':'.$variant;
    }

    /** Half up, at the given scale. */
    private function round(string $n, int $scale): string
    {
        $half = '0.'.str_repeat('0', $scale).'5';

        return str_starts_with(trim($n), '-') ? bcsub($n, $half, $scale) : bcadd($n, $half, $scale);
    }

    private function neg(string $n): string
    {
        return bcmul($n, '-1', 4);
    }

    private function abs(string $n): string
    {
        return ltrim($n, '-');
    }

    private function min(string $a, string $b): string
    {
        return bccomp($a, $b, 4) <= 0 ? $a : $b;
    }

    /** "--5" never reaches the database; "-0.00" becomes "0.00". */
    private function clean(string $n, int $scale): string
    {
        $n = str_starts_with($n, '--') ? substr($n, 2) : $n;
        $n = bcadd($n, '0', $scale);

        return bccomp($n, '0', $scale) === 0 ? bcadd('0', '0', $scale) : $n;
    }

    /** 45.000 -> "45", 1.500 -> "1.5". */
    private function trimQty(string $qty): string
    {
        return str_contains($qty, '.') ? rtrim(rtrim($qty, '0'), '.') : $qty;
    }

    private function blank(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}

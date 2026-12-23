<?php

namespace App\Services\Inventory;

use App\Exceptions\DomainRefusal;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemKit;
use App\Models\Inventory\ItemKitLine;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\StockHandoverDue;
use App\Models\SchoolClass;
use App\Services\FeeOneOffChargeService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Kits and sets - "Class 5 uniform set" = shirt x 2 + pant x 2 + tie + belt
 * (inventory-module.md §2.6, M19-25). One source for the Kits setup screen,
 * the Sell and Handover screens and the API.
 *
 *   rules()                          the fields, for the form and the API's FormRequest
 *   saveKit(?ItemKit, $data)         add or edit; lines replaced as a whole
 *   removeKit(ItemKit)               soft delete (keys kept free); refused
 *                                    while a student is still owed it
 *   kits(?classId)                   active kits, the class's first, with lines
 *   kitLines(ItemKit)                the lines as the Sell form fills them in
 *   kitsForFeeHead(feeHeadId)        the kits a fee head pays for (§5.9)
 *   feeHeadOptions()                 the fee heads a kit may link to
 *
 * $data for saveKit: name, class_id?, fee_head_id?, is_active?, notes?,
 *   sort_order?, lines: [{item_id, qty}] - an item, not a size, qty in the
 *   item's own unit; one line per item.
 *
 * **Fee head link (§5.9):** `item_kits.fee_head_id`. One kit is paid
 * through one head; one head may pay for several kits - one per class
 * (Class 5 kit and Class 6 kit both on "Uniform + Books"). Which one a
 * student is owed is picked by the student's class this session, falling
 * back to a kit with no class; with no single answer nothing is owed and
 * it is logged (HandoverDueService). Only a head the school prices may be
 * linked - never a system head such as the store sale's own.
 *
 * Who may do this is the caller's question (`inventory.settings`).
 */
class InventoryKitService
{
    /** Most lines a kit takes. */
    private const MAX_LINES = 60;

    public function __construct(private readonly FeeOneOffChargeService $fees) {}

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'class_id' => ['nullable', 'integer'],
            'fee_head_id' => ['nullable', 'integer'],
            'is_active' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:300'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:65000'],
            'lines' => ['required', 'array', 'min:1', 'max:'.self::MAX_LINES],
            'lines.*.item_id' => ['required', 'integer'],
            'lines.*.qty' => ['required', 'numeric', 'gt:0', 'max:999999', 'decimal:0,3'],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'lines.required' => __('Add at least one item to the set.'),
            'lines.min' => __('Add at least one item to the set.'),
            'lines.*.item_id.required' => __('Choose the item.'),
            'lines.*.qty.required' => __('Enter how many.'),
            'lines.*.qty.gt' => __('Enter how many - more than zero.'),
        ];
    }

    /**
     * Add a kit (null) or change one. Its lines are replaced by those given.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws DomainRefusal
     */
    public function saveKit(?ItemKit $kit, array $data): ItemKit
    {
        $values = Validator::make($data, self::rules(), self::messages())->validate();
        $values['name'] = trim(preg_replace('/\s+/', ' ', (string) $values['name']) ?? '');

        if (($values['class_id'] ?? null) !== null && ! SchoolClass::query()->whereKey((int) $values['class_id'])->exists()) {
            throw DomainRefusal::forField('class_id', __('Choose the class from the list.'));
        }

        if (($values['fee_head_id'] ?? null) !== null && ! array_key_exists((int) $values['fee_head_id'], $this->fees->headOptions())) {
            throw DomainRefusal::forField('fee_head_id', __('Choose the fee head from the list.'));
        }

        $items = Item::query()->with('unit')->whereIn('id', array_map(fn ($l) => (int) $l['item_id'], $values['lines']))->get()->keyBy('id');
        $lines = [];
        foreach (array_values($values['lines']) as $i => $line) {
            $item = $items[(int) $line['item_id']] ?? null;

            if ($item === null || ! $item->is_active) {
                throw DomainRefusal::forField("lines.{$i}.item_id", __('Choose the item from the list.'));
            }
            if (isset($lines[$item->id])) {
                throw DomainRefusal::forField("lines.{$i}.item_id", __('“:item” is in the set twice. Put the total on one line.', ['item' => $item->name]));
            }

            $qty = bcadd((string) $line['qty'], '0', 3);
            if (! $item->unit->allows_fraction && bccomp($qty, bcadd($qty, '0', 0), 3) !== 0) {
                throw DomainRefusal::forField("lines.{$i}.qty", __(':unit are counted whole. Enter a whole number.', ['unit' => $item->unit->code]));
            }

            $lines[$item->id] = ['item_id' => $item->id, 'qty' => $qty, 'sort_order' => ($i + 1) * 10];
        }

        try {
            return DB::transaction(function () use ($kit, $values, $lines) {
                $kit ??= new ItemKit(['created_by' => auth()->id()]);
                $kit->fill([
                    'name' => $values['name'],
                    'class_id' => $values['class_id'] ?? null,
                    'fee_head_id' => $values['fee_head_id'] ?? null,
                    'is_active' => (bool) ($values['is_active'] ?? true),
                    'notes' => trim((string) ($values['notes'] ?? '')) === '' ? null : trim((string) $values['notes']),
                    'sort_order' => (int) ($values['sort_order'] ?? 0),
                    'updated_by' => auth()->id(),
                ])->save();

                ItemKitLine::query()->where('item_kit_id', $kit->id)->delete();
                foreach ($lines as $line) {
                    ItemKitLine::query()->create(['item_kit_id' => $kit->id, ...$line]);
                }

                return $kit->load('lines.item.unit');
            });
        } catch (UniqueConstraintViolationException) {
            throw DomainRefusal::forField('name', __('There is already a set called “:name”.', ['name' => $values['name']]));
        }
    }

    /**
     * Remove (soft delete, the name freed for a new kit). Refused while a
     * student is still owed it - cancel or hand those over first.
     *
     * @throws DomainRefusal
     */
    public function removeKit(ItemKit $kit): void
    {
        $owed = StockHandoverDue::query()->where('item_kit_id', $kit->id)->where('status', StockHandoverDue::OPEN)->count();

        if ($owed > 0) {
            throw new DomainRefusal(trans_choice('{1}One student is still owed “:name”. Hand it over or cancel it first.|[2,*]:count students are still owed “:name”. Hand it over or cancel it first.', $owed, ['name' => $kit->name, 'count' => $owed]));
        }

        $kit->delete();
    }

    /**
     * The active kits, those for the class given first, then by order and
     * name - for the Sell screen's "Choose a kit" and the Kits list.
     *
     * @return Collection<int, ItemKit>
     */
    public function kits(?int $classId = null, bool $activeOnly = true): Collection
    {
        return ItemKit::query()
            ->when($activeOnly, fn ($q) => $q->where('is_active', true))
            ->with(['lines.item.unit', 'schoolClass:id,code,name'])
            ->when($classId !== null, fn ($q) => $q->orderByRaw('class_id = ? DESC', [$classId]))
            ->orderBy('sort_order')->orderBy('name')
            ->get();
    }

    /**
     * A kit's lines the way the Sell form fills them in: each item with its
     * sizes to choose from (just the default when it has none) and its sale
     * rate. Removed or switched-off items are left out, with `skipped`
     * naming them so the screen can say so.
     *
     * @return array{lines: list<array{item_id: int, name: string, unit_id: int, unit: string, qty: string, sale_rate: ?string, variants: list<array{id: int, size: string, sale_rate: ?string}>, default_variant_id: ?int}>, skipped: list<string>}
     */
    public function kitLines(ItemKit $kit): array
    {
        $lines = [];
        $skipped = [];

        foreach (ItemKitLine::query()->where('item_kit_id', $kit->id)->orderBy('sort_order')->orderBy('id')->with(['item.unit'])->get() as $line) {
            $item = $line->item;
            $variants = ItemVariant::query()->where('item_id', $item->id)->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get();

            if ($item->trashed() || ! $item->is_active || $variants->isEmpty()) {
                $skipped[] = $item->name;

                continue;
            }

            $lines[] = [
                'item_id' => (int) $item->id,
                'name' => $item->name,
                'unit_id' => (int) $item->unit_id,
                'unit' => (string) $item->unit->code,
                'qty' => (string) $line->qty,
                'sale_rate' => $item->sale_rate !== null ? (string) $item->sale_rate : null,
                'variants' => $variants->map(fn (ItemVariant $v) => [
                    'id' => (int) $v->id,
                    'size' => $v->size,
                    'sale_rate' => (string) ($v->sale_rate ?? $item->sale_rate ?? '') ?: null,
                ])->values()->all(),
                // An item with one size needs no choosing.
                'default_variant_id' => $variants->count() === 1 ? (int) $variants->first()->id : null,
            ];
        }

        return ['lines' => $lines, 'skipped' => $skipped];
    }

    /**
     * The active kits a fee head pays for (§5.9).
     *
     * @return Collection<int, ItemKit>
     */
    public function kitsForFeeHead(int $feeHeadId): Collection
    {
        return ItemKit::query()->where('fee_head_id', $feeHeadId)->where('is_active', true)->with('lines')->orderBy('id')->get();
    }

    /**
     * The fee heads a kit may be linked to, id => name.
     *
     * @return array<int, string>
     */
    public function feeHeadOptions(): array
    {
        return $this->fees->headOptions();
    }
}

<?php

namespace App\Services\Inventory;

use App\Exceptions\DomainRefusal;
use App\Models\Inventory\InventorySetting;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemCategory;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\StockBalance;
use App\Models\Inventory\StockEntryLine;
use App\Models\Inventory\Store;
use App\Models\Inventory\Unit;
use App\Models\Staff;
use App\Services\Accounts\VendorService;
use App\Support\Context\SchoolContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Inventory's masters (M19-01, M19-18, M19-20): categories, units, stores,
 * items with their sizes, and the school's settings - one source for the
 * Setup screen, the line editor's "+ New item", the Excel import and the API.
 *
 * Every item keeps at least one variant: an item without sizes has its
 * default (size ''), an item with sizes has one per size and no default.
 * Stock is counted per variant (StockService).
 *
 * Remove is a soft delete everywhere (SoftDeletesKeepingKeys), refused while
 * the thing still holds stock.
 */
class InventoryMasterService
{
    /** Starting rows a school gets the first time inventory opens (plan §4). */
    private const STARTER_UNITS = [
        // code, name, base code, factor, fraction
        ['pcs', 'Pieces', null, '1', false],
        ['box', 'Box of 10', 'pcs', '10', false],
        ['dozen', 'Dozen', 'pcs', '12', false],
        ['packet', 'Packet', null, '1', false],
        ['set', 'Set', null, '1', false],
        ['kg', 'Kilogram', null, '1', true],
        ['litre', 'Litre', null, '1', true],
        ['ream', 'Ream', null, '1', false],
    ];

    private const STARTER_CATEGORIES = ['Stationery', 'Uniform', 'Books', 'Lab', 'Sports', 'Cleaning', 'Electrical'];

    public function __construct(private readonly SchoolContext $context) {}

    // ------------------------------------------------------------ starter

    /**
     * The settings row, the starter units and categories, and a "Main store"
     * - each only if the school has none of that kind yet. Safe to call on
     * every visit; the Setup and Stock pages call it in mount().
     */
    public function ensureStarter(): InventorySetting
    {
        return DB::transaction(function () {
            $settings = InventorySetting::current();

            if (! Unit::query()->withTrashed()->exists()) {
                $made = [];
                foreach (self::STARTER_UNITS as $i => [$code, $name, $base, $factor, $fraction]) {
                    $made[$code] = Unit::query()->create([
                        'code' => $code, 'name' => $name,
                        'base_unit_id' => $base !== null ? $made[$base]->id : null,
                        'factor' => $factor, 'allows_fraction' => $fraction, 'sort_order' => ($i + 1) * 10,
                    ]);
                }
            }

            if (! ItemCategory::query()->withTrashed()->exists()) {
                foreach (self::STARTER_CATEGORIES as $i => $name) {
                    ItemCategory::query()->create(['name' => $name, 'sort_order' => ($i + 1) * 10]);
                }
            }

            if (! Store::query()->withTrashed()->exists()) {
                $store = Store::query()->create(['name' => 'Main store', 'sort_order' => 10]);
                $settings->update(['default_store_id' => $store->id]);
            }

            return $settings;
        });
    }

    // ------------------------------------------------------------ settings

    /** @return array<string, list<mixed>> */
    public static function settingsRules(): array
    {
        $prefix = ['required', 'string', 'max:10', 'regex:/^[A-Za-z0-9-]+$/'];

        return [
            'writeoff_approval_limit' => ['required', 'numeric', 'min:0', 'max:9999999999', 'decimal:0,2'],
            'sells_to_students' => ['boolean'],
            'allow_sale_to_fee_dues' => ['boolean'],
            'sells_uniforms' => ['boolean'],
            'multiple_stores' => ['boolean'],
            'staff_requests' => ['boolean'],
            'handover_needs_full_payment' => ['boolean'],
            'default_store_id' => ['nullable', 'integer'],
            'receive_prefix' => $prefix,
            'issue_prefix' => $prefix,
            'transfer_prefix' => $prefix,
            'opening_prefix' => $prefix,
            'reversal_prefix' => $prefix,
            // The second part's kinds (M19-11, M19-27, M19-12, M19-34): kept
            // as they are when a form leaves them out.
            'sale_prefix' => ['sometimes', ...$prefix],
            'return_prefix' => ['sometimes', ...$prefix],
            'writeoff_prefix' => ['sometimes', ...$prefix],
            'adjustment_prefix' => ['sometimes', ...$prefix],
            'handover_prefix' => ['sometimes', ...$prefix],
            // Orders to a shop (M19-09) and "Ask for items" (M19-31).
            'order_prefix' => ['sometimes', ...$prefix],
            'request_prefix' => ['sometimes', ...$prefix],
            'order_approval_limit' => ['sometimes', 'required', 'numeric', 'min:0', 'max:9999999999', 'decimal:0,2'],
        ];
    }

    /**
     * Change the settings. Applies to the next entry; numbers already given
     * stay as they are.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveSettings(array $data): InventorySetting
    {
        $values = Validator::make($data, self::settingsRules())->validate();

        if (($values['default_store_id'] ?? null) !== null) {
            $this->store((int) $values['default_store_id'], 'default_store_id');
        }

        foreach (InventorySetting::PREFIX_COLUMNS as $key) {
            if (array_key_exists($key, $values)) {
                $values[$key] = strtoupper(trim((string) $values[$key]));
            }
        }

        $settings = InventorySetting::current();

        // Every prefix as it will be after saving - those left out keep theirs.
        $prefixes = array_map(fn ($k) => $values[$k] ?? strtoupper((string) $settings->getAttribute($k)), InventorySetting::PREFIX_COLUMNS);
        if (count(array_unique($prefixes)) !== count($prefixes)) {
            throw DomainRefusal::forField('receive_prefix', __('Each kind of entry needs its own starting letters, or two entries would get the same number.'));
        }

        $settings->fill([...$values, 'updated_by' => auth()->id()])->save();

        return $settings;
    }

    // ------------------------------------------------------------ categories

    /** @return array<string, list<mixed>> */
    public static function categoryRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'ledger_id' => ['nullable', 'integer'],
            'is_active' => ['boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:65000'],
        ];
    }

    /** @param array<string, mixed> $data */
    public function saveCategory(?ItemCategory $category, array $data): ItemCategory
    {
        $values = Validator::make($data, self::categoryRules())->validate();
        $values['name'] = trim((string) $values['name']);
        $values['sort_order'] ??= 0;

        return $this->unique('name', __('There is already a category called “:name”.', ['name' => $values['name']]), function () use ($category, $values) {
            $category ??= new ItemCategory(['created_by' => auth()->id()]);
            $category->fill([...$values, 'updated_by' => auth()->id()])->save();

            return $category;
        });
    }

    public function removeCategory(ItemCategory $category): void
    {
        if ($category->items()->exists()) {
            throw new DomainRefusal(__('Items are still in “:name”. Move them to another category first.', ['name' => $category->name]));
        }

        $category->delete();
    }

    // ------------------------------------------------------------ units

    /** @return array<string, list<mixed>> */
    public static function unitRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:60'],
            'code' => ['required', 'string', 'max:12'],
            'base_unit_id' => ['nullable', 'integer'],
            'factor' => ['nullable', 'numeric', 'gt:0', 'max:99999', 'decimal:0,3'],
            'allows_fraction' => ['boolean'],
            'is_active' => ['boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:65000'],
        ];
    }

    /**
     * A base unit ("pcs"), or a pack of one ("Box" = 10 pcs). One level: a
     * pack's base must itself be a base unit. A unit already used on an
     * entry keeps its size - changing it would rewrite what old lines mean.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveUnit(?Unit $unit, array $data): Unit
    {
        $values = Validator::make($data, self::unitRules(), [], ['base_unit_id' => __('counted in')])->validate();
        $values['name'] = trim((string) $values['name']);
        $values['code'] = trim((string) $values['code']);
        $values['sort_order'] ??= 0;

        $baseId = ($values['base_unit_id'] ?? null) !== null ? (int) $values['base_unit_id'] : null;

        if ($baseId !== null) {
            $base = Unit::query()->whereKey($baseId)->first()
                ?? throw DomainRefusal::forField('base_unit_id', __('Choose the unit it is counted in from the list.'));

            if (! $base->isBase() || ($unit !== null && $base->id === $unit->id)) {
                throw DomainRefusal::forField('base_unit_id', __('A pack is counted in a plain unit, such as pcs - not in another pack.'));
            }

            if ($unit !== null && $unit->packs()->exists()) {
                throw DomainRefusal::forField('base_unit_id', __('Other units are counted in “:code”, so it must stay a plain unit.', ['code' => $unit->code]));
            }

            $values['factor'] = (string) ($values['factor'] ?? '1');
        } else {
            $values['factor'] = '1';
        }
        $values['base_unit_id'] = $baseId;

        if ($unit !== null && StockEntryLine::query()->where('unit_id', $unit->id)->exists()
            && (bccomp((string) $unit->factor, (string) $values['factor'], 3) !== 0 || $unit->base_unit_id !== $baseId)) {
            throw DomainRefusal::forField('factor', __('“:code” is already used on stock entries, so its size cannot change. Add a new unit instead.', ['code' => $unit->code]));
        }

        if ($unit !== null && $unit->base_unit_id === null && $baseId !== null && Item::query()->where('unit_id', $unit->id)->exists()) {
            throw DomainRefusal::forField('base_unit_id', __('Items are counted in “:code”, so it must stay a plain unit.', ['code' => $unit->code]));
        }

        return $this->unique('code', __('There is already a unit “:code”.', ['code' => $values['code']]), function () use ($unit, $values) {
            $unit ??= new Unit(['created_by' => auth()->id()]);
            $unit->fill([...$values, 'updated_by' => auth()->id()])->save();

            return $unit;
        });
    }

    public function removeUnit(Unit $unit): void
    {
        if (Item::query()->where('unit_id', $unit->id)->exists()) {
            throw new DomainRefusal(__('Items are counted in “:code”. Change their unit first.', ['code' => $unit->code]));
        }

        if ($unit->packs()->exists()) {
            throw new DomainRefusal(__('Other units are counted in “:code”. Remove them first.', ['code' => $unit->code]));
        }

        $unit->delete();
    }

    /**
     * The units a line of this item can be typed in: its own unit and every
     * pack of it ("pcs", "Box (10 pcs)").
     *
     * @return Collection<int, Unit>
     */
    public function unitsFor(Item $item): Collection
    {
        return Unit::query()
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereKey($item->unit_id)->orWhere('base_unit_id', $item->unit_id))
            ->with('baseUnit')
            ->ordered()
            ->get();
    }

    // ------------------------------------------------------------ stores

    /** @return array<string, list<mixed>> */
    public static function storeRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'incharge_staff_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:300'],
            'is_active' => ['boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:65000'],
        ];
    }

    /** @param array<string, mixed> $data */
    public function saveStore(?Store $store, array $data): Store
    {
        $values = Validator::make($data, [
            ...self::storeRules(),
            'incharge_staff_id' => ['nullable', 'integer', Rule::exists('staff', 'id')->where('school_id', $this->context->schoolId())],
        ], [], ['incharge_staff_id' => __('in charge')])->validate();
        $values['name'] = trim((string) $values['name']);
        $values['sort_order'] ??= 0;

        if ($store === null && ! InventorySetting::current()->multiple_stores && Store::query()->exists()) {
            throw DomainRefusal::forField('name', __('This school keeps one store. Switch on “Several stores” in store settings to add another.'));
        }

        return $this->unique('name', __('There is already a store called “:name”.', ['name' => $values['name']]), function () use ($store, $values) {
            $store ??= new Store(['created_by' => auth()->id()]);
            $store->fill([...$values, 'updated_by' => auth()->id()])->save();

            return $store;
        });
    }

    public function removeStore(Store $store): void
    {
        if (StockBalance::query()->where('store_id', $store->id)->where('qty', '>', 0)->exists()) {
            throw new DomainRefusal(__('“:name” still holds stock. Move it to another store first.', ['name' => $store->name]));
        }

        DB::transaction(function () use ($store) {
            $settings = InventorySetting::current();
            if ($settings->default_store_id === $store->id) {
                $settings->update(['default_store_id' => null]);
            }

            $store->delete();
        });
    }

    // ------------------------------------------------------------ items

    /** @return array<string, list<mixed>> */
    public static function itemRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'code' => ['nullable', 'string', 'max:30'],
            'category_id' => ['nullable', 'integer'],
            'unit_id' => ['required', 'integer'],
            'purchase_rate' => ['nullable', 'numeric', 'min:0', 'max:9999999999', 'decimal:0,2'],
            'sale_rate' => ['nullable', 'numeric', 'min:0', 'max:9999999999', 'decimal:0,2'],
            'reorder_level' => ['nullable', 'numeric', 'min:0', 'max:999999999', 'decimal:0,3'],
            'is_returnable' => ['boolean'],
            'is_active' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:300'],
            // The sizes, as typed: ['28', '30', '32']. Empty: no sizes.
            'sizes' => ['nullable', 'array', 'max:60'],
            'sizes.*' => ['nullable', 'string', 'max:40'],
        ];
    }

    /**
     * Add or change an item with its sizes. A size taken off the list is
     * removed (soft) - refused while it holds stock. An item whose sizes all
     * go keeps (or gets back) its default variant.
     *
     * @param  array<string, mixed>  $data  the fields of itemRules()
     */
    public function saveItem(?Item $item, array $data): Item
    {
        $values = Validator::make($data, self::itemRules(), [
            'unit_id.required' => __('Choose the unit it is counted in.'),
        ], ['unit_id' => __('unit'), 'category_id' => __('category')])->validate();

        $sizes = collect($values['sizes'] ?? [])
            ->map(fn ($s) => trim((string) $s))
            ->filter(fn ($s) => $s !== '')
            ->unique(fn ($s) => mb_strtolower($s))
            ->values()->all();
        unset($values['sizes']);

        $values = array_map(fn ($v) => is_string($v) && trim($v) === '' ? null : (is_string($v) ? trim($v) : $v), $values);

        $unit = Unit::query()->whereKey((int) $values['unit_id'])->first()
            ?? throw DomainRefusal::forField('unit_id', __('Choose the unit from the list.'));
        if (! $unit->isBase()) {
            throw DomainRefusal::forField('unit_id', __('Count the item in a plain unit, such as pcs. Boxes can still be typed on Stock in.'));
        }

        if (($values['category_id'] ?? null) !== null && ! ItemCategory::query()->whereKey((int) $values['category_id'])->exists()) {
            throw DomainRefusal::forField('category_id', __('Choose the category from the list.'));
        }

        if ($item !== null && $item->unit_id !== $unit->id && StockEntryLine::query()->whereIn('item_variant_id', $item->variants()->withTrashed()->select('id'))->exists()) {
            throw DomainRefusal::forField('unit_id', __('This item already has stock entries in “:code”, so its unit cannot change.', ['code' => $item->unit->code]));
        }

        return $this->unique('name', __('There is already an item called “:name”, or with that code.', ['name' => $values['name']]), function () use ($item, $values, $sizes) {
            $item ??= new Item(['created_by' => auth()->id()]);
            $item->fill([...$values, 'updated_by' => auth()->id()])->save();

            $this->syncSizes($item, $sizes);

            return $item;
        });
    }

    /**
     * "+ New item" from the line editor: just a name, a unit and a rate
     * (plan §2.3). The rate is the purchase rate.
     */
    public function quickAddItem(string $name, int $unitId, mixed $rate = null): Item
    {
        return $this->saveItem(null, [
            'name' => $name,
            'unit_id' => $unitId,
            'purchase_rate' => $rate === '' ? null : $rate,
        ]);
    }

    public function removeItem(Item $item): void
    {
        $held = StockBalance::query()->whereIn('item_variant_id', $item->variants()->select('id'))->where('qty', '>', 0)->exists();

        if ($held) {
            throw new DomainRefusal(__('“:name” is still in stock. Give it out or mark it damaged or lost first.', ['name' => $item->name]));
        }

        DB::transaction(function () use ($item) {
            $item->variants()->get()->each->delete();
            $item->delete();
        });
    }

    /** The default variant of an item with no sizes; null for a sized item. */
    public function defaultVariant(Item $item): ?ItemVariant
    {
        return ItemVariant::query()->where('item_id', $item->id)->where('is_default', true)->first();
    }

    /** @param list<string> $sizes */
    private function syncSizes(Item $item, array $sizes): void
    {
        $current = ItemVariant::query()->where('item_id', $item->id)->get();

        $keep = [];
        foreach ($sizes as $i => $size) {
            $found = $current->first(fn (ItemVariant $v) => ! $v->is_default && mb_strtolower($v->size) === mb_strtolower($size));

            if ($found === null) {
                // A removed size typed again comes back with its history.
                $old = ItemVariant::query()->onlyTrashed()->where('item_id', $item->id)->where('size', $size)->latest('id')->first();
                $found = $old !== null && $old->restoreOrRefuse() ? $old : ItemVariant::query()->create(['item_id' => $item->id, 'size' => $size]);
            }

            $found->update(['size' => $size, 'sort_order' => ($i + 1) * 10, 'is_active' => true]);
            $keep[] = $found->id;
        }

        $default = $current->firstWhere('is_default', true);

        if ($sizes === []) {
            // No sizes: the default variant carries the stock.
            if ($default === null) {
                $old = ItemVariant::query()->onlyTrashed()->where('item_id', $item->id)->where('is_default', true)->latest('id')->first();
                $default = $old !== null && $old->restoreOrRefuse()
                    ? $old
                    : ItemVariant::query()->create(['item_id' => $item->id, 'size' => '', 'is_default' => true]);
            }
            $keep[] = $default->id;
        }

        foreach ($current as $variant) {
            if (in_array($variant->id, $keep, true)) {
                continue;
            }

            if (StockBalance::query()->where('item_variant_id', $variant->id)->where('qty', '>', 0)->exists()) {
                $label = $variant->is_default ? __('without a size') : __('size :size', ['size' => $variant->size]);

                throw DomainRefusal::forField('sizes', __('“:name” :label is still in stock, so it cannot be taken off.', ['name' => $item->name, 'label' => $label]));
            }

            $variant->delete();
        }
    }

    // ------------------------------------------------------------ options

    /** @return array<int, string> the active stores, id => name, for a dropdown */
    public function storeOptions(): array
    {
        return Store::query()->where('is_active', true)->ordered()->pluck('name', 'id')->all();
    }

    /**
     * The Accounts vendors stock can be bought from, id => name. Vendors are
     * Accounts' own (party ledgers under Vendors) - inventory keeps no list.
     *
     * @return array<int, string>
     */
    public function vendorOptions(): array
    {
        return app(VendorService::class)->vendors()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all();
    }

    /** @return array<int, string> serving staff, id => name, for "given to" */
    public function staffOptions(): array
    {
        return Staff::query()->active()->orderBy('first_name')->orderBy('last_name')->get()
            ->mapWithKeys(fn (Staff $s) => [(int) $s->id => $s->fullName()])->all();
    }

    /** @return array<int, string> the categories, id => name */
    public function categoryOptions(): array
    {
        return ItemCategory::query()->where('is_active', true)->ordered()->pluck('name', 'id')->all();
    }

    // ------------------------------------------------------------ helpers

    /** A store of this school, or a refusal on the field. */
    public function store(int $id, string $field = 'store_id'): Store
    {
        return Store::query()->whereKey($id)->where('is_active', true)->first()
            ?? throw DomainRefusal::forField($field, __('Choose the store from the list.'));
    }

    /**
     * Run a write, turning the unique key's violation into a sentence.
     *
     * @template T
     *
     * @param  callable(): T  $write
     * @return T
     */
    private function unique(string $field, string $message, callable $write): mixed
    {
        try {
            return DB::transaction($write);
        } catch (UniqueConstraintViolationException) {
            throw DomainRefusal::forField($field, $message);
        }
    }
}

<?php

namespace App\Livewire\Inventory;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Concerns\PicksRowsPerPage;
use App\Models\Inventory\InventorySetting;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemCategory;
use App\Models\Inventory\ItemKit;
use App\Models\Inventory\StockBalance;
use App\Models\Inventory\Store;
use App\Models\Inventory\Unit;
use App\Models\SchoolClass;
use App\Models\Staff;
use App\Services\FeeOneOffChargeService;
use App\Services\Inventory\InventoryKitService;
use App\Services\Inventory\InventoryMasterService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Inventory setup (inventory-module.md §4, M19-19): the items with their
 * sizes, the categories, the units, the stores - and the school's inventory
 * settings.
 *
 * Who: the store keeper adds items without help (plan §3), so the page and
 * its four master tabs need inventory.entry; the Settings tab, and saving
 * it, need inventory.settings.
 *
 * The Sets tab (M19-25, §2.6, §5.9): "Class 5 uniform set" = shirt x 2 +
 * tie + belt, optionally for one class, optionally paid through a fee head
 * (paying that fee puts the student on "Still to give"). Everyone with the
 * page sees the sets; adding, changing and removing one needs
 * inventory.settings, since a set can be tied to a fee. Its writes are
 * InventoryKitService's.
 *
 * Thin (ADR-002): every write and every rule is InventoryMasterService's.
 * Each form opens in a drawer over its list; Remove is a soft delete, a red
 * button of its own in the drawer, behind the app's confirm.
 */
class Setup extends Component
{
    use InteractsWithToasts, PicksRowsPerPage, WithPagination;

    public const TABS = ['items', 'categories', 'units', 'stores', 'kits', 'settings'];

    private const MASTERS = ['item', 'category', 'unit', 'store'];

    #[Url(except: 'items')]
    public string $tab = 'items';

    #[Url(except: '')]
    public string $search = '';

    /** Category filter on the items list: an id, or '' for all. */
    #[Url(as: 'category', except: '')]
    public string $categoryFilter = '';

    /** The open drawer: item, category, unit, store, kit, settings. Null = closed. */
    public ?string $drawer = null;

    public ?int $editingId = null;

    /** @var array<string, mixed> */
    public array $itemForm = [];

    /** @var list<string> the item's sizes, as chips */
    public array $sizes = [];

    public string $newSize = '';

    /** @var list<string> sizes of the open item that hold stock, lower case */
    public array $stockedSizes = [];

    /** @var array<string, mixed> */
    public array $categoryForm = [];

    /** @var array<string, mixed> */
    public array $unitForm = [];

    /** @var array<string, mixed> */
    public array $storeForm = [];

    /** @var array<string, mixed> */
    public array $settingsForm = [];

    /** @var array<string, mixed> the set's own fields: name, class_id, fee_head_id, is_active, notes */
    public array $kitForm = [];

    /** @var list<array{item_id: int, name: string, unit: string, qty: string}> the set's items */
    public array $kitLines = [];

    /** The set drawer's "Add an item" box. */
    public string $kitItemSearch = '';

    public bool $confirmingRemove = false;

    public function mount(InventoryMasterService $masters): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);

        $masters->ensureStarter();

        if (! in_array($this->tab, self::TABS, true) || ($this->tab === 'settings' && ! Gate::allows('inventory.settings'))) {
            $this->tab = 'items';
        }
    }

    public function showTab(string $tab): void
    {
        if (! in_array($tab, self::TABS, true)) {
            return;
        }

        if ($tab === 'settings' && $this->denies('inventory.settings')) {
            return;
        }

        $this->closeDrawer();
        $this->tab = $tab;
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedCategoryFilter(): void
    {
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->categoryFilter = '';
        $this->resetPage();
    }

    public function closeDrawer(): void
    {
        $this->drawer = null;
        $this->editingId = null;
        $this->confirmingRemove = false;
        $this->newSize = '';
        $this->kitItemSearch = '';
        $this->resetValidation();
    }

    // ------------------------------------------------------------ items

    public function addItem(): void
    {
        $this->closeDrawer();
        $this->itemForm = $this->blankItem();
        $this->sizes = [];
        $this->stockedSizes = [];
        $this->drawer = 'item';
    }

    public function editItem(int $id): void
    {
        $item = Item::query()->with('variants')->findOrFail($id);

        $this->closeDrawer();
        $this->editingId = $item->id;
        $this->itemForm = [
            'name' => $item->name,
            'code' => (string) $item->code,
            'category_id' => $item->category_id !== null ? (string) $item->category_id : '',
            'unit_id' => (string) $item->unit_id,
            'purchase_rate' => $this->plain($item->purchase_rate),
            'sale_rate' => $this->plain($item->sale_rate),
            'reorder_level' => $this->plain($item->reorder_level),
            'is_returnable' => $item->is_returnable,
            'is_active' => $item->is_active,
            'notes' => (string) $item->notes,
        ];
        $this->sizes = $item->variants->where('is_default', false)->pluck('size')->map(fn ($s) => (string) $s)->values()->all();
        $this->stockedSizes = StockBalance::query()
            ->whereIn('item_variant_id', $item->variants->where('is_default', false)->pluck('id'))
            ->where('qty', '>', 0)
            ->with('variant')
            ->get()
            ->map(fn (StockBalance $b) => mb_strtolower((string) $b->variant->size))
            ->unique()->values()->all();
        $this->drawer = 'item';
    }

    /** Add what is typed as sizes: "28" or "26, 28, 30". */
    public function addSize(): void
    {
        $typed = collect(preg_split('/[,\n]+/', $this->newSize) ?: [])
            ->map(fn ($s) => trim((string) $s))
            ->filter(fn ($s) => $s !== '');

        $known = array_map('mb_strtolower', $this->sizes);

        foreach ($typed as $size) {
            if (mb_strlen($size) > 40) {
                $this->addError('newSize', __('A size can be up to 40 letters long.'));

                return;
            }

            if (! in_array(mb_strtolower($size), $known, true)) {
                $this->sizes[] = $size;
                $known[] = mb_strtolower($size);
            }
        }

        $this->newSize = '';
        $this->resetValidation(['newSize', 'sizes']);
    }

    public function removeSize(int $index): void
    {
        $size = $this->sizes[$index] ?? null;

        if ($size === null) {
            return;
        }

        if (in_array(mb_strtolower($size), $this->stockedSizes, true)) {
            $this->addError('sizes', __('Size :size is still in stock, so it cannot be taken off. Give it out or mark it damaged or lost first.', ['size' => $size]));

            return;
        }

        unset($this->sizes[$index]);
        $this->sizes = array_values($this->sizes);
        $this->resetValidation('sizes');
    }

    #[Can('inventory.entry')]
    public function saveItem(InventoryMasterService $masters): void
    {
        // A size typed but not yet added with the button is still meant.
        if (trim($this->newSize) !== '') {
            $this->addSize();
        }

        $this->validateAgainst('itemForm', InventoryMasterService::itemRules(), ['sizes', 'sizes.*'], [
            'itemForm.unit_id.required' => __('Choose the unit it is counted in.'),
        ], ['itemForm.unit_id' => __('unit'), 'itemForm.category_id' => __('category')]);

        $item = $this->editingId !== null ? Item::query()->findOrFail($this->editingId) : null;

        try {
            $saved = $masters->saveItem($item, [...$this->itemForm, 'sizes' => $this->sizes]);
        } catch (DomainRefusal $refusal) {
            $this->refused($refusal, 'itemForm', ['sizes']);

            return;
        }

        $this->closeDrawer();
        $this->toast($item === null ? __('“:name” added.', ['name' => $saved->name]) : __('“:name” saved.', ['name' => $saved->name]));
    }

    // ------------------------------------------------------------ categories

    public function addCategory(): void
    {
        $this->closeDrawer();
        $this->categoryForm = ['name' => '', 'is_active' => true];
        $this->drawer = 'category';
    }

    public function editCategory(int $id): void
    {
        $category = ItemCategory::query()->findOrFail($id);

        $this->closeDrawer();
        $this->editingId = $category->id;
        $this->categoryForm = ['name' => $category->name, 'is_active' => $category->is_active, 'sort_order' => $category->sort_order];
        $this->drawer = 'category';
    }

    #[Can('inventory.entry')]
    public function saveCategory(InventoryMasterService $masters): void
    {
        $this->validateAgainst('categoryForm', InventoryMasterService::categoryRules());

        $category = $this->editingId !== null ? ItemCategory::query()->findOrFail($this->editingId) : null;

        try {
            $saved = $masters->saveCategory($category, $this->categoryForm);
        } catch (DomainRefusal $refusal) {
            $this->refused($refusal, 'categoryForm');

            return;
        }

        $this->closeDrawer();
        $this->toast(__('Category “:name” saved.', ['name' => $saved->name]));
    }

    // ------------------------------------------------------------ units

    public function addUnit(): void
    {
        $this->closeDrawer();
        $this->unitForm = ['name' => '', 'code' => '', 'base_unit_id' => '', 'factor' => '', 'allows_fraction' => false, 'is_active' => true];
        $this->drawer = 'unit';
    }

    public function editUnit(int $id): void
    {
        $unit = Unit::query()->findOrFail($id);

        $this->closeDrawer();
        $this->editingId = $unit->id;
        $this->unitForm = [
            'name' => $unit->name,
            'code' => $unit->code,
            'base_unit_id' => $unit->base_unit_id !== null ? (string) $unit->base_unit_id : '',
            'factor' => $unit->isBase() ? '' : $this->plain($unit->factor),
            'allows_fraction' => $unit->allows_fraction,
            'is_active' => $unit->is_active,
            'sort_order' => $unit->sort_order,
        ];
        $this->drawer = 'unit';
    }

    #[Can('inventory.entry')]
    public function saveUnit(InventoryMasterService $masters): void
    {
        $data = $this->unitForm;
        $data['base_unit_id'] = ($data['base_unit_id'] ?? '') === '' ? null : $data['base_unit_id'];
        $data['factor'] = $data['base_unit_id'] === null || ($data['factor'] ?? '') === '' ? null : $data['factor'];

        if ($data['base_unit_id'] !== null && $data['factor'] === null) {
            $this->addError('unitForm.factor', __('Say how many it holds, such as 10.'));

            return;
        }

        $this->validateAgainst('unitForm', InventoryMasterService::unitRules(), [], [], ['unitForm.base_unit_id' => __('counted in')], $data);

        $unit = $this->editingId !== null ? Unit::query()->findOrFail($this->editingId) : null;

        try {
            $saved = $masters->saveUnit($unit, $data);
        } catch (DomainRefusal $refusal) {
            $this->refused($refusal, 'unitForm');

            return;
        }

        $this->closeDrawer();
        $this->toast(__('Unit “:code” saved.', ['code' => $saved->code]));
    }

    // ------------------------------------------------------------ stores

    public function addStore(): void
    {
        $this->closeDrawer();
        $this->storeForm = ['name' => '', 'incharge_staff_id' => '', 'notes' => '', 'is_active' => true];
        $this->drawer = 'store';
    }

    public function editStore(int $id): void
    {
        $store = Store::query()->findOrFail($id);

        $this->closeDrawer();
        $this->editingId = $store->id;
        $this->storeForm = [
            'name' => $store->name,
            'incharge_staff_id' => $store->incharge_staff_id !== null ? (string) $store->incharge_staff_id : '',
            'notes' => (string) $store->notes,
            'is_active' => $store->is_active,
            'sort_order' => $store->sort_order,
        ];
        $this->drawer = 'store';
    }

    #[Can('inventory.entry')]
    public function saveStore(InventoryMasterService $masters): void
    {
        $data = $this->storeForm;
        $data['incharge_staff_id'] = ($data['incharge_staff_id'] ?? '') === '' ? null : $data['incharge_staff_id'];
        $data['notes'] = trim((string) ($data['notes'] ?? '')) === '' ? null : $data['notes'];

        $this->validateAgainst('storeForm', InventoryMasterService::storeRules(), [], [], ['storeForm.incharge_staff_id' => __('in charge')], $data);

        $store = $this->editingId !== null ? Store::query()->findOrFail($this->editingId) : null;

        try {
            $saved = $masters->saveStore($store, $data);
        } catch (DomainRefusal $refusal) {
            $this->refused($refusal, 'storeForm');

            return;
        }

        $this->closeDrawer();
        $this->toast(__('Store “:name” saved.', ['name' => $saved->name]));
    }

    // ------------------------------------------------------------ sets (M19-25)

    public function addKit(): void
    {
        if ($this->denies('inventory.settings')) {
            return;
        }

        $this->closeDrawer();
        $this->kitForm = ['name' => '', 'class_id' => '', 'fee_head_id' => '', 'is_active' => true, 'notes' => ''];
        $this->kitLines = [];
        $this->drawer = 'kit';
    }

    public function editKit(int $id): void
    {
        if ($this->denies('inventory.settings')) {
            return;
        }

        $kit = ItemKit::query()->with('lines.item.unit')->findOrFail($id);

        $this->closeDrawer();
        $this->editingId = $kit->id;
        $this->kitForm = [
            'name' => $kit->name,
            'class_id' => $kit->class_id !== null ? (string) $kit->class_id : '',
            'fee_head_id' => $kit->fee_head_id !== null ? (string) $kit->fee_head_id : '',
            'is_active' => $kit->is_active,
            'notes' => (string) $kit->notes,
            'sort_order' => $kit->sort_order,
        ];
        $this->kitLines = $kit->lines->map(fn ($line) => [
            'item_id' => (int) $line->item_id,
            'name' => (string) $line->item->name.($line->item->trashed() ? ' ('.__('removed').')' : ''),
            'unit' => (string) $line->item->unit->code,
            'qty' => $this->plain($line->qty),
        ])->values()->all();
        $this->drawer = 'kit';
    }

    /**
     * Items whose name or code holds what was typed (two letters or more),
     * not already in the set.
     *
     * @return list<array{id: int, name: string, unit: string}>
     */
    public function kitItemMatches(): array
    {
        $term = trim($this->kitItemSearch);

        if (mb_strlen($term) < 2) {
            return [];
        }

        $taken = array_column($this->kitLines, 'item_id');

        return Item::query()->with('unit')->where('is_active', true)->search($term)
            ->whereNotIn('id', $taken ?: [0])
            ->orderBy('name')->limit(10)->get()
            ->map(fn (Item $item) => ['id' => (int) $item->id, 'name' => $item->name, 'unit' => (string) $item->unit->code])
            ->values()->all();
    }

    public function addKitItem(int $itemId): void
    {
        if (in_array($itemId, array_column($this->kitLines, 'item_id'), true)) {
            return;
        }

        $item = Item::query()->with('unit')->where('is_active', true)->find($itemId);
        if ($item === null) {
            $this->toastError(__('That item is no longer on the list.'));

            return;
        }

        $this->kitLines[] = ['item_id' => (int) $item->id, 'name' => $item->name, 'unit' => (string) $item->unit->code, 'qty' => '1'];
        $this->kitItemSearch = '';
        $this->resetValidation('kitLines');
        $this->dispatch('kit-line-added', index: count($this->kitLines) - 1);
    }

    public function removeKitItem(int $index): void
    {
        unset($this->kitLines[$index]);
        $this->kitLines = array_values($this->kitLines);
        $this->resetValidation();
    }

    #[Can('inventory.settings')]
    public function saveKit(InventoryKitService $kits): void
    {
        $data = [
            'name' => (string) ($this->kitForm['name'] ?? ''),
            'class_id' => ($this->kitForm['class_id'] ?? '') === '' ? null : (int) $this->kitForm['class_id'],
            'fee_head_id' => ($this->kitForm['fee_head_id'] ?? '') === '' ? null : (int) $this->kitForm['fee_head_id'],
            'is_active' => (bool) ($this->kitForm['is_active'] ?? true),
            'notes' => trim((string) ($this->kitForm['notes'] ?? '')) === '' ? null : (string) $this->kitForm['notes'],
            'sort_order' => $this->kitForm['sort_order'] ?? null,
            'lines' => array_map(fn (array $l) => ['item_id' => $l['item_id'], 'qty' => $l['qty']], $this->kitLines),
        ];

        $kit = $this->editingId !== null ? ItemKit::query()->findOrFail($this->editingId) : null;

        try {
            $saved = $kits->saveKit($kit, $data);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError($this->kitErrorKey($field), $messages[0]);
            }

            return;
        } catch (DomainRefusal $refusal) {
            $this->addError($this->kitErrorKey($refusal->field ?? 'name'), $refusal->getMessage());
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->closeDrawer();
        $this->toast(__('Set “:name” saved.', ['name' => $saved->name]));
    }

    /** lines.N.qty -> kitLines.N.qty; lines -> kitLines; name -> kitForm.name. */
    private function kitErrorKey(string $field): string
    {
        return str_starts_with($field, 'lines') ? 'kit'.ucfirst($field) : 'kitForm.'.$field;
    }

    // ------------------------------------------------------------ remove

    public function confirmRemove(): void
    {
        if ($this->editingId !== null && in_array($this->drawer, self::MASTERS, true)) {
            $this->confirmingRemove = true;
        }

        if ($this->editingId !== null && $this->drawer === 'kit' && Gate::allows('inventory.settings')) {
            $this->confirmingRemove = true;
        }
    }

    public function cancelRemove(): void
    {
        $this->confirmingRemove = false;
    }

    /** Remove the record open in the drawer - a soft delete, refused while it is still in use. */
    #[Can('inventory.entry')]
    public function remove(InventoryMasterService $masters): void
    {
        $this->confirmingRemove = false;

        $record = $this->editing();
        if ($record === null) {
            return;
        }

        if ($record instanceof ItemKit) {
            $this->removeKit($record);

            return;
        }

        try {
            match (true) {
                $record instanceof Item => $masters->removeItem($record),
                $record instanceof ItemCategory => $masters->removeCategory($record),
                $record instanceof Unit => $masters->removeUnit($record),
                $record instanceof Store => $masters->removeStore($record),
            };
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $name = $record instanceof Unit ? $record->code : $record->name;
        $this->closeDrawer();
        $this->toast(__('“:name” removed.', ['name' => $name]));
    }

    /** A set: soft delete, refused while a student is still owed it. Needs inventory.settings. */
    private function removeKit(ItemKit $kit): void
    {
        if ($this->denies('inventory.settings')) {
            return;
        }

        try {
            app(InventoryKitService::class)->removeKit($kit);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->closeDrawer();
        $this->toast(__('Set “:name” removed.', ['name' => $kit->name]));
    }

    // ------------------------------------------------------------ settings

    public function editSettings(): void
    {
        if ($this->denies('inventory.settings')) {
            return;
        }

        $settings = InventorySetting::current();

        $this->closeDrawer();
        $this->settingsForm = [
            'writeoff_approval_limit' => $this->plain($settings->writeoff_approval_limit),
            'order_approval_limit' => $this->plain($settings->order_approval_limit),
            ...$settings->only(['sells_to_students', 'allow_sale_to_fee_dues', 'sells_uniforms', 'multiple_stores', 'staff_requests', 'handover_needs_full_payment']),
            'default_store_id' => $settings->default_store_id !== null ? (string) $settings->default_store_id : '',
            ...$settings->only(InventorySetting::PREFIX_COLUMNS),
        ];
        $this->drawer = 'settings';
    }

    #[Can('inventory.settings')]
    public function saveSettings(InventoryMasterService $masters): void
    {
        $data = $this->settingsForm;
        $data['default_store_id'] = ($data['default_store_id'] ?? '') === '' ? null : $data['default_store_id'];
        foreach (['sells_to_students', 'allow_sale_to_fee_dues', 'sells_uniforms', 'multiple_stores', 'staff_requests', 'handover_needs_full_payment'] as $flag) {
            $data[$flag] = (bool) ($data[$flag] ?? false);
        }

        $this->validateAgainst('settingsForm', InventoryMasterService::settingsRules(), [], [], [], $data);

        try {
            $masters->saveSettings($data);
        } catch (DomainRefusal $refusal) {
            $this->refused($refusal, 'settingsForm');

            return;
        }

        $this->closeDrawer();
        $this->toast(__('Store settings saved. They apply from the next entry.'));
    }

    // ------------------------------------------------------------ render

    #[Layout('components.layouts.app')]
    public function render(InventoryMasterService $masters)
    {
        $canSettings = Gate::allows('inventory.settings');
        $tab = ! in_array($this->tab, self::TABS, true) || ($this->tab === 'settings' && ! $canSettings) ? 'items' : $this->tab;
        if (! in_array($this->drawer, [...self::MASTERS, 'kit', 'settings'], true) || (in_array($this->drawer, ['settings', 'kit'], true) && ! $canSettings)) {
            $this->drawer = null;
        }

        $data = [
            'tab' => $tab,
            'canSettings' => $canSettings,
            'categoryOptions' => $masters->categoryOptions(),
            'hasItems' => Item::query()->exists(),
            'editing' => $this->editing(),
        ];

        if ($tab === 'items') {
            $data['items'] = Item::query()
                ->with(['category', 'unit', 'variants' => fn ($q) => $q->where('is_default', false)])
                ->search($this->search)
                ->when($this->categoryFilter !== '', fn ($q) => $q->where('category_id', (int) $this->categoryFilter))
                ->orderBy('name')
                ->paginate($this->rowsPerPage());
        } elseif ($tab === 'categories') {
            $data['categories'] = ItemCategory::query()->withCount('items')->ordered()->get();
        } elseif ($tab === 'units') {
            $data['units'] = Unit::query()->with('baseUnit')->ordered()->get();
        } elseif ($tab === 'stores') {
            $data['stores'] = Store::query()->with('incharge')->ordered()->get();
        } elseif ($tab === 'kits') {
            $data['kits'] = app(InventoryKitService::class)->kits(null, false);
            $data['feeHeadNames'] = $this->feeHeadNames($data['kits']->pluck('fee_head_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all());
        }

        if ($tab === 'stores' || $tab === 'settings') {
            $data['settings'] = InventorySetting::current()->load('defaultStore');
        }

        if ($this->drawer === 'item') {
            $data['unitOptions'] = $this->baseUnitOptions(isset($this->itemForm['unit_id']) && $this->itemForm['unit_id'] !== '' ? (int) $this->itemForm['unit_id'] : null);
            $current = $this->itemForm['category_id'] ?? '';
            if ($current !== '' && ! isset($data['categoryOptions'][(int) $current])) {
                $data['categoryOptions'] += ItemCategory::query()->withTrashed()->whereKey((int) $current)->pluck('name', 'id')->all();
            }
        } elseif ($this->drawer === 'unit') {
            $data['baseOptions'] = collect($this->baseUnitOptions(null))->except($this->editingId ?? 0)->all();
            $data['baseCodes'] = Unit::query()->whereKey(array_keys($data['baseOptions']))->pluck('code', 'id')->all();
        } elseif ($this->drawer === 'store') {
            $staff = $masters->staffOptions();
            $current = $this->storeForm['incharge_staff_id'] ?? '';
            if ($current !== '' && ! isset($staff[(int) $current])) {
                // Somebody already in charge stays listed even if they have left.
                $person = Staff::query()->find((int) $current);
                if ($person !== null) {
                    $staff[(int) $person->id] = $person->fullName();
                }
            }
            $data['staffOptions'] = $staff;
        } elseif ($this->drawer === 'settings') {
            $data['storeOptions'] = $masters->storeOptions();
        } elseif ($this->drawer === 'kit') {
            $data['classOptions'] = SchoolClass::query()->where('is_active', true)->ordered()->pluck('name', 'id')->all();
            $data['feeHeadOptions'] = app(InventoryKitService::class)->feeHeadOptions();
            $current = (int) ($this->kitForm['fee_head_id'] ?? 0);
            if ($current !== 0 && ! isset($data['feeHeadOptions'][$current])) {
                // A head already linked stays listed even if it was switched off since.
                $data['feeHeadOptions'] += $this->feeHeadNames([$current]);
            }
            $data['kitMatches'] = $this->kitItemMatches();
        }

        return view('livewire.inventory.setup', $data);
    }

    // ------------------------------------------------------------ helpers

    /**
     * Fee head names by id, removed heads included - what the Sets list shows.
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private function feeHeadNames(array $ids): array
    {
        $fees = app(FeeOneOffChargeService::class);
        $names = [];
        foreach ($ids as $id) {
            $name = $fees->headName($id);
            if ($name !== null) {
                $names[$id] = $name;
            }
        }

        return $names;
    }

    /** The record open in the drawer, or null. */
    private function editing(): Item|ItemCategory|Unit|Store|ItemKit|null
    {
        if ($this->editingId === null) {
            return null;
        }

        return match ($this->drawer) {
            'item' => Item::query()->find($this->editingId),
            'category' => ItemCategory::query()->find($this->editingId),
            'unit' => Unit::query()->with('baseUnit')->find($this->editingId),
            'store' => Store::query()->find($this->editingId),
            'kit' => ItemKit::query()->find($this->editingId),
            default => null,
        };
    }

    /**
     * Plain units an item can be counted in, id => "pcs — Pieces"; the one
     * given stays even if switched off.
     *
     * @return array<int, string>
     */
    private function baseUnitOptions(?int $keep): array
    {
        return Unit::query()
            ->whereNull('base_unit_id')
            ->where(fn ($q) => $q->where('is_active', true)->when($keep !== null, fn ($q) => $q->orWhere('id', $keep)))
            ->ordered()
            ->get()
            ->mapWithKeys(fn (Unit $u) => [(int) $u->id => $u->code.' — '.$u->name])
            ->all();
    }

    /**
     * Validate a form against the service's own rules, its keys under the
     * form's property - one set of rules, two surfaces.
     *
     * @param  array<string, list<mixed>>  $rules
     * @param  list<string>  $unprefixed  rule keys that are properties of their own (sizes)
     * @param  array<string, string>  $messages
     * @param  array<string, string>  $attributes
     * @param  array<string, mixed>|null  $data  what to check, when it is not the property as typed
     */
    private function validateAgainst(string $form, array $rules, array $unprefixed = [], array $messages = [], array $attributes = [], ?array $data = null): void
    {
        $prefixed = [];
        foreach ($rules as $key => $rule) {
            $prefixed[in_array($key, $unprefixed, true) ? $key : $form.'.'.$key] = $rule;
        }

        if ($data === null) {
            $this->validate($prefixed, $messages, $attributes);

            return;
        }

        $values = [$form => $data];
        foreach ($unprefixed as $key) {
            if (! str_contains($key, '*')) {
                $values[$key] = $this->{$key};
            }
        }

        $validator = validator($values, $prefixed, $messages, $attributes);
        if ($validator->fails()) {
            $this->setErrorBag($validator->errors());

            throw new ValidationException($validator);
        }
    }

    /**
     * Put a refusal on its field and say it in a toast too.
     *
     * @param  list<string>  $ownFields  fields that are properties of their own
     */
    private function refused(DomainRefusal $refusal, string $form, array $ownFields = []): void
    {
        $field = $refusal->field ?? 'name';
        $this->addError(in_array($field, $ownFields, true) ? $field : $form.'.'.$field, $refusal->getMessage());
        $this->toastError($refusal->getMessage());
    }

    /** A decimal without its trailing zeros, '' for none: "10.000" -> "10". */
    private function plain(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        $text = (string) $value;

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }

    /** @return array<string, mixed> */
    private function blankItem(): array
    {
        return [
            'name' => '',
            'code' => '',
            'category_id' => $this->categoryFilter,
            'unit_id' => (string) (Unit::query()->whereNull('base_unit_id')->where('code', 'pcs')->value('id') ?? ''),
            'purchase_rate' => '',
            'sale_rate' => '',
            'reorder_level' => '',
            'is_returnable' => false,
            'is_active' => true,
            'notes' => '',
        ];
    }
}

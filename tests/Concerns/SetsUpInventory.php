<?php

namespace Tests\Concerns;

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeeHead;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\Store;
use App\Models\Inventory\Unit;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeLedgerService;
use App\Services\Inventory\InventoryMasterService;
use App\Services\Inventory\StockService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;

/**
 * A school ready for inventory tests. In a Pest file:
 *
 *     uses(Tests\Concerns\SetsUpInventory::class);
 *     beforeEach(fn () => $this->setUpInventory());
 *
 * Then $this->school, $this->admin (super admin, signed in), the starter
 * units, categories and Main store ($this->store), and:
 *
 *   $this->inventoryUser('store_keeper')       a login with that role
 *   $this->unit('pcs'), $this->unit('box')     a starter unit by code
 *   $this->item('Chalk', ['sizes' => [...]])   an item (default variant unless sizes)
 *   $this->variant($item, '28')                one size ('' for the default)
 *   $this->receive($variant, '10', '20')       Stock in to the Main store
 *   $this->issue($variant, '3')                Stock out from it, to Administration
 *   $this->inventoryStudent('V', 'Riya')       a student enrolled in V-A this session
 *   $this->inventoryFeeHead('Uniform + Books') a fee head the school prices
 *   $this->inventoryBill($student, $head, 2500)  a bill line on it, charged
 */
trait SetsUpInventory
{
    public School $school;

    public AcademicSession $session;

    public User $admin;

    public Store $store;

    protected function setUpInventory(): void
    {
        $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

        $this->session = AcademicSession::create([
            'school_id' => $this->school->id, 'name' => '2026-27',
            'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
        ]);

        app(SchoolContext::class)->forget();
        app(LookupCatalogue::class)->forget();
        app(RoleAbilities::class)->forget();

        $this->admin = $this->inventoryUser('super_admin');
        $this->actingAs($this->admin);

        app(InventoryMasterService::class)->ensureStarter();
        $this->store = Store::query()->where('name', 'Main store')->firstOrFail();
    }

    protected function inventoryUser(string $roleCode): User
    {
        return User::factory()->create(['role_id' => Role::query()->where('code', $roleCode)->value('id')]);
    }

    protected function unit(string $code): Unit
    {
        return Unit::query()->where('code', $code)->firstOrFail();
    }

    /** @param array<string, mixed> $attributes */
    protected function item(string $name, array $attributes = []): Item
    {
        return app(InventoryMasterService::class)->saveItem(null, ['name' => $name, 'unit_id' => $this->unit('pcs')->id, ...$attributes]);
    }

    protected function variant(Item $item, string $size = ''): ItemVariant
    {
        return ItemVariant::query()->where('item_id', $item->id)->where('size', $size)->firstOrFail();
    }

    /** @param array<string, mixed> $line */
    protected function receive(ItemVariant $variant, string $qty, string $rate, array $line = [], ?Store $store = null): StockEntry
    {
        return app(StockService::class)->receive([
            'entry_date' => now()->toDateString(),
            'store_id' => ($store ?? $this->store)->id,
            'lines' => [['item_variant_id' => $variant->id, 'qty' => $qty, 'rate' => $rate, ...$line]],
        ], $this->admin);
    }

    /** A student enrolled this session in the class (made the first time) and section A. */
    protected function inventoryStudent(string $classCode = 'V', string $firstName = 'Riya'): Student
    {
        $class = SchoolClass::query()->where('code', $classCode)->first()
            ?? SchoolClass::create(['school_id' => $this->school->id, 'code' => $classCode, 'name' => 'Class '.$classCode, 'sequence' => 50 + SchoolClass::query()->count()]);
        $section = Section::query()->where('name', 'A')->first() ?? Section::create(['school_id' => $this->school->id, 'name' => 'A']);

        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $firstName]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $class->id, 'section_id' => $section->id, 'status' => 'ACTIVE',
        ]);

        return $student;
    }

    /** A fee head the school prices, like "Uniform + Books". */
    protected function inventoryFeeHead(string $name): FeeHead
    {
        return FeeHead::create([
            'code' => FeeHead::codeFor($name),
            'name' => $name,
            'kind_id' => app(LookupCatalogue::class)->id('fee_head_kind', 'OTHER'),
            'applies_to_code' => app(LookupCatalogue::class)->firstMappedTo('fee_applies_to', FeeHead::FOR_EVERYONE),
            'is_refundable' => false,
            'charge_once' => true,
            'is_active' => true,
        ]);
    }

    /** Bill a student on a head: one line due today, with its charge. */
    protected function inventoryBill(Student $student, FeeHead $head, float $amount): FeeDemand
    {
        $demand = FeeDemand::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'fee_assignment_id' => null, 'fee_head_id' => $head->id, 'instalment_seq' => 1, 'fee_plan_instalment_id' => null,
            'due_date' => today()->toDateString(), 'grace_days' => 0, 'gross_amount' => $amount, 'status' => FeeDemand::OPEN,
        ]);
        app(FeeLedgerService::class)->charge($demand, $amount, today());

        return $demand;
    }

    protected function issue(ItemVariant $variant, string $qty, ?Store $store = null): StockEntry
    {
        return app(StockService::class)->issue([
            'entry_date' => now()->toDateString(),
            'store_id' => ($store ?? $this->store)->id,
            'department_code' => 'ADMIN',
            'lines' => [['item_variant_id' => $variant->id, 'qty' => $qty]],
        ], $this->admin);
    }
}

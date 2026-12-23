<?php

namespace Tests\Concerns;

use App\Models\AcademicSession;
use App\Models\Payroll\SalaryComponent;
use App\Models\Payroll\SalaryComponentSlab;
use App\Models\Payroll\StaffSalaryStructure;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;

/**
 * A school ready for payroll tests. In a Pest file:
 *
 *     uses(Tests\Concerns\SetsUpPayroll::class);
 *     beforeEach(fn () => $this->setUpPayroll());
 *
 * Then $this->school, $this->session, $this->admin (super admin, signed in),
 * and the default components of SalaryComponent::DEFAULTS, found by system
 * code or name with $this->payComponent('BASIC') / $this->payComponent('Conveyance allowance').
 *
 * $this->salaryFor($staff, ['BASIC' => '18000', 'DA' => '17'], [...attributes])
 * gives a staff member a structure version in one line.
 *
 * This writes the default components directly, not through
 * SalarySetupService::seedDefaults(), so payroll tests do not depend on the
 * setup screen's service.
 */
trait SetsUpPayroll
{
    protected School $school;

    protected AcademicSession $session;

    protected User $admin;

    /** @var array<string, SalaryComponent> by system code, and by name */
    protected array $components = [];

    protected function setUpPayroll(bool $withDefaults = true): void
    {
        $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

        $this->session = AcademicSession::create([
            'school_id' => $this->school->id, 'name' => '2026-27',
            'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
        ]);

        app(SchoolContext::class)->forget();
        app(LookupCatalogue::class)->forget();
        app(RoleAbilities::class)->forget();

        $this->admin = $this->payrollUser('super_admin');
        $this->actingAs($this->admin);

        if ($withDefaults) {
            $this->seedPayrollComponents();
        }
    }

    /** SalaryComponent::DEFAULTS, written as they are, with their bases. */
    protected function seedPayrollComponents(): void
    {
        $byCode = [];

        foreach (SalaryComponent::DEFAULTS as $row) {
            $bases = $row['bases'];
            unset($row['bases']);

            $component = SalaryComponent::create([...$row, 'school_id' => $this->school->id]);
            $this->components[$component->name] = $component;

            if ($component->system_code !== null) {
                $byCode[$component->system_code] = $component;
                $this->components[$component->system_code] = $component;
            }

            foreach ($bases as $code) {
                $component->bases()->attach($byCode[$code]->id, ['school_id' => $this->school->id]);
            }
        }
    }

    /** A default component by system code ('BASIC') or name. */
    protected function payComponent(string $codeOrName): SalaryComponent
    {
        return $this->components[$codeOrName] ?? throw new \InvalidArgumentException("No component [{$codeOrName}] in this test school.");
    }

    /**
     * A structure version for $staff.
     *
     * @param  array<string|int, string|int|null>  $values  system code, name or component id => value
     * @param  array<string, mixed>  $attributes
     */
    protected function salaryFor(Staff $staff, array $values, array $attributes = []): StaffSalaryStructure
    {
        $lines = [];

        foreach ($values as $key => $value) {
            $lines[is_int($key) ? $key : $this->payComponent($key)->id] = $value;
        }

        return StaffSalaryStructure::factory()
            ->withLines($lines)
            ->create(['staff_id' => $staff->id, 'school_id' => $this->school->id, ...$attributes])
            ->load('lines');
    }

    /**
     * Replace a slab component's bands from a date.
     *
     * @param  list<array{0: int|string, 1: int|string|null, 2: int|string}>  $bands  [from, to (null = and above), amount]
     */
    protected function slabFor(SalaryComponent $component, array $bands, string $from = '2026-04-01'): void
    {
        foreach ($bands as [$low, $high, $amount]) {
            SalaryComponentSlab::create([
                'school_id' => $this->school->id,
                'component_id' => $component->id,
                'effective_from' => $from,
                'from_amount' => $low,
                'to_amount' => $high,
                'amount' => $amount,
            ]);
        }
    }

    /** A staff member of this school. */
    protected function payrollStaff(array $attributes = []): Staff
    {
        return Staff::factory()->create(['school_id' => $this->school->id, 'status' => 'ACTIVE', 'joined_on' => '2020-06-01', ...$attributes]);
    }

    /** A user holding a role by code: 'accountant', 'principal', 'teacher'. */
    protected function payrollUser(string $code): User
    {
        return User::factory()->create(['role_id' => Role::query()->where('code', $code)->value('id')]);
    }
}

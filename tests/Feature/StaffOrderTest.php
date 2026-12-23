<?php

use App\Livewire\Staff\StaffOrder;
use App\Livewire\StaffList;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Services\StaffOrderService;
use App\Support\Access\Abilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| Staff -> Staff order: departments and designations put in order, by a
| typed number or by dragging, and the Staff directory listing staff in it.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'admission_prefix' => 'SPH']);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
    $this->catalogue = app(LookupCatalogue::class);
    $this->order = app(StaffOrderService::class);
});

function staffOrderCodes(string $type): array
{
    return array_column(app(StaffOrderService::class)->list($type), 'code');
}

it('starts in the list’s own order, numbered from 1', function () {
    $rows = $this->order->list('department');

    expect(array_slice(array_column($rows, 'code'), 0, 3))->toBe(['ENGLISH', 'HINDI', 'SANSKRIT'])
        ->and(array_column($rows, 'number'))->toBe(range(1, count($rows)));
});

it('moves a row to a typed number', function () {
    Livewire::actingAs($this->admin)->test(StaffOrder::class)
        ->set('numbers.department.'.$this->catalogue->id('department', 'MATHS'), '1')
        ->call('saveNumber', 'department', $this->catalogue->id('department', 'MATHS'))
        ->assertHasNoErrors();

    expect(array_slice(staffOrderCodes('department'), 0, 3))->toBe(['MATHS', 'ENGLISH', 'HINDI']);
});

it('refuses a number that is not 1 or more', function () {
    $id = $this->catalogue->id('designation', 'PGT');

    Livewire::actingAs($this->admin)->test(StaffOrder::class)
        ->set("numbers.designation.{$id}", '0')
        ->call('saveNumber', 'designation', $id)
        ->assertHasErrors("numbers.designation.{$id}");
});

it('saves the dragged order, and resets back to the list order', function () {
    $ids = array_column($this->order->list('designation'), 'id');
    $dragged = [$ids[2], $ids[0], $ids[1]];

    Livewire::actingAs($this->admin)->test(StaffOrder::class)
        ->call('reorder', 'designation', $dragged);

    expect(array_slice(array_column($this->order->list('designation'), 'id'), 0, 3))->toBe($dragged);

    Livewire::actingAs($this->admin)->test(StaffOrder::class)->call('resetOrder', 'designation');

    expect(array_column($this->order->list('designation'), 'id'))->toBe($ids);
});

it('lists the Staff directory by department, then designation, then name', function () {
    $make = fn (string $name, ?string $department, string $designation) => Staff::factory()->create([
        'school_id' => $this->school->id, 'first_name' => $name, 'last_name' => 'X',
        'department_code' => $department, 'designation_code' => $designation,
    ]);

    $make('Zoya', 'SCIENCE', 'PRT');
    $make('Amit', 'SCIENCE', 'PGT');
    $make('Bina', 'MATHS', 'TGT');
    $make('Chetan', null, 'PGT');

    $this->order->move('department', $this->catalogue->id('department', 'SCIENCE'), 1);
    $this->order->move('designation', $this->catalogue->id('designation', 'PRT'), 1);

    $names = fn () => Livewire::actingAs($this->admin)->test(StaffList::class)
        ->viewData('people')->pluck('first_name')->all();

    // Science first, PRT before PGT inside it; no department last.
    expect($names())->toBe(['Zoya', 'Amit', 'Bina', 'Chetan']);
});

it('is read-only without Edit, and closed without the page', function () {
    $clerk = User::factory()->create(['role_id' => Role::where('code', 'clerk')->value('id')]);
    $teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);

    expect(Abilities::allows($this->admin, 'staff.order:edit'))->toBeTrue()
        ->and(Abilities::allows($clerk, 'staff.order'))->toBeTrue()
        ->and(Abilities::allows($clerk, 'staff.order:edit'))->toBeFalse()
        ->and(Abilities::allows($teacher, 'staff.order'))->toBeFalse();

    $before = staffOrderCodes('department');

    Livewire::actingAs($clerk)->test(StaffOrder::class)
        ->assertOk()
        ->call('reorder', 'department', array_reverse(array_column($this->order->list('department'), 'id')))
        ->assertDispatched('toast', variant: 'error');

    expect(staffOrderCodes('department'))->toBe($before);

    $this->actingAs($teacher)->get(route('staff.order'))->assertForbidden();
    Livewire::actingAs($this->admin)->test(StaffOrder::class)->assertOk()
        ->assertSee('Department order')->assertSee('Designation order')->assertSee('Reset to list order');
});

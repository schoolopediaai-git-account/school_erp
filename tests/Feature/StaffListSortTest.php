<?php

use App\Livewire\StaffList;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Services\StaffExportService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| Staff: Code, Name, Joined and Status sort the directory. Surname first by
| default, as it always was.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    // Created in an order none of the sorts share.
    $make = fn (string $first, string $last, string $code, string $joined, string $status) => Staff::factory()->create([
        'school_id' => $this->school->id, 'first_name' => $first, 'last_name' => $last,
        'employee_code' => $code, 'joined_on' => $joined, 'status' => $status,
    ]);

    $make('Neha', 'Kulkarni', 'EMP-2', '2020-06-01', 'ACTIVE');
    $make('Ravi', 'Sen', 'EMP-1', '2018-01-01', 'ON_LEAVE');
    $make('Arun', 'Bose', 'EMP-3', '2022-01-01', 'ACTIVE');
});

it('sorts by surname by default', function () {
    Livewire::actingAs($this->admin)
        ->test(StaffList::class)
        ->assertSet('sort', 'name')
        ->assertSeeInOrder(['Arun Bose', 'Neha Kulkarni', 'Ravi Sen']);
});

it('turns the direction round on a second click', function () {
    Livewire::actingAs($this->admin)
        ->test(StaffList::class)
        ->call('sortOn', 'name')
        ->assertSet('dir', 'desc')
        ->assertSeeInOrder(['Ravi Sen', 'Neha Kulkarni', 'Arun Bose']);
});

it('sorts by joining date, code, and status in the school order', function () {
    Livewire::actingAs($this->admin)
        ->test(StaffList::class)
        ->call('sortOn', 'joined')
        ->assertSeeInOrder(['Ravi Sen', 'Neha Kulkarni', 'Arun Bose'])
        ->call('sortOn', 'code')
        ->assertSet('dir', 'asc')
        ->assertSeeInOrder(['EMP-1', 'EMP-2', 'EMP-3'])
        // Active before On long leave, ties by surname.
        ->call('sortOn', 'status')
        ->assertSeeInOrder(['Arun Bose', 'Neha Kulkarni', 'Ravi Sen'])
        ->call('sortOn', 'status')
        ->assertSeeInOrder(['Ravi Sen', 'Arun Bose', 'Neha Kulkarni']);
});

it('ignores a column it does not sort by', function () {
    Livewire::actingAs($this->admin)
        ->test(StaffList::class)
        ->call('sortOn', 'salary')
        ->assertSet('sort', 'name')
        ->assertSet('dir', 'asc');
});

it('exports every row in the order asked for, past one chunk', function () {
    Staff::factory()->count(205)->create(['school_id' => $this->school->id]);

    // Newest first: the order lazyById() used to lose rows under.
    $codes = collect(iterator_to_array(app(StaffExportService::class)->rows(Staff::query()->orderByDesc('id')), false))
        ->map(fn (array $row) => $row[0]);

    expect($codes)->toHaveCount(208)
        ->and($codes->unique())->toHaveCount(208)
        ->and($codes->first())->toBe(Staff::query()->orderByDesc('id')->value('employee_code'));
});

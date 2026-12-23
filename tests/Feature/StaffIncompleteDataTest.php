<?php

use App\Livewire\Staff\IncompleteData;
use App\Livewire\Staff\MissingData;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Services\StaffIncompleteDataService;
use App\Support\Access\Abilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Staff\MissingStaffFields;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Staff -> Staff incomplete data: a count per detail per designation of the
| staff on the roll who lack it, and the list behind each count, where the
| gap is filled in one cell at a time.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'admission_prefix' => 'SPH']);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
    $catalogue = app(LookupCatalogue::class);
    $this->pgt = $catalogue->id('designation', 'PGT');
    $this->prt = $catalogue->id('designation', 'PRT');

    $this->asha = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Asha', 'designation_code' => 'PGT', 'pan' => null, 'blood_group' => null]);
    $this->ravi = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Ravi', 'designation_code' => 'PGT', 'pan' => 'ABCDE1234F', 'blood_group' => null]);
    $this->neha = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Neha', 'designation_code' => 'PRT', 'pan' => null, 'blood_group' => 'A+', 'is_teaching' => false]);
});

it('counts, designation by designation, the staff on the roll missing each detail', function () {
    $counts = app(StaffIncompleteDataService::class)->counts();

    expect($counts)->toHaveKeys(MissingStaffFields::keys())
        ->and($counts['pan'])->toBe([$this->pgt => 1, $this->prt => 1])
        ->and($counts['blood_group'])->toBe([$this->pgt => 2])
        ->and($counts['mobile'])->toBe([])
        ->and($counts['photo'])->toBe([$this->pgt => 2, $this->prt => 1])
        ->and(app(StaffIncompleteDataService::class)->rollCounts())->toBe([$this->pgt => 2, $this->prt => 1]);

    Livewire::actingAs($this->admin)
        ->test(IncompleteData::class)
        ->assertOk()
        ->assertViewHas('onRoll', [$this->pgt => 2, $this->prt => 1])
        ->assertSee(route('staff.incomplete.list', ['field' => 'pan', 'designation' => 'PGT']));
});

it('counts only staff still on the roll, and narrows to a designation or to teaching', function () {
    Staff::factory()->create(['school_id' => $this->school->id, 'designation_code' => 'PGT', 'status' => 'RESIGNED', 'left_on' => now()->subMonth(), 'pan' => null]);
    Staff::factory()->create(['school_id' => $this->school->id, 'designation_code' => 'PGT', 'pan' => null])->delete();

    $service = app(StaffIncompleteDataService::class);

    expect($service->counts()['pan'])->toBe([$this->pgt => 1, $this->prt => 1])
        ->and($service->rollCounts($this->prt))->toBe([$this->prt => 1])
        ->and($service->rollCounts(null, 'no'))->toBe([$this->prt => 1])
        ->and($service->rollCounts(null, 'yes'))->toBe([$this->pgt => 2]);
});

it('fills a gap from the list and keeps the row until the page is opened again', function () {
    Livewire::actingAs($this->admin)
        ->test(MissingData::class, ['field' => 'blood_group'])
        ->assertSee('Asha')->assertSee('Ravi')->assertDontSee('Neha')
        ->set("values.{$this->asha->id}.value", 'B+')
        ->assertHasNoErrors()
        ->assertSet('kept', [$this->asha->id])
        ->assertSee('Asha');

    expect($this->asha->fresh()->blood_group)->toBe('B+');
});

it('checks a value with the staff form’s rules and capitalises a PAN', function () {
    $page = Livewire::actingAs($this->admin)->test(MissingData::class, ['field' => 'pan'])
        ->set("values.{$this->asha->id}.value", 'not a pan')
        ->assertHasErrors("values.{$this->asha->id}.value");

    expect($this->asha->fresh()->pan)->toBeNull();

    $page->set("values.{$this->asha->id}.value", 'abcde1234g')
        ->assertHasNoErrors()
        // Stored, then off the page: shown masked, never back in the box.
        ->assertSet("values.{$this->asha->id}", []);

    expect($this->asha->fresh()->pan)->toBe('ABCDE1234G');
});

it('keeps an email unique across staff', function () {
    $this->ravi->update(['email' => 'ravi@school.test']);
    $this->asha->update(['email' => null]);

    Livewire::actingAs($this->admin)->test(MissingData::class, ['field' => 'email'])
        ->set("values.{$this->asha->id}.value", 'ravi@school.test')
        ->assertHasErrors("values.{$this->asha->id}.value");
});

it('saves the bank account and the IFSC each on its own', function () {
    $this->asha->update(['bank_account_no' => null, 'bank_ifsc' => null]);

    Livewire::actingAs($this->admin)->test(MissingData::class, ['field' => 'bank'])
        ->set("values.{$this->asha->id}.account", '123456789012')
        ->assertHasNoErrors()
        ->set("values.{$this->asha->id}.ifsc", 'hdfc0001234')
        ->assertHasNoErrors();

    expect($this->asha->fresh())
        ->bank_account_no->toBe('123456789012')
        ->bank_ifsc->toBe('HDFC0001234');
});

it('stores a photograph chosen in a row', function () {
    Storage::fake('local');
    Storage::fake('private');

    Livewire::actingAs($this->admin)->test(MissingData::class, ['field' => 'photo'])
        ->set("photos.{$this->asha->id}", UploadedFile::fake()->image('asha.jpg'))
        ->assertHasNoErrors();

    expect($this->asha->fresh()->photo)->not->toBeNull();
});

it('is read-only without Edit, and closed without the page', function () {
    $clerk = User::factory()->create(['role_id' => Role::where('code', 'clerk')->value('id')]);
    $teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);

    expect(Abilities::allows($clerk, 'staff.incomplete'))->toBeTrue()
        ->and(Abilities::allows($clerk, 'staff.incomplete:edit'))->toBeFalse()
        ->and(Abilities::allows($teacher, 'staff.incomplete'))->toBeFalse();

    Livewire::actingAs($clerk)->test(MissingData::class, ['field' => 'pan'])
        ->assertOk()
        ->assertSee('You can only read the list')
        ->set("values.{$this->asha->id}.value", 'ABCDE1234F');

    expect($this->asha->fresh()->pan)->toBeNull();

    $this->actingAs($teacher)->get(route('staff.incomplete'))->assertForbidden();
});

it('opens every detail’s list', function () {
    foreach (MissingStaffFields::keys() as $field) {
        Livewire::actingAs($this->admin)->test(MissingData::class, ['field' => $field])->assertOk();
    }
});

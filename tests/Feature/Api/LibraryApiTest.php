<?php

use App\Models\Family;
use App\Models\Guardian;
use App\Models\Role;
use App\Models\User;
use App\Services\Library\LibraryCirculationService;
use App\Services\Library\LibraryMembershipService;
use App\Support\Access\Abilities;
use App\Support\Access\LibraryScope;
use App\Support\Access\ParentScope;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\SetsUpLibrary;

/*
| /api/v1/library (L-18): a parent sees each child's books still out - title,
| book number, issued, due, days late, which library - and a member of staff
| their own; both search the catalogue of the library they borrow from. No
| ability: being the parent or the staff member is the permission.
|
| Riya (V, Primary) and her brother Arjun (VI, Senior) are one family. Riya
| took Panchatantra on 1 October (due the 16th); on the 25th it is 9 days
| late. Arjun has nothing out. A classmate, Kabir, has Malgudi Days.
*/

uses(SetsUpLibrary::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-01 05:00'));
    $this->setUpLibrary();

    $members = app(LibraryMembershipService::class);
    $circulation = app(LibraryCirculationService::class);

    $this->primary = $this->makeLibrary('Primary Library', 'P', ['V']);
    $this->senior = $this->makeLibrary('Senior Library', 'S', ['VI', 'VII'], [], ['staff_allowed' => false]);

    $family = Family::create(['school_id' => $this->school->id]);
    $this->riya = $this->libraryStudent('V', 'Riya', ['family_id' => $family->id, 'admission_no' => 'ADM-101']);
    $this->arjun = $this->libraryStudent('VI', 'Arjun', ['family_id' => $family->id, 'admission_no' => 'ADM-102']);
    $this->kabir = $this->libraryStudent('V', 'Kabir', ['admission_no' => 'ADM-103']);

    $this->parent = User::factory()->create(['role_id' => Role::query()->where('code', 'parent')->value('id')]);
    Guardian::create(['school_id' => $this->school->id, 'family_id' => $family->id, 'name' => 'Subodh', 'user_id' => $this->parent->id]);

    $this->panch = $this->bookWithCopies($this->primary, 'Panchatantra', 2, ['author' => 'Vishnu Sharma'])->values();
    $this->malgudi = $this->bookWithCopies($this->primary, 'Malgudi Days', 1)->first();
    $this->wings = $this->bookWithCopies($this->senior, 'Wings of Fire', 1)->first();

    $circulation->issue($members->memberFor($this->primary, $this->riya), [$this->panch[0]]);
    $circulation->issue($members->memberFor($this->primary, $this->kabir), [$this->malgudi]);

    $this->teacherStaff = $this->libraryStaff('Asha', ['employee_code' => 'EMP-7']);
    $this->teacher = $this->libraryUser('teacher', $this->teacherStaff);
    $circulation->issue($members->memberFor($this->primary, $this->teacherStaff), [$this->panch[1]]);

    $this->travelTo(Carbon::parse('2026-10-25 05:00'));
    app(ParentScope::class)->forget();
    app(LibraryScope::class)->forget();
});

it('gives a parent each child, with the books still out and how late', function () {
    Sanctum::actingAs($this->parent, Abilities::for($this->parent));

    $response = $this->getJson('/api/v1/library/my-issues')->assertOk();

    $children = collect($response->json('data'))->keyBy('name');
    expect($children)->toHaveCount(2);

    $riya = $children->get($this->riya->fullName());
    expect($riya['type'])->toBe('student')
        ->and($riya['member_id'])->toBe('ADM-101')
        ->and($riya['class'])->toBe('V / A')
        ->and($riya['late_count'])->toBe(1)
        ->and($riya['issues'])->toHaveCount(1)
        ->and($riya['issues'][0])->toMatchArray([
            'title' => 'Panchatantra',
            'author' => 'Vishnu Sharma',
            'book_no' => 'P-0001',
            'library' => ['id' => $this->primary->id, 'name' => 'Primary Library'],
            'issued_on' => '2026-10-01',
            'due_on' => '2026-10-16',
            'days_late' => 9,
            'is_late' => true,
            'due_in_days' => null,
            'due_soon' => false,
            'due_label' => '9 days late',
            'renew_count' => 0,
        ]);

    // Arjun has nothing out: still listed, with an empty list.
    expect($children->get($this->arjun->fullName())['issues'])->toBe([]);

    // Never a classmate's book.
    expect($response->getContent())->not->toContain('Malgudi');
});

it('counts down to the due date and says when a book is due soon', function () {
    Sanctum::actingAs($this->parent, Abilities::for($this->parent));
    $book = fn () => $this->getJson('/api/v1/library/my-issues')->assertOk()
        ->collect('data')->firstWhere('name', $this->riya->fullName())['issues'][0];

    // Due on the 16th. A week before: time to spare, nothing to say.
    $this->travelTo(Carbon::parse('2026-10-09 09:00'));
    expect($book())->toMatchArray(['due_in_days' => 7, 'due_soon' => false, 'due_label' => null, 'is_late' => false]);

    // Within the window (DUE_SOON_DAYS) it is due soon, in words.
    $this->travelTo(Carbon::parse('2026-10-13 09:00'));
    expect($book())->toMatchArray(['due_in_days' => 3, 'due_soon' => true, 'due_label' => 'Due in 3 days']);

    $this->travelTo(Carbon::parse('2026-10-15 09:00'));
    expect($book())->toMatchArray(['due_in_days' => 1, 'due_soon' => true, 'due_label' => 'Due tomorrow']);

    $this->travelTo(Carbon::parse('2026-10-16 09:00'));
    expect($book())->toMatchArray(['due_in_days' => 0, 'due_soon' => true, 'due_label' => 'Due today']);

    $this->travelTo(Carbon::parse('2026-10-17 09:00'));
    expect($book())->toMatchArray(['due_in_days' => null, 'due_soon' => false, 'due_label' => '1 day late', 'days_late' => 1]);
});

it('gives a member of staff their own books', function () {
    Sanctum::actingAs($this->teacher, Abilities::for($this->teacher));

    $this->getJson('/api/v1/library/my-issues')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.type', 'staff')
        ->assertJsonPath('data.0.member_id', 'EMP-7')
        ->assertJsonPath('data.0.issues.0.book_no', 'P-0002')
        ->assertJsonPath('data.0.issues.0.days_late', 9);
});

it('refuses a login that is neither a parent nor staff', function () {
    $nobody = User::factory()->create(['role_id' => Role::query()->where('code', 'admin')->value('id')]);
    Sanctum::actingAs($nobody, Abilities::for($nobody));

    $this->getJson('/api/v1/library/my-issues')->assertForbidden()->assertJsonPath('code', 'forbidden');
    $this->getJson('/api/v1/library/books')->assertForbidden();
});

it('searches the catalogue of the children’s libraries only', function () {
    Sanctum::actingAs($this->parent, Abilities::for($this->parent));

    // Riya is in Primary, Arjun in Senior: both catalogues.
    $all = $this->getJson('/api/v1/library/books')->assertOk();
    expect(collect($all->json('data'))->pluck('title')->all())->toBe(['Malgudi Days', 'Panchatantra', 'Wings of Fire'])
        ->and(collect($all->json('libraries'))->pluck('name')->all())->toBe(['Primary Library', 'Senior Library']);

    $this->getJson('/api/v1/library/books?q=panch')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.title', 'Panchatantra')
        ->assertJsonPath('data.0.copies', 2)
        ->assertJsonPath('data.0.available', 0)
        ->assertJsonPath('data.0.library.name', 'Primary Library');

    $this->getJson('/api/v1/library/books?library_id='.$this->senior->id)
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'Wings of Fire');

    // Book numbers and racks stay off the phone.
    expect($all->json('data.0'))->not->toHaveKey('rack')->not->toHaveKey('book_no');
});

it('gives a family with one child only that child’s library', function () {
    $this->arjun->update(['family_id' => null]);
    app(ParentScope::class)->forget();
    Sanctum::actingAs($this->parent, Abilities::for($this->parent));

    $this->getJson('/api/v1/library/books')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/v1/library/books?library_id='.$this->senior->id)->assertOk()->assertJsonCount(0, 'data');
});

it('gives staff the libraries open to staff', function () {
    Sanctum::actingAs($this->teacher, Abilities::for($this->teacher));

    // Senior does not lend to staff.
    expect(collect($this->getJson('/api/v1/library/books')->assertOk()->json('libraries'))->pluck('name')->all())
        ->toBe(['Primary Library']);
});

it('pages the catalogue and checks what it is asked', function () {
    Sanctum::actingAs($this->parent, Abilities::for($this->parent));

    $this->getJson('/api/v1/library/books?per_page=2')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.last_page', 2);
    $this->getJson('/api/v1/library/books?per_page=500')->assertUnprocessable();
});

it('turns down anybody without a token', function () {
    $this->getJson('/api/v1/library/my-issues')->assertUnauthorized();
    $this->getJson('/api/v1/library/books')->assertUnauthorized();
});

// The licence switch (403 forbidden with the library off) cannot be exercised
// yet: the licence package's LicenseState::MODULES has no `library`, so no
// licence can leave it out (LIBRARY_TASKS.md, Wave 1 as built).

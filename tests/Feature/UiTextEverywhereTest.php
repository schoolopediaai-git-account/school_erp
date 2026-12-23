<?php

use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Support\Content\UiTextStore;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ViewErrorBag;

/*
| A text changed once changes on every page that says it (owner, 2026-12-15).
|
| The pencil saves through UiTextController; the same source string is one
| key, so every page, component and script that says it follows. Words our
| JavaScript says on its own come from the page (x-script-words, x-form.date),
| through __(), so they follow a rewording too.
*/

beforeEach(function () {
    $school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create(['school_id' => $school->id, 'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true]);

    $this->superAdmin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
});

/** Reword a string the way the pencil does. */
function rewordFromThePage(User $user, string $source, string $value): void
{
    test()->actingAs($user)
        ->postJson('/settings/content/inline', ['source' => $source, 'value' => $value])
        ->assertOk();

    app(UiTextStore::class)->forget();
}

it('changes a common text on two different pages at once', function () {
    $this->actingAs($this->superAdmin);

    // Both lists say it, from the shared rows-a-page control.
    $this->get('/communication/notices')->assertOk()->assertSee('Rows a page');
    $this->get('/fees/lwtc')->assertOk()->assertSee('Rows a page');

    rewordFromThePage($this->superAdmin, 'Rows a page', 'Lines on each page');

    $this->get('/communication/notices')->assertOk()->assertSee('Lines on each page')->assertDontSee('Rows a page');
    $this->get('/fees/lwtc')->assertOk()->assertSee('Lines on each page')->assertDontSee('Rows a page');
});

it('hands the date picker its words through __(), so they follow a rewording', function () {
    // A component outside a request has no error bag of its own.
    view()->share('errors', new ViewErrorBag);

    $before = Blade::render('<x-form.date name="dob" label="Date of birth" />');

    // Inside x-data, @js-encoded: the slashes are escaped, the words are not.
    expect($before)->toContain('Enter the date as dd');

    rewordFromThePage($this->superAdmin, 'Enter the date as dd/mm/yyyy.', 'Type the day, month and year.');

    $after = Blade::render('<x-form.date name="dob" label="Date of birth" />');

    expect($after)->toContain('Type the day, month and year.')
        ->not->toContain('Enter the date as dd');
});

it('gives the scripts’ own words to every page, reworded', function () {
    rewordFromThePage($this->superAdmin, 'This date cannot be in the future.', 'No dates after today.');

    $page = $this->actingAs($this->superAdmin)->get('/communication/notices')->assertOk();

    preg_match('~<script type="application/json" id="ui-script-words">(.*?)</script>~s', $page->getContent(), $found);
    $words = json_decode($found[1] ?? 'null', true);

    expect($words)->toBeArray()
        ->and($words['This date cannot be in the future.'])->toBe('No dates after today.')
        // Not reworded: the English, as the script would say it anyway.
        ->and($words['Select'])->toBe('Select');
});

it('files a label kept in a #[Words] constant, so it can be found and reworded', function () {
    $this->artisan('content:scan')->assertSuccessful();

    $filed = app(UiTextStore::class)->all();

    // DashboardSections::SECTIONS - shown through __($label) on Permissions.
    expect($filed)->toHaveKey('Students enrolled')
        // ...and codes inside the same constant are not words.
        ->not->toHaveKey('dashboard.view');
});

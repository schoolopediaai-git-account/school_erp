<?php

use App\Livewire\Settings\ContentMaster;
use App\Livewire\TextEditToggle;
use App\Models\Role;
use App\Models\School;
use App\Models\UiText;
use App\Models\User;
use App\Support\Content\UiTextStore;
use Livewire\Livewire;

/*
| The words the application says, and the school's own (M22-08).
|
| Every user-facing string goes through `__()`, so a school can reword any of
| them without a developer. The rules this file holds to:
|
|   - the code's words are the default; a row with no value changes nothing
|   - a rewording reaches every screen that says the same thing
|   - only the super admin may do it, from the list or from the page itself
|   - a scan never overwrites what the school wrote
*/

beforeEach(function () {
    School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    $this->superAdmin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
    $this->teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
});

/** A string the school has reworded. */
function reworded(string $source, ?string $value): UiText
{
    $text = UiText::create([
        'key_hash' => UiText::hash($source),
        'source' => $source,
        'value' => $value,
        'seen_on' => ['Fees · Fee Setup'],
        'has_placeholders' => (bool) preg_match('/:[a-zA-Z_]+/', $source),
    ]);

    app(UiTextStore::class)->forget();

    return $text;
}

// ------------------------------------------------------------ the wording

it('says the code’s words when nobody has changed them', function () {
    expect(__('Fee setup'))->toBe('Fee setup');

    reworded('Fee setup', null);

    expect(__('Fee setup'))->toBe('Fee setup');
});

it('says the school’s words once they have', function () {
    reworded('Fee setup', 'Fee structure');

    expect(__('Fee setup'))->toBe('Fee structure');
});

it('still fills in the parts that are filled in', function () {
    reworded('Billed :count students', ':count students have been billed');

    expect(__('Billed :count students', ['count' => 12]))->toBe('12 students have been billed');
});

it('leaves the framework’s own language files alone', function () {
    reworded('validation.required', 'nonsense');

    // A key with a dot and no space belongs to a language file, not to us.
    expect(__('validation.required'))->not->toBe('nonsense');
});

it('reaches every screen that says the same thing', function () {
    reworded('Save', 'Keep');

    $this->actingAs($this->superAdmin);

    // Two unrelated screens, one word.
    $this->get('/settings/content')->assertOk()->assertSee('Keep');
    expect(__('Save'))->toBe('Keep');
});

// -------------------------------------------------------------- who may edit

it('opens only for the super admin', function () {
    $this->actingAs($this->superAdmin)->get('/settings/content')->assertOk();
    $this->actingAs($this->admin)->get('/settings/content')->assertForbidden();
    $this->actingAs($this->teacher)->get('/settings/content')->assertForbidden();
});

it('refuses an inline save from anybody but the super admin', function () {
    reworded('Fee setup', null);

    $this->actingAs($this->admin)
        ->postJson('/settings/content/inline', ['source' => 'Fee setup', 'value' => 'Fees'])
        ->assertForbidden();

    expect(UiText::where('source', 'Fee setup')->value('value'))->toBeNull();
});

// ------------------------------------------------------- from the list

it('rewords a string from the list, and puts it back', function () {
    $text = reworded('Fee setup', null);

    $screen = Livewire::actingAs($this->superAdmin)->test(ContentMaster::class)
        ->call('edit', $text->id)
        ->assertSet('draft', 'Fee setup')
        ->set('draft', 'Fee structure')
        ->call('save');

    expect($text->refresh()->value)->toBe('Fee structure');
    expect(__('Fee setup'))->toBe('Fee structure');

    $screen->call('useOriginal', $text->id);

    expect($text->refresh()->value)->toBeNull();
    expect(__('Fee setup'))->toBe('Fee setup');
});

it('treats the code’s own words typed back in as no change at all', function () {
    $text = reworded('Fee setup', 'Fee structure');

    Livewire::actingAs($this->superAdmin)->test(ContentMaster::class)
        ->call('edit', $text->id)
        ->set('draft', 'Fee setup')
        ->call('save');

    expect($text->refresh()->value)->toBeNull();
});

it('finds a string by what it says, in either wording', function () {
    reworded('Admission number', 'Enrolment number');
    reworded('Fee setup', null);

    Livewire::actingAs($this->superAdmin)->test(ContentMaster::class)
        ->set('search', 'Enrolment')
        ->assertSee('Enrolment number')
        ->assertDontSee('Fee setup');
});

it('shows only what the school has changed when asked', function () {
    reworded('Admission number', 'Enrolment number');
    reworded('Fee setup', null);

    Livewire::actingAs($this->superAdmin)->test(ContentMaster::class)
        ->set('changed', true)
        ->assertSee('Enrolment number')
        ->assertDontSee('Fee setup');
});

// ------------------------------------------------------- from the page

it('saves a rewording sent from the page it is on', function () {
    reworded('Fee setup', null);

    $this->actingAs($this->superAdmin)
        ->postJson('/settings/content/inline', ['source' => 'Fee setup', 'value' => 'Fee structure'])
        ->assertOk()
        ->assertJson(['text' => 'Fee structure', 'changed' => true]);

    expect(UiText::where('source', 'Fee setup')->value('value'))->toBe('Fee structure');
});

it('takes a string the scanner has not filed yet', function () {
    $this->actingAs($this->superAdmin)
        ->postJson('/settings/content/inline', ['source' => 'A screen built yesterday', 'value' => 'Something else'])
        ->assertOk();

    expect(UiText::where('source', 'A screen built yesterday')->value('value'))->toBe('Something else');
});

it('puts the original back from the page', function () {
    reworded('Fee setup', 'Fee structure');

    $this->actingAs($this->superAdmin)
        ->postJson('/settings/content/restore', ['source' => 'Fee setup'])
        ->assertOk()
        ->assertJson(['text' => 'Fee setup', 'changed' => false]);

    expect(UiText::where('source', 'Fee setup')->value('value'))->toBeNull();
});

// --------------------------------------------------------- the edit mode

it('offers the pencil to the super admin and to nobody else', function () {
    Livewire::actingAs($this->superAdmin)->test(TextEditToggle::class)->assertSee('Edit the wording');
    Livewire::actingAs($this->admin)->test(TextEditToggle::class)->assertDontSee('Edit the wording');
});

it('turns the mode on and off, for the super admin only', function () {
    Livewire::actingAs($this->superAdmin)->test(TextEditToggle::class)->call('toggle');
    expect(session(TextEditToggle::SESSION_KEY))->toBeTrue();

    Livewire::actingAs($this->superAdmin)->test(TextEditToggle::class)->call('toggle');
    expect(session(TextEditToggle::SESSION_KEY))->toBeFalse();

    Livewire::actingAs($this->admin)->test(TextEditToggle::class)->call('toggle');
    expect(session(TextEditToggle::SESSION_KEY))->toBeFalse();
});

it('hands the page its own strings only while the mode is on', function () {
    $this->actingAs($this->superAdmin);

    $this->get('/dashboard')->assertOk()->assertDontSee('ui-text-map');

    session([TextEditToggle::SESSION_KEY => true]);

    $page = $this->get('/dashboard')->assertOk();

    $page->assertSee('ui-text-map');
    $page->assertSee('data-text-edit');
    // The words on screen, and the string the code wrote for them.
    $page->assertSee('Dashboard', escape: false);
});

it('leaves a string with a filled-in part out of the page map', function () {
    $this->actingAs($this->superAdmin);
    session([TextEditToggle::SESSION_KEY => true]);

    $store = app(UiTextStore::class);
    $store->collect();
    __('Billed :count students', ['count' => 3]);
    __('Fee setup');

    expect(collect($store->onThisPage())->pluck('source')->all())
        ->toContain('Fee setup')
        ->not->toContain('Billed :count students');
});

it('notes nothing at all when the mode is off', function () {
    $store = app(UiTextStore::class);

    __('Fee setup');

    expect($store->onThisPage())->toBeEmpty();
});

// ------------------------------------------------------------- the scanner

it('reads the application’s own strings into the list', function () {
    $this->artisan('content:scan')->assertSuccessful();

    // Strings from opposite ends of the application, including the one screen
    // a school sees before it has signed in.
    expect(UiText::where('source', 'Sign in')->exists())->toBeTrue();
    expect(UiText::where('source', 'Fee setup')->exists())->toBeTrue();
    expect(UiText::count())->toBeGreaterThan(1000);
});

it('files each string under the screens it is said on', function () {
    $this->artisan('content:scan');

    $seen = UiText::where('source', 'Sign in')->value('seen_on');

    expect(collect($seen)->implode(' '))->toContain('Sign in');
});

it('never writes over what the school has already reworded', function () {
    reworded('Fee setup', 'Fee structure');

    $this->artisan('content:scan')->assertSuccessful();

    expect(UiText::where('source', 'Fee setup')->value('value'))->toBe('Fee structure');
});

it('keeps a reworded string even when the code stops saying it', function () {
    reworded('A string no screen says any more', 'Still ours');
    reworded('Also gone, never reworded', null);

    $this->artisan('content:scan', ['--prune' => true])->assertSuccessful();

    expect(UiText::where('source', 'A string no screen says any more')->exists())->toBeTrue();
    expect(UiText::where('source', 'Also gone, never reworded')->exists())->toBeFalse();
});

it('marks a string that has a filled-in part', function () {
    $this->artisan('content:scan');

    $withPlaceholder = UiText::where('has_placeholders', true)->first();

    expect($withPlaceholder)->not->toBeNull();
    expect($withPlaceholder->source)->toMatch('/:[a-zA-Z_]+/');
});

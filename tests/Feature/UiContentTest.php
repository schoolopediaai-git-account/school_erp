<?php

use App\Livewire\Settings\ContentMaster;
use App\Livewire\TextEditToggle;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Support\Content\UiTextStore;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;

/*
| The words the application says, and the school's own (M22-08).
|
| Every user-facing string goes through `__()`, so a school can reword any of
| them without a developer. The rules this file holds to:
|
|   - every text is one key in one JSON file: key = the code's words, value =
|     what the screen shows; a value equal to its key changes nothing
|   - a rewording reaches every screen that says the same thing
|   - only the super admin may do it, from the list or from the page itself
|   - a scan never overwrites what the school wrote
*/

beforeEach(function () {
    $school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    // A school in use has a session; without one the super admin is sent to
    // Settings -> Academic sessions first (EnsureAcademicSession).
    AcademicSession::create(['school_id' => $school->id, 'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true]);

    $this->superAdmin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
    $this->teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
});

/** A key in the school's JSON file; null value = the code's own words. Returns the key's id. */
function reworded(string $source, ?string $value): string
{
    app(UiTextStore::class)->set($source, $value ?? $source);

    return sha1($source);
}

/** What the JSON file says for a key, or null when the key is not in it. */
function wording(string $source): ?string
{
    return app(UiTextStore::class)->all()[$source] ?? null;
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

it('never rewords a text the ERP fills in (a date, a number, a name)', function () {
    reworded('Billed :count students', ':count students have been billed');

    expect(__('Billed :count students', ['count' => 12]))->toBe('Billed 12 students');
    expect(wording('Billed :count students'))->toBeNull();
});

it('ignores a hand edit of the file for a text that may not change', function () {
    $store = app(UiTextStore::class);
    $store->set('Fee setup', 'Fee setup');

    $texts = json_decode((string) file_get_contents($store->file()), true);
    $texts['by :date'] = 'until :date';
    file_put_contents($store->file(), json_encode($texts, JSON_PRETTY_PRINT));
    touch($store->file(), time() + 5);
    $store->forget();

    expect(__('by :date', ['date' => '08/12/2026']))->toBe('by 08/12/2026');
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

    expect(wording('Fee setup'))->toBe('Fee setup');
});

// ------------------------------------------------------- from the list

it('rewords a string from the list, and puts it back', function () {
    $id = reworded('Fee setup', null);

    $screen = Livewire::actingAs($this->superAdmin)->test(ContentMaster::class)
        ->call('edit', $id)
        ->assertSet('draft', 'Fee setup')
        ->set('draft', 'Fee structure')
        ->call('save');

    expect(wording('Fee setup'))->toBe('Fee structure');
    expect(__('Fee setup'))->toBe('Fee structure');

    $screen->call('useOriginal', $id);

    expect(wording('Fee setup'))->toBe('Fee setup');
    expect(__('Fee setup'))->toBe('Fee setup');
});

it('treats the code’s own words typed back in as no change at all', function () {
    $id = reworded('Fee setup', 'Fee structure');

    Livewire::actingAs($this->superAdmin)->test(ContentMaster::class)
        ->call('edit', $id)
        ->set('draft', 'Fee setup')
        ->call('save');

    expect(wording('Fee setup'))->toBe('Fee setup');
    expect(app(UiTextStore::class)->overrides())->not->toHaveKey('Fee setup');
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

    expect(wording('Fee setup'))->toBe('Fee structure');
});

it('refuses data from the records and texts the ERP fills in', function () {
    // The scanner's list: only words written in the code.
    $store = app(UiTextStore::class);
    file_put_contents($store->pagesFile(), json_encode(['Fees · Fee Setup' => ['Fee setup']]));

    $this->actingAs($this->superAdmin);

    // A store's name that passed through __() is not in the code.
    $this->postJson('/settings/content/inline', ['source' => 'DEMO Main Store', 'value' => 'Shop'])->assertStatus(422);
    $this->postJson('/settings/content/inline', ['source' => 'by :date', 'value' => 'until :date'])->assertStatus(422);
    $this->postJson('/settings/content/inline', ['source' => 'Fee setup', 'value' => 'Fee plan'])->assertOk();

    expect(wording('DEMO Main Store'))->toBeNull();
    expect(wording('by :date'))->toBeNull();
    expect(__('Fee setup'))->toBe('Fee plan');
});

it('puts the original back from the page', function () {
    reworded('Fee setup', 'Fee structure');

    $this->actingAs($this->superAdmin)
        ->postJson('/settings/content/restore', ['source' => 'Fee setup'])
        ->assertOk()
        ->assertJson(['text' => 'Fee setup', 'changed' => false]);

    expect(wording('Fee setup'))->toBe('Fee setup');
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

it('leaves a string with a filled-in part (a date, a number, a name) out of the page map', function () {
    $this->actingAs($this->superAdmin);
    session([TextEditToggle::SESSION_KEY => true]);

    $store = app(UiTextStore::class);
    $store->collect();
    __('by :date', ['date' => '08/12/2026']);
    __('Fee setup');

    $rows = collect($store->onThisPage());

    expect($rows->pluck('source')->all())->toContain('Fee setup')->not->toContain('by :date');
    expect($rows->pluck('text')->all())->not->toContain('by 08/12/2026');
});

it('notes nothing at all when the mode is off', function () {
    $store = app(UiTextStore::class);

    __('Fee setup');

    expect($store->onThisPage())->toBeEmpty();
});

// ------------------------------------------------------------- the scanner

it('reads the application’s own strings into the JSON file, page by page', function () {
    $this->artisan('content:scan')->assertSuccessful();

    $store = app(UiTextStore::class);

    // Strings from opposite ends of the application, including the one screen
    // a school sees before it has signed in.
    expect($store->all())->toHaveKey('Sign in')->toHaveKey('Fee setup');
    expect(count($store->all()))->toBeGreaterThan(1000);
    // A new key starts as the code's own words.
    expect(wording('Fee setup'))->toBe('Fee setup');
});

it('files each string under the screens it is said on', function () {
    $this->artisan('content:scan');

    expect(collect(app(UiTextStore::class)->pagesByKey()['Sign in'] ?? [])->implode(' '))->toContain('Sign in');
});

it('keeps one key for a word said on many screens', function () {
    $this->artisan('content:scan');

    $store = app(UiTextStore::class);
    $pages = $store->pagesByKey()['Cancel'] ?? [];

    expect(count($pages))->toBeGreaterThan(5);
    // In the file once, so one change reaches every one of those screens.
    expect(substr_count((string) file_get_contents($store->file()), '"Cancel":'))->toBe(1);

    $store->set('Cancel', 'Close');
    expect(__('Cancel'))->toBe('Close');
});

it('never writes over what the school has already reworded', function () {
    reworded('Fee setup', 'Fee structure');

    $this->artisan('content:scan')->assertSuccessful();

    expect(wording('Fee setup'))->toBe('Fee structure');
});

it('keeps only the words the code says, and none with a filled-in part', function () {
    reworded('A string no screen says any more', 'Still ours');

    $this->artisan('content:scan')->assertSuccessful();

    $all = app(UiTextStore::class)->all();

    // Not in the code any more: it is nobody's screen text, so it goes.
    expect($all)->not->toHaveKey('A string no screen says any more');
    // Nothing with a :date, :count or :name is in the file at all.
    expect(collect(array_keys($all))->filter(fn ($key) => UiTextStore::hasPlaceholders($key)))->toBeEmpty();
});

it('shows a hand edit of the file on the next request', function () {
    $store = app(UiTextStore::class);
    $store->set('Fee setup', 'Fee setup');

    // Somebody edits the JSON file over FTP.
    $texts = json_decode((string) file_get_contents($store->file()), true);
    $texts['Fee setup'] = 'Fee plan';
    file_put_contents($store->file(), json_encode($texts, JSON_PRETTY_PRINT));
    touch($store->file(), time() + 5);

    $store->forget();

    expect(__('Fee setup'))->toBe('Fee plan');
});

// ------------------------------------------------------- export and import

it('downloads the texts as one key-value JSON file', function () {
    reworded('Fee setup', 'Fee structure');
    reworded('Save', null);

    $response = $this->actingAs($this->superAdmin)->get('/settings/content/export')->assertOk();
    $json = json_decode($response->streamedContent(), true);

    expect($json)->toMatchArray(['Fee setup' => 'Fee structure', 'Save' => 'Save']);

    $changed = json_decode($this->get('/settings/content/export?changed=1')->streamedContent(), true);
    expect($changed)->toBe(['Fee setup' => 'Fee structure']);

    $this->actingAs($this->admin)->get('/settings/content/export')->assertForbidden();
});

it('imports a JSON file after showing what it changes', function () {
    reworded('Fee setup', 'Fee structure');
    reworded('Save', null);
    reworded('Cancel', null);

    $file = UploadedFile::fake()->createWithContent('texts.json', json_encode([
        'Save' => 'Keep',                  // changes
        'Fee setup' => 'Fee setup',        // back to the original
        'Cancel' => 'Cancel',              // the same as now
        'A new screen line' => 'Hello',    // new
        'Bad' => ['not', 'text'],          // left out
        'by :date' => 'until :date',       // left out: the ERP fills it in
    ]));

    $screen = Livewire::actingAs($this->superAdmin)->test(ContentMaster::class)
        ->call('openImport')
        ->set('file', $file)
        ->assertSet('preview.change', 1)
        ->assertSet('preview.back', 1)
        ->assertSet('preview.same', 1)
        ->assertSet('preview.new', 1)
        ->assertSet('preview.skipped', 2);

    // Nothing is written until the confirm.
    expect(wording('Save'))->toBe('Save');

    $screen->call('askImport')->assertSet('confirmImport', true)->call('import');

    expect(__('Save'))->toBe('Keep');
    expect(__('Fee setup'))->toBe('Fee setup');
    expect(wording('A new screen line'))->toBe('Hello');
});

it('refuses a file that is not a JSON list of texts', function () {
    $file = UploadedFile::fake()->createWithContent('texts.json', '["just", "a", "list"]');

    Livewire::actingAs($this->superAdmin)->test(ContentMaster::class)
        ->call('openImport')
        ->set('file', $file)
        ->assertHasErrors('file')
        ->assertSet('preview', null);
});

// ------------------------------------------------------ figures as links

it('opens the whole list and the school’s own words from the figures', function () {
    reworded('Admission number', 'Enrolment number');
    reworded('Fee setup', null);

    // "Strings" still opens the whole list; "In your words" narrows it in place,
    // and is marked while it is on.
    Livewire::actingAs($this->superAdmin)->test(ContentMaster::class)
        ->assertSeeHtml('href="'.e(route('settings.content')).'" wire:navigate')
        ->assertSeeHtml('wire:click.prevent="$toggle(&#039;changed&#039;)"')
        ->toggle('changed')
        ->assertSet('changed', true)
        ->assertSeeHtml('aria-current="true"')
        ->assertSee('Enrolment number')
        ->assertDontSee('Fee setup');

    // The link's address is the filter: only the reworded string is listed.
    Livewire::actingAs($this->superAdmin)->withQueryParams(['changed' => 1])->test(ContentMaster::class)
        ->assertSet('changed', true)
        ->assertSee('Enrolment number')
        ->assertDontSee('Fee setup');
});

it('takes the school’s changes to the same ERP on another server', function () {
    reworded('Fee setup', 'Fee structure');
    reworded('Save', 'Keep');

    $this->actingAs($this->superAdmin);

    // Server one: Export my changes.
    Livewire::test(ContentMaster::class)->assertSeeHtml('dusk="content-export-changes"');
    $file = $this->get('/settings/content/export?changed=1')->streamedContent();
    expect(json_decode($file, true))->toBe(['Fee setup' => 'Fee structure', 'Save' => 'Keep']);

    // Server two starts with the code's own words.
    reworded('Fee setup', null);
    reworded('Save', null);
    expect(__('Save'))->toBe('Save');

    Livewire::test(ContentMaster::class)
        ->call('openImport')
        ->set('file', UploadedFile::fake()->createWithContent('screen-text-changed.json', $file))
        ->assertSet('preview.change', 2)
        ->call('askImport')
        ->call('import');

    expect(__('Save'))->toBe('Keep');
    expect(__('Fee setup'))->toBe('Fee structure');
});

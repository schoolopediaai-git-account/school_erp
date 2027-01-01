<?php

use App\Livewire\Communication\Gallery;
use App\Models\AcademicSession;
use App\Models\Gallery\GalleryPost;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Services\Gallery\GalleryService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
| How long a Gallery post stays (owner, 2026-12-30): Lifetime, or until a
| last day. After it the post is in nobody's list - web, app, Saved - but it
| is not deleted: who may post finds it under Ended and can bring it back.
*/

beforeEach(function () {
    $this->travelTo('2026-12-30 10:00:00');
    Http::fake(['www.youtube.com/oembed*' => Http::response(['width' => 200, 'height' => 113])]);

    $school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $user = fn (string $code) => User::factory()->create([
        'role_id' => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => 'staff'])->id,
    ]);
    $this->admin = $user('admin');
    $this->teacher = $user('teacher');
    $this->gallery = app(GalleryService::class);
    $this->post = fn (string $title, ?string $until = null) => $this->gallery
        ->createVideo($this->admin, 'https://youtu.be/dQw4w9WgXcQ', null, '2026-12-20', $title, $until);
});

it('keeps a new post for a lifetime unless a last day is chosen', function () {
    Livewire::actingAs($this->admin)->test(Gallery::class)
        ->call('create')
        ->assertSet('form.keep', 'lifetime')
        ->assertSee('How long should this post stay?')
        ->call('setKind', 'video')
        ->set('form.youtube_url', 'https://youtu.be/dQw4w9WgXcQ')
        ->call('savePost')->assertHasNoErrors();

    expect(GalleryPost::sole()->show_until)->toBeNull();
});

it('asks for the last day, today or later, and saves it', function () {
    $form = Livewire::actingAs($this->admin)->test(Gallery::class)
        ->call('create')
        ->call('setKind', 'video')
        ->set('form.youtube_url', 'https://youtu.be/dQw4w9WgXcQ')
        ->call('setKeep', 'date')
        ->call('savePost')->assertHasErrors('form.show_until')
        ->set('form.show_until', '2026-12-29')
        ->call('savePost')->assertHasErrors('form.show_until');

    expect(GalleryPost::count())->toBe(0);

    $form->set('form.show_until', '2026-12-31')->call('savePost')->assertHasNoErrors();
    expect(GalleryPost::sole()->show_until->toDateString())->toBe('2026-12-31');

    expect(fn () => ($this->post)('Bad', '31/12/2026'))->toThrow(ValidationException::class);
});

it('shows a post through its last day, then nobody but who may post finds it', function () {
    $short = ($this->post)('Short one', '2026-12-31');
    ($this->post)('Always here');
    $this->gallery->save($short, $this->teacher);
    $titles = fn (User $user, bool $saved = false) => collect($this->gallery->feed($user, null, null, null, $saved)->items())->pluck('title')->all();

    $this->travelTo('2026-12-31 23:00:00');
    expect($titles($this->teacher))->toBe(['Always here', 'Short one']);

    $this->travelTo('2027-01-01 00:10:00');
    expect($titles($this->teacher))->toBe(['Always here'])
        ->and($titles($this->teacher, true))->toBe([])
        ->and(GalleryPost::count())->toBe(2);

    Sanctum::actingAs($this->teacher, ['*']);
    expect($this->getJson('/api/v1/gallery')->assertOk()->json('data.*.title'))->toBe(['Always here']);
    $this->postJson("/api/v1/gallery/{$short->id}/save")->assertNotFound();

    // A teacher cannot reach it by the address either, nor the two extra lists.
    Livewire::actingAs($this->teacher)->withQueryParams(['post' => $short->id, 'show' => 'ended'])->test(Gallery::class)
        ->assertSet('viewingId', null)
        ->assertDontSee('Short one')->assertSee('Always here')
        ->assertDontSeeHtml('gallery-tab-ended')
        ->call('showOnly', 'ended')->assertForbidden();
});

it('lists Lifetime and Ended for who may post, and brings an ended post back as Lifetime', function () {
    $old = ($this->post)('Old fair', '2026-12-30');
    ($this->post)('Always here');
    ($this->post)('Next week', '2027-01-06');
    $this->travelTo('2027-01-02 09:00:00');

    $page = Livewire::actingAs($this->admin)->test(Gallery::class)
        ->assertDontSee('Old fair')->assertSee('Next week')
        ->call('showOnly', 'lifetime')->assertSee('Always here')->assertDontSee('Next week')
        ->call('showOnly', 'ended')->assertSee('Old fair')->assertSee('Ended 30 Dec')->assertDontSee('Always here');

    // Changing only the words keeps the day it had, though it is past.
    $page->call('edit', $old->id)->assertSet('form.keep', 'date')
        ->set('form.caption', 'Stalls')->call('savePost')->assertHasNoErrors();
    expect($old->fresh()->show_until->toDateString())->toBe('2026-12-30');

    $page->call('edit', $old->id)->call('setKeep', 'lifetime')->call('savePost')->assertHasNoErrors();
    expect($old->fresh()->show_until)->toBeNull();
    $page->call('showSaved', false)->assertSee('Old fair');
});

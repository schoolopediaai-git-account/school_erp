<?php

use App\Livewire\Communication\Gallery;
use App\Models\AcademicSession;
use App\Models\Gallery\GalleryPost;
use App\Models\Gallery\GallerySave;
use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\School;
use App\Models\User;
use App\Services\Gallery\GalleryService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\License\LicenseModules;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Navigation\Menu;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\LicenseState;
use Livewire\Livewire;

/*
| Communication -> Gallery on the website (docs/design/gallery-plan.md 3, 7):
| the grid needs gallery.view and the licence's gallery module; New post,
| Edit and Remove are gallery.manage's; Save is everybody's who sees it.
*/

beforeEach(function () {
    // YouTube's oEmbed (the video's shape): never the real internet in a test.
    Http::fake(['www.youtube.com/oembed*' => Http::response(['width' => 200, 'height' => 113])]);
    Storage::fake('public');

    $school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $role = fn (string $code, string $scope = 'staff') => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => $scope]);
    $this->admin = User::factory()->create(['role_id' => $role('admin')->id]);
    $this->teacher = User::factory()->create(['role_id' => $role('teacher')->id]);

    app(RoleAbilities::class)->forget();
});

function galleryVideoPost(User $by, string $caption = 'Sports day', string $on = '2026-11-20'): GalleryPost
{
    return app(GalleryService::class)->createVideo($by, 'https://youtu.be/dQw4w9WgXcQ', $caption, $on);
}

it('opens for gallery.view and is closed without it', function () {
    $this->actingAs($this->admin)->get(route('communication.gallery'))->assertOk()->assertSee('Gallery');
    $this->actingAs($this->teacher)->get(route('communication.gallery'))->assertOk();

    // A role the school set up without the Gallery tick.
    $role = Role::create(['code' => 'no_gallery', 'name' => 'No gallery', 'scope' => 'staff', 'abilities_configured_at' => now()]);
    RoleAbility::query()->create(['role_id' => $role->id, 'ability' => 'students.view']);
    app(RoleAbilities::class)->forget();

    $this->actingAs(User::factory()->create(['role_id' => $role->id]))
        ->get(route('communication.gallery'))->assertForbidden();
});

it('is in the Front desk menu, not under Communication', function () {
    $entry = collect(Menu::sections()[__('Front desk')])->firstWhere('route', 'communication.gallery');
    expect(collect(Menu::sections()[__('Communication')])->pluck('route'))->not->toContain('communication.gallery');

    expect($entry)->not->toBeNull()
        ->and($entry['ability'])->toBe('gallery.view')
        ->and($entry['ready'])->toBeTrue();
});

it('is closed and hidden when the licence has no gallery module', function () {
    License::fake(new LicenseState(
        reason: null,
        modules: array_values(array_diff(LicenseModules::CODES, ['gallery'])),
        catalogue: LicenseModules::CODES,
    ));
    app(RoleAbilities::class)->forget();

    $this->actingAs($this->admin)->get(route('communication.gallery'))->assertForbidden();
    $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()
        ->assertDontSee(route('communication.gallery'), false);
});

it('shows New post, Edit and Remove only to gallery.manage', function () {
    $post = galleryVideoPost($this->admin);

    Livewire::actingAs($this->teacher)->test(Gallery::class)
        ->assertSee('Sports day')
        ->assertDontSee('New post')
        ->call('view', $post->id)
        ->assertSee('Save')
        ->assertDontSee('Remove post');

    // And the actions themselves refuse.
    Livewire::actingAs($this->teacher)->test(Gallery::class)->call('create')->assertForbidden();
    Livewire::actingAs($this->teacher)->test(Gallery::class)->call('askRemove', $post->id)->assertForbidden();

    Livewire::actingAs($this->admin)->test(Gallery::class)
        ->assertSee('New post')
        ->call('view', $post->id)
        ->assertSee('Remove post')
        ->assertSee('Edit');
});

it('creates a photo post from the drawer, in the order the photos were put', function () {
    $component = Livewire::actingAs($this->admin)->test(Gallery::class)
        ->call('create')
        ->assertSet('form.kind', 'photos')
        ->assertSet('form.posted_at', now()->toDateString())
        ->set('uploads', [
            UploadedFile::fake()->image('first.jpg', 800, 600),
            UploadedFile::fake()->image('second.png', 600, 800),
            UploadedFile::fake()->image('third.jpg', 400, 400),
        ])
        ->assertHasNoErrors()
        ->assertCount('order', 3);

    // The third photo becomes the cover.
    $component->call('move', 'n3', -1)->call('move', 'n3', -1)->assertSet('order', ['n3', 'n1', 'n2']);

    $component->set('form.title', 'Annual Day 2026')
        ->set('form.caption', 'Annual day rehearsal')
        ->set('form.posted_at', '2026-11-25')
        ->call('savePost')
        ->assertHasNoErrors()
        ->assertSet('editingId', null);

    $post = GalleryPost::query()->with('media')->latest('id')->first();

    expect($post->kind)->toBe('photos')
        ->and($post->title)->toBe('Annual Day 2026')
        ->and($post->caption)->toBe('Annual day rehearsal')
        ->and($post->posted_at->toDateString())->toBe('2026-11-25')
        ->and($post->posted_by)->toBe($this->admin->id)
        ->and($post->media)->toHaveCount(3)
        ->and($post->isGroup())->toBeTrue();

    // 400x400 was picked third and moved first.
    expect($post->media->first()->width)->toBe(400);
});

it('asks for at least one photo and keeps the description to 2000 characters', function () {
    Livewire::actingAs($this->admin)->test(Gallery::class)
        ->call('create')
        ->set('form.caption', str_repeat('a', GalleryService::MAX_CAPTION + 1))
        ->call('savePost')
        ->assertHasErrors(['form.caption']);

    Livewire::actingAs($this->admin)->test(Gallery::class)
        ->call('create')
        ->call('savePost')
        ->assertHasErrors(['photos']);

    expect(GalleryPost::query()->count())->toBe(0);
});

it('creates a video post and shows the video picture once the link is checked', function () {
    Livewire::actingAs($this->admin)->test(Gallery::class)
        ->call('create')
        ->call('setKind', 'video')
        ->set('form.youtube_url', 'not a link')
        ->assertHasErrors(['form.youtube_url'])
        ->set('form.youtube_url', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=10s')
        ->assertHasNoErrors()
        ->assertSet('youtubeId', 'dQw4w9WgXcQ')
        ->assertSee('i.ytimg.com/vi/dQw4w9WgXcQ', false)
        ->set('form.title', 'Science Fair 2026')
        ->set('form.caption', 'Science fair')
        ->call('savePost')
        ->assertHasNoErrors();

    $post = GalleryPost::query()->with('media')->latest('id')->first();

    expect($post->kind)->toBe('video')
        ->and($post->media->first()->youtube_id)->toBe('dQw4w9WgXcQ')
        ->and($post->title)->toBe('Science Fair 2026')
        ->and($post->caption)->toBe('Science fair');
});

it('edits a post: the description, the date and the photos', function () {
    $post = app(GalleryService::class)->createPhotos($this->admin, [
        UploadedFile::fake()->image('a.jpg', 300, 300),
        UploadedFile::fake()->image('b.jpg', 500, 500),
    ], 'Old words', '2026-11-01');
    [$a, $b] = $post->media->pluck('id')->all();

    Livewire::actingAs($this->admin)->test(Gallery::class)
        ->call('edit', $post->id)
        ->assertSet('form.caption', 'Old words')
        ->assertSet('order', ['m'.$a, 'm'.$b])
        ->call('dropPhoto', 'm'.$a)
        ->set('uploads', [UploadedFile::fake()->image('c.jpg', 700, 700)])
        // The new photo dragged in front of the one kept.
        ->call('reorder', ['n1', 'm'.$b])
        ->set('form.caption', 'New words')
        ->set('form.posted_at', '2026-11-02')
        ->call('savePost')
        ->assertHasNoErrors()
        ->assertSet('viewingId', $post->id);

    $post->refresh()->load('media');

    expect($post->caption)->toBe('New words')
        ->and($post->posted_at->toDateString())->toBe('2026-11-02')
        ->and($post->media->pluck('width')->all())->toBe([700, 500])
        ->and($post->media->pluck('id')->contains($a))->toBeFalse();
});

it('asks before removing and then soft-deletes the post', function () {
    $post = galleryVideoPost($this->admin);

    Livewire::actingAs($this->admin)->test(Gallery::class)
        ->call('view', $post->id)
        ->call('askRemove', $post->id)
        ->assertSet('removingId', $post->id)
        ->assertSee('Remove this post?')
        ->call('cancelRemove')
        ->assertSet('removingId', null);

    expect(GalleryPost::query()->whereKey($post->id)->exists())->toBeTrue();

    Livewire::actingAs($this->admin)->test(Gallery::class)
        ->call('view', $post->id)
        ->call('askRemove', $post->id)
        ->call('confirmRemove')
        ->assertSet('viewingId', null)
        ->assertDontSee('Sports day');

    expect(GalleryPost::query()->whereKey($post->id)->exists())->toBeFalse()
        ->and(GalleryPost::withTrashed()->find($post->id)?->trashed())->toBeTrue();
});

it('shows Edit and Remove on each tile and saves a dragged order - for gallery.manage only', function () {
    $first = galleryVideoPost($this->admin, 'First');
    $second = galleryVideoPost($this->admin, 'Second');

    Livewire::actingAs($this->admin)->test(Gallery::class)
        ->assertSeeHtml('dusk="gallery-tile-edit-'.$second->id.'"')
        ->assertSeeHtml('dusk="gallery-tile-remove-'.$second->id.'"')
        // Drag to reorder (sort-grid.js) on each tile.
        ->assertSeeHtml('sortGrid(')
        ->assertSeeHtml('data-sort-id="'.$second->id.'"')
        ->call('movePosts', [$first->id, $second->id])
        ->assertHasNoErrors()
        ->call('edit', $first->id)
        ->assertSet('editingId', $first->id)
        ->call('closeForm')
        ->call('askRemove', $second->id)
        ->assertSet('removingId', $second->id);

    expect(GalleryPost::query()->newestFirst()->pluck('id')->all())->toBe([$first->id, $second->id]);

    Livewire::actingAs($this->teacher)->test(Gallery::class)
        ->assertDontSeeHtml('dusk="gallery-tile-edit-'.$first->id.'"')
        ->assertDontSeeHtml('data-sort-id=');
    Livewire::actingAs($this->teacher)->test(Gallery::class)->call('movePosts', [$second->id, $first->id])->assertForbidden();

    expect(GalleryPost::query()->newestFirst()->pluck('id')->all())->toBe([$first->id, $second->id]);
});

it('saves and unsaves a post for the person, and lists it under Saved', function () {
    $post = galleryVideoPost($this->admin);
    galleryVideoPost($this->admin, 'Not saved one', '2026-11-21');

    $component = Livewire::actingAs($this->teacher)->test(Gallery::class)
        ->call('view', $post->id)
        ->call('toggleSave', $post->id);

    expect(GallerySave::query()->where('post_id', $post->id)->where('user_id', $this->teacher->id)->exists())->toBeTrue();

    $component->call('closeViewer')->call('showSaved', true)
        ->assertSee('Sports day')
        ->assertDontSee('Not saved one');

    $component->call('toggleSave', $post->id);

    expect(GallerySave::query()->where('post_id', $post->id)->exists())->toBeFalse();
});

it('filters by date and by words', function () {
    galleryVideoPost($this->admin, 'Diwali celebration', '2026-10-20');
    galleryVideoPost($this->admin, 'Sports day', '2026-11-20');

    Livewire::actingAs($this->teacher)->test(Gallery::class)
        ->set('from', '2026-11-01')
        ->assertSee('Sports day')
        ->assertDontSee('Diwali celebration')
        ->set('from', null)
        ->set('search', 'diwali')
        ->assertSee('Diwali celebration')
        ->assertDontSee('Sports day');
});

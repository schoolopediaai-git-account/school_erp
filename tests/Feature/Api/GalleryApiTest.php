<?php

use App\Models\AcademicSession;
use App\Models\Gallery\GalleryMedia;
use App\Models\Gallery\GalleryPost;
use App\Models\Gallery\GallerySave;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Support\Access\Abilities;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\License\LicenseModules;
use App\Support\Lookups\LookupCatalogue;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\LicenseState;
use Laravel\Sanctum\Sanctum;

/*
| /api/v1/gallery (docs/design/gallery-plan.md 4): the feed the Flutter app's
| Gallery tab is built against - newest first, paged, a date filter, each
| person's own save marks - behind the paid `gallery` licence module and
| gallery.view, which every app audience has.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Gallery Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $role = fn (string $code, string $scope = 'staff') => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => $scope]);
    $user = fn (string $code, string $scope = 'staff') => User::factory()->create(['role_id' => $role($code, $scope)->id]);

    $this->principal = $user('principal');
    $this->teacher = $user('teacher');
    $this->parent = $user('parent', 'parent');
    $this->student = $user('student', 'student');

    galleryApiLicence(on: true);
});

function galleryApiForget(): void
{
    app(TeachingScope::class)->forget();
    app(ParentScope::class)->forget();
    app(RoleAbilities::class)->forget();
}

/** A licence with every module, the paid `gallery` add-on on or off. */
function galleryApiLicence(bool $on): void
{
    $all = array_values(array_unique([...LicenseModules::CODES, 'gallery']));

    License::fake(new LicenseState(
        reason: null,
        modules: $on ? $all : array_values(array_diff($all, ['gallery'])),
        catalogue: $all,
    ));
    galleryApiForget();
}

function galleryApiSignIn(User $user): void
{
    Sanctum::actingAs($user, Abilities::for($user));
}

/** A photos post with $photos images, or a video post when $photos is 0. */
function galleryApiPost(string $postedAt, int $photos = 1, ?string $caption = null): GalleryPost
{
    $post = GalleryPost::create([
        'kind' => $photos > 0 ? GalleryPost::KIND_PHOTOS : GalleryPost::KIND_VIDEO,
        'caption' => $caption,
        'posted_by' => 1,
        'posted_at' => $postedAt,
    ]);

    if ($photos === 0) {
        GalleryMedia::create([
            'post_id' => $post->id, 'sort' => 0, 'type' => GalleryMedia::TYPE_YOUTUBE,
            'youtube_id' => 'dQw4w9WgXcQ', 'youtube_url' => 'https://youtu.be/dQw4w9WgXcQ',
        ]);

        return $post;
    }

    for ($i = 0; $i < $photos; $i++) {
        GalleryMedia::create([
            'post_id' => $post->id, 'sort' => $i, 'type' => GalleryMedia::TYPE_IMAGE,
            'path' => "gallery/2026/11/p{$post->id}-{$i}.jpg",
            'thumb_path' => "gallery/2026/11/p{$post->id}-{$i}_thumb.jpg",
            'width' => 1600, 'height' => 1067,
        ]);
    }

    return $post;
}

// ------------------------------------------------------------ the feed

it('gives the feed newest first in the shape the app is built against', function () {
    $older = galleryApiPost('2026-11-10', photos: 3, caption: 'Sports day');
    $video = galleryApiPost('2026-11-20', photos: 0);
    $sameDayLater = galleryApiPost('2026-11-10', photos: 1);

    galleryApiSignIn($this->principal);
    $response = $this->getJson('/api/v1/gallery')->assertOk();

    expect(collect($response->json('data'))->pluck('id')->all())->toBe([$video->id, $sameDayLater->id, $older->id])
        ->and($response->json('meta'))->toMatchArray(['current_page' => 1, 'last_page' => 1, 'per_page' => 12, 'total' => 3]);

    $group = $response->json('data.2');
    expect(array_keys($group))->toBe(['id', 'kind', 'title', 'caption', 'posted_at', 'is_saved', 'is_group', 'school', 'media'])
        ->and($group)->toMatchArray(['kind' => 'photos', 'title' => null, 'caption' => 'Sports day', 'posted_at' => '2026-11-10', 'is_saved' => false, 'is_group' => true])
        ->and($group['school'])->toBe(['name' => 'Gallery Test School', 'logo_url' => null])
        ->and($group['media'])->toHaveCount(3)
        ->and(array_keys($group['media'][0]))->toBe(['id', 'type', 'url', 'thumb_url', 'width', 'height', 'youtube_id', 'youtube_url', 'player_id'])
        ->and($group['media'][0])->toMatchArray(['type' => 'image', 'width' => 1600, 'height' => 1067, 'youtube_id' => null, 'youtube_url' => null])
        ->and($group['media'][0]['url'])->toEndWith('gallery/2026/11/p'.$older->id.'-0.jpg')
        ->and($group['media'][0]['thumb_url'])->toEndWith('_thumb.jpg');

    $clip = $response->json('data.0');
    expect($clip)->toMatchArray(['kind' => 'video', 'caption' => null, 'is_group' => false])
        ->and($clip['media'][0])->toMatchArray([
            'type' => 'youtube',
            'youtube_id' => 'dQw4w9WgXcQ',
            'youtube_url' => 'https://youtu.be/dQw4w9WgXcQ',
            'thumb_url' => 'https://i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg',
            'width' => null, 'height' => null,
        ]);
});

it('pages the feed twelve at a time', function () {
    foreach (range(1, 14) as $day) {
        galleryApiPost(sprintf('2026-11-%02d', $day));
    }

    galleryApiSignIn($this->teacher);

    $first = $this->getJson('/api/v1/gallery')->assertOk();
    expect($first->json('data'))->toHaveCount(12)
        ->and($first->json('meta'))->toMatchArray(['current_page' => 1, 'last_page' => 2, 'per_page' => 12, 'total' => 14])
        ->and($first->json('data.0.posted_at'))->toBe('2026-11-14');

    $second = $this->getJson('/api/v1/gallery?page=2')->assertOk();
    expect(collect($second->json('data'))->pluck('posted_at')->all())->toBe(['2026-11-02', '2026-11-01'])
        ->and($second->json('meta.current_page'))->toBe(2);
});

it('filters the feed by date, both ends included, and checks the dates', function () {
    galleryApiPost('2026-10-31');
    $first = galleryApiPost('2026-11-01');
    $last = galleryApiPost('2026-11-30');
    galleryApiPost('2026-12-01');

    galleryApiSignIn($this->principal);

    expect(collect($this->getJson('/api/v1/gallery?from=2026-11-01&to=2026-11-30')->assertOk()->json('data'))->pluck('id')->all())
        ->toBe([$last->id, $first->id])
        ->and($this->getJson('/api/v1/gallery?from=2026-12-01')->assertOk()->json('meta.total'))->toBe(1)
        ->and($this->getJson('/api/v1/gallery?to=2026-10-31')->assertOk()->json('meta.total'))->toBe(1);

    $this->getJson('/api/v1/gallery?from=2026-11-30&to=2026-11-01')->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    $this->getJson('/api/v1/gallery?from=01-11-2026')->assertStatus(422);
    $this->getJson('/api/v1/gallery?to=2026-13-01')->assertStatus(422);
});

it('never shows a removed post, and answers 404 when saving or unsaving it', function () {
    $kept = galleryApiPost('2026-11-10');
    $removed = galleryApiPost('2026-11-11');
    $removed->delete();

    galleryApiSignIn($this->parent);

    expect(collect($this->getJson('/api/v1/gallery')->assertOk()->json('data'))->pluck('id')->all())->toBe([$kept->id]);

    $this->postJson('/api/v1/gallery/'.$removed->id.'/save')->assertNotFound()->assertJsonPath('code', 'not_found');
    $this->deleteJson('/api/v1/gallery/'.$removed->id.'/save')->assertNotFound();
    $this->postJson('/api/v1/gallery/999999/save')->assertNotFound();
});

// ------------------------------------------------------------ saving

it('saves and unsaves a post, and doing either twice is not an error', function () {
    $post = galleryApiPost('2026-11-10', photos: 2);
    galleryApiSignIn($this->student);

    $this->postJson('/api/v1/gallery/'.$post->id.'/save')->assertOk()
        ->assertJsonPath('data.id', $post->id)
        ->assertJsonPath('data.is_saved', true)
        ->assertJsonPath('data.is_group', true);
    $this->postJson('/api/v1/gallery/'.$post->id.'/save')->assertOk()->assertJsonPath('data.is_saved', true);

    expect(GallerySave::query()->where('post_id', $post->id)->where('user_id', $this->student->id)->count())->toBe(1)
        ->and($this->getJson('/api/v1/gallery')->json('data.0.is_saved'))->toBeTrue();

    $this->deleteJson('/api/v1/gallery/'.$post->id.'/save')->assertOk()->assertJsonPath('data.is_saved', false);
    $this->deleteJson('/api/v1/gallery/'.$post->id.'/save')->assertOk()->assertJsonPath('data.is_saved', false);

    expect(GallerySave::query()->where('post_id', $post->id)->count())->toBe(0)
        ->and($this->getJson('/api/v1/gallery')->json('data.0.is_saved'))->toBeFalse();
});

it('keeps each person’s saves their own: is_saved and the saved list', function () {
    $mine = galleryApiPost('2026-11-10');
    $theirs = galleryApiPost('2026-11-12');
    $both = galleryApiPost('2026-11-11');

    galleryApiSignIn($this->parent);
    $this->postJson('/api/v1/gallery/'.$mine->id.'/save')->assertOk();
    $this->postJson('/api/v1/gallery/'.$both->id.'/save')->assertOk();

    galleryApiSignIn($this->teacher);
    $this->postJson('/api/v1/gallery/'.$theirs->id.'/save')->assertOk();
    $this->postJson('/api/v1/gallery/'.$both->id.'/save')->assertOk();

    galleryApiSignIn($this->parent);
    $feed = collect($this->getJson('/api/v1/gallery')->assertOk()->json('data'))->pluck('is_saved', 'id');
    expect($feed->all())->toBe([$theirs->id => false, $both->id => true, $mine->id => true]);

    $saved = $this->getJson('/api/v1/gallery/saved')->assertOk();
    expect(collect($saved->json('data'))->pluck('id')->all())->toBe([$both->id, $mine->id])
        ->and(collect($saved->json('data'))->pluck('is_saved')->unique()->all())->toBe([true])
        ->and($saved->json('meta'))->toMatchArray(['current_page' => 1, 'total' => 2]);

    // The saved list takes the same date filter as the feed.
    expect(collect($this->getJson('/api/v1/gallery/saved?from=2026-11-11&to=2026-11-11')->assertOk()->json('data'))->pluck('id')->all())
        ->toBe([$both->id]);
    $this->getJson('/api/v1/gallery/saved?from=2026-11-12&to=2026-11-10')->assertStatus(422);

    galleryApiSignIn($this->teacher);
    expect(collect($this->getJson('/api/v1/gallery/saved')->assertOk()->json('data'))->pluck('id')->all())
        ->toBe([$theirs->id, $both->id]);

    // A saved post that is later removed leaves the saved list too.
    $theirs->delete();
    expect(collect($this->getJson('/api/v1/gallery/saved')->json('data'))->pluck('id')->all())->toBe([$both->id]);

    // Somebody who saved nothing has an empty list.
    galleryApiSignIn($this->principal);
    $this->getJson('/api/v1/gallery/saved')->assertOk()->assertJsonPath('meta.total', 0);
});

// ------------------------------------------------------------ who, and the licence

it('lets every app audience in: parent, student and staff all carry gallery.view', function () {
    $post = galleryApiPost('2026-11-10');

    foreach ([$this->parent, $this->student, $this->teacher, $this->principal] as $user) {
        expect(Abilities::for($user))->toContain('gallery.view');

        galleryApiSignIn($user);
        $this->getJson('/api/v1/gallery')->assertOk()->assertJsonPath('data.0.id', $post->id);
        expect($this->getJson('/api/v1/auth/me')->json('data.abilities'))->toContain('gallery.view');
    }
});

it('answers 403 module_disabled with the gallery module off, and /auth/me drops gallery.view', function () {
    $post = galleryApiPost('2026-11-10');
    galleryApiLicence(on: false);

    Sanctum::actingAs($this->parent, ['gallery.view']);

    $this->getJson('/api/v1/gallery')->assertForbidden()
        ->assertJson(['code' => 'module_disabled', 'details' => ['module' => 'gallery']]);
    $this->getJson('/api/v1/gallery/saved')->assertForbidden()->assertJsonPath('code', 'module_disabled');
    $this->postJson('/api/v1/gallery/'.$post->id.'/save')->assertForbidden()->assertJsonPath('code', 'module_disabled');
    $this->deleteJson('/api/v1/gallery/'.$post->id.'/save')->assertForbidden()->assertJsonPath('code', 'module_disabled');

    // The app's module flag: the tab shows only while abilities hold gallery.view.
    galleryApiSignIn($this->parent);
    expect($this->getJson('/api/v1/auth/me')->assertOk()->json('data.abilities'))->not->toContain('gallery.view');
});

it('answers 403 missing_ability without gallery.view on the token', function () {
    $post = galleryApiPost('2026-11-10');

    Sanctum::actingAs($this->principal, ['dashboard.view']);
    $this->getJson('/api/v1/gallery')->assertForbidden()->assertJsonPath('code', 'missing_ability');
    $this->getJson('/api/v1/gallery/saved')->assertForbidden()->assertJsonPath('code', 'missing_ability');
    $this->postJson('/api/v1/gallery/'.$post->id.'/save')->assertForbidden()->assertJsonPath('code', 'missing_ability');

    Sanctum::actingAs($this->parent, ['notices.view']);
    $this->getJson('/api/v1/gallery')->assertForbidden()->assertJsonPath('code', 'missing_ability');
});

it('turns down a caller without a token', function () {
    $this->getJson('/api/v1/gallery')->assertUnauthorized();
});

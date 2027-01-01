<?php

use App\Models\Device;
use App\Models\Gallery\GalleryMedia;
use App\Models\Gallery\GalleryPost;
use App\Models\Gallery\GallerySave;
use App\Models\MediaServerSetting;
use App\Models\Role;
use App\Models\User;
use App\Services\Gallery\GalleryService;
use App\Support\Access\RoleAbilities;
use App\Support\Push\Push;
use App\Support\Push\PushMessage;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/*
| GalleryService (docs/design/gallery-plan.md): photos and YouTube posts, the
| checks on them, changing and removing a post, the save marks, the feed with
| its date filter, the rows on the `gallery` connection, and the push to every
| app user on a new post.
*/

/** A Push that is on and keeps what it was handed instead of calling Firebase. */
class GalleryTestPush extends Push
{
    /** @var list<PushMessage> */
    public array $sent = [];

    public function enabled(): bool
    {
        return true;
    }

    public function queue(array $messages): void
    {
        array_push($this->sent, ...$messages);
    }
}

beforeEach(function () {
    // YouTube's oEmbed (the video's shape): never the real internet in a test.
    Http::fake(['www.youtube.com/oembed*' => Http::response(['width' => 200, 'height' => 113])]);
    Storage::fake('public');

    $role = fn (string $code, string $scope = 'staff') => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => $scope]);
    $this->admin = User::factory()->create(['role_id' => $role('admin')->id]);
    $this->teacher = User::factory()->create(['role_id' => $role('teacher')->id]);
    $this->parent = User::factory()->create(['role_id' => $role('parent', 'parent')->id]);
    app(RoleAbilities::class)->forget();

    $this->push = new GalleryTestPush;
    app()->instance(Push::class, $this->push);
    app()->forgetInstance(GalleryService::class);
    $this->gallery = app(GalleryService::class);

    $this->photo = fn (string $name = 'a.jpg', int $w = 2400, int $h = 1200) => UploadedFile::fake()->image($name, $w, $h);
});

/** The validation message keys a call fails with. */
function galleryErrors(Closure $call): array
{
    try {
        $call();
    } catch (ValidationException $e) {
        return array_keys($e->errors());
    }

    return [];
}

it('makes a single photo post, resized to 1600px WebP with a square WebP thumbnail on the public disk', function () {
    $post = $this->gallery->createPhotos($this->admin, [($this->photo)('one.jpg', 3200, 1600)], '  Annual day  ', '2026-11-20');

    expect($post->kind)->toBe(GalleryPost::KIND_PHOTOS)
        ->and($post->caption)->toBe('Annual day')
        ->and($post->posted_by)->toBe($this->admin->id)
        ->and($post->posted_at->toDateString())->toBe('2026-11-20')
        ->and($post->isGroup())->toBeFalse()
        ->and($post->media)->toHaveCount(1);

    /** @var GalleryMedia $media */
    $media = $post->media->first();

    expect($media->type)->toBe(GalleryMedia::TYPE_IMAGE)
        ->and($media->width)->toBe(1600)
        ->and($media->height)->toBe(800)
        ->and($media->path)->toMatch('#^gallery/\d{4}/\d{2}/[0-9a-f-]{36}\.webp$#')
        ->and($media->thumb_path)->toBe(str_replace('.webp', '_thumb.webp', $media->path))
        ->and($media->url())->toEndWith($media->path)
        ->and($media->thumbUrl())->toContain('_thumb.webp');

    Storage::disk('public')->assertExists([$media->path, $media->thumb_path]);
    expect(getimagesizefromstring(Storage::disk('public')->get($media->path))['mime'])->toBe('image/webp');

    $thumb = getimagesizefromstring(Storage::disk('public')->get($media->thumb_path));
    expect([$thumb[0], $thumb[1]])->toBe([480, 480])
        ->and($thumb['mime'])->toBe('image/webp');
});

it('makes a slider post of many photos in the order given, PNG and WebP too', function () {
    $files = [($this->photo)('1.jpg'), ($this->photo)('2.png', 800, 600), ($this->photo)('3.jpg', 500, 900)];
    $post = $this->gallery->createPhotos($this->admin, $files, null, '2026-11-21');

    expect($post->isGroup())->toBeTrue()
        ->and($post->caption)->toBeNull()
        ->and($post->media->pluck('sort')->all())->toBe([0, 1, 2])
        // A small photo is never blown up.
        ->and([$post->media[1]->width, $post->media[1]->height])->toBe([800, 600])
        ->and([$post->media[2]->width, $post->media[2]->height])->toBe([500, 900]);
});

it('refuses 11 photos, no photo, a PDF, a too long caption and a bad date - writing nothing', function () {
    $eleven = array_map(fn ($i) => ($this->photo)("p{$i}.jpg", 50, 50), range(1, 11));

    expect(galleryErrors(fn () => $this->gallery->createPhotos($this->admin, $eleven, null, '2026-11-20')))->toBe(['photos'])
        ->and(galleryErrors(fn () => $this->gallery->createPhotos($this->admin, [], null, '2026-11-20')))->toBe(['photos'])
        ->and(galleryErrors(fn () => $this->gallery->createPhotos($this->admin, [UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')], null, '2026-11-20')))->toBe(['photos.0'])
        ->and(galleryErrors(fn () => $this->gallery->createPhotos($this->admin, [($this->photo)()], str_repeat('a', GalleryService::MAX_CAPTION + 1), '2026-11-20')))->toBe(['caption'])
        ->and(galleryErrors(fn () => $this->gallery->createPhotos($this->admin, [($this->photo)()], null, '2026-02-30')))->toBe(['posted_at'])
        ->and(galleryErrors(fn () => $this->gallery->createPhotos($this->admin, [($this->photo)()], null, '2026-11-20', str_repeat('t', GalleryService::MAX_TITLE + 1))))->toBe(['title'])
        ->and(MediaServerSetting::current()->photoMb())->toBe(2)
        ->and(galleryErrors(fn () => $this->gallery->createPhotos($this->admin, [UploadedFile::fake()->image('big.jpg', 10, 10)->size(2049)], null, '2026-11-20')))->toBe(['photos.0']);

    // Ten is fine.
    $ten = array_map(fn ($i) => ($this->photo)("t{$i}.jpg", 50, 50), range(1, 10));
    expect($this->gallery->createPhotos($this->admin, $ten, null, '2026-11-20')->media)->toHaveCount(10);

    expect(GalleryPost::query()->count())->toBe(1)
        ->and(Storage::disk('public')->allFiles('gallery'))->toHaveCount(20);
});

it('makes a YouTube video post from any usual link, and refuses a link without a video', function () {
    $post = $this->gallery->createVideo($this->admin, 'https://m.youtube.com/watch?feature=share&v=dQw4w9WgXcQ&t=10', 'Sports day', '2026-11-22');
    $media = $post->media->first();

    expect($post->kind)->toBe(GalleryPost::KIND_VIDEO)
        ->and($post->isGroup())->toBeFalse()
        ->and($media->type)->toBe(GalleryMedia::TYPE_YOUTUBE)
        ->and($media->youtube_id)->toBe('dQw4w9WgXcQ')
        ->and($media->youtube_url)->toBe('https://m.youtube.com/watch?feature=share&v=dQw4w9WgXcQ&t=10')
        ->and($media->url())->toBe('https://www.youtube.com/watch?v=dQw4w9WgXcQ')
        ->and($media->thumbUrl())->toBe('https://i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg');

    foreach (['https://vimeo.com/123456', 'https://www.youtube.com/channel/UC123', 'not a link', 'https://youtu.be/short'] as $bad) {
        expect(galleryErrors(fn () => $this->gallery->createVideo($this->admin, $bad, null, '2026-11-22')))->toBe(['youtube_url']);
    }

    expect(GalleryPost::query()->count())->toBe(1);
});

it('changes a photos post: reorders, drops (deleting its files) and adds, 1 to 10 in all', function () {
    $post = $this->gallery->createPhotos($this->admin, [($this->photo)('1.jpg', 60, 60), ($this->photo)('2.jpg', 60, 60), ($this->photo)('3.jpg', 60, 60)], 'Old', '2026-11-20');
    [$one, $two, $three] = $post->media->all();

    $post = $this->gallery->updatePost($post, 'New words', '2026-11-19', [$three->id, $one->id], [($this->photo)('4.jpg', 60, 60)]);

    expect($post->caption)->toBe('New words')
        ->and($post->posted_at->toDateString())->toBe('2026-11-19')
        ->and($post->media->pluck('id')->take(2)->all())->toBe([$three->id, $one->id])
        ->and($post->media->pluck('sort')->all())->toBe([0, 1, 2])
        ->and($post->media)->toHaveCount(3)
        ->and(GalleryMedia::query()->find($two->id))->toBeNull();

    Storage::disk('public')->assertMissing([$two->path, $two->thumb_path]);
    Storage::disk('public')->assertExists([$one->path, $three->path, $post->media[2]->path]);

    // Null keeps every photo as it is; dropping all, or going past ten, is refused.
    expect($this->gallery->updatePost($post, null, '2026-11-19')->media)->toHaveCount(3)
        ->and(galleryErrors(fn () => $this->gallery->updatePost($post, null, '2026-11-19', [])))->toBe(['photos'])
        ->and(galleryErrors(fn () => $this->gallery->updatePost($post, null, '2026-11-19', null, array_map(fn ($i) => ($this->photo)("n{$i}.jpg", 20, 20), range(1, 8)))))->toBe(['photos'])
        // A photo id of another post is never taken.
        ->and(galleryErrors(fn () => $this->gallery->updatePost($post, null, '2026-11-19', [999999])))->toBe(['media']);
});

it('changes a video post link, and keeps it when no link is given', function () {
    $post = $this->gallery->createVideo($this->admin, 'https://youtu.be/dQw4w9WgXcQ', null, '2026-11-20');

    $post = $this->gallery->updatePost($post, 'Now with words', '2026-11-20');
    expect($post->media->first()->youtube_id)->toBe('dQw4w9WgXcQ');

    $post = $this->gallery->updatePost($post, 'Now with words', '2026-11-20', youtubeUrl: 'https://www.youtube.com/shorts/abcDEF12345');
    expect($post->media)->toHaveCount(1)
        ->and($post->media->first()->youtube_id)->toBe('abcDEF12345')
        ->and(galleryErrors(fn () => $this->gallery->updatePost($post, null, '2026-11-20', youtubeUrl: 'https://example.com')))->toBe(['youtube_url']);
});

it('keeps the video shape from YouTube - a Short tall, a normal video wide - and guesses from the link when YouTube does not answer', function () {
    // A fresh fake: the catch-all from beforeEach would answer first.
    Http::swap(new Factory);
    Http::fake([
        'www.youtube.com/oembed*Mjbr_4QUYNo*' => Http::response(['width' => 113, 'height' => 200]),
        'www.youtube.com/oembed*dQw4w9WgXcQ*' => Http::response(['width' => 200, 'height' => 113]),
        'www.youtube.com/oembed*' => Http::response('', 500),
    ]);

    $short = $this->gallery->createVideo($this->admin, 'https://youtube.com/shorts/Mjbr_4QUYNo?si=x', null, '2026-11-20')->media->first();
    $wide = $this->gallery->createVideo($this->admin, 'https://youtu.be/dQw4w9WgXcQ', null, '2026-11-20')->media->first();
    $guessShort = $this->gallery->createVideo($this->admin, 'https://www.youtube.com/shorts/abcDEF12345', null, '2026-11-20')->media->first();
    $guessWide = $this->gallery->createVideo($this->admin, 'https://www.youtube.com/watch?v=abcDEF12345', null, '2026-11-20')->media->first();

    expect([$short->width, $short->height])->toBe([113, 200])
        ->and([$wide->width, $wide->height])->toBe([200, 113])
        ->and([$guessShort->width, $guessShort->height])->toBe([1080, 1920])
        ->and([$guessWide->width, $guessWide->height])->toBe([1920, 1080]);

    // Always asked as a Short, so a Short pasted as a watch link is tall too.
    Http::assertSent(fn ($request) => str_contains(urldecode($request->url()), 'youtube.com/shorts/dQw4w9WgXcQ'));

    // A new link on edit takes the new video's shape.
    $post = GalleryPost::query()->findOrFail($wide->post_id);
    $media = $this->gallery->updatePost($post, null, '2026-11-20', youtubeUrl: 'https://youtube.com/shorts/Mjbr_4QUYNo')->media->first();
    expect([$media->width, $media->height])->toBe([113, 200]);
});

it('keeps an optional title on photo and video posts, left alone unless one is given, and searches it', function () {
    $photos = $this->gallery->createPhotos($this->admin, [($this->photo)('1.jpg', 60, 60)], null, '2026-11-20', '  Annual   Sports Day  ');
    $video = $this->gallery->createVideo($this->admin, 'https://youtu.be/dQw4w9WgXcQ', 'Relay race', '2026-11-21', 'Sports Day video');
    $plain = $this->gallery->createVideo($this->admin, 'https://youtu.be/dQw4w9WgXcQ', 'No title here', '2026-11-22');

    expect($photos->title)->toBe('Annual Sports Day')
        ->and($video->title)->toBe('Sports Day video')
        ->and($plain->title)->toBeNull();

    // No title given: the title stays (the screen's second, reorder-only call).
    $photos = $this->gallery->updatePost($photos, 'Words', '2026-11-20');
    expect($photos->title)->toBe('Annual Sports Day');

    $photos = $this->gallery->updatePost($photos, 'Words', '2026-11-20', title: 'Sports Day 2026');
    expect($photos->title)->toBe('Sports Day 2026');

    $photos = $this->gallery->updatePost($photos, 'Words', '2026-11-20', title: '');
    expect($photos->title)->toBeNull();

    $video = $this->gallery->updatePost($video, 'Relay race', '2026-11-21', title: 'Relay final');
    expect($video->title)->toBe('Relay final')
        ->and(collect($this->gallery->feed($this->teacher, null, null, 'relay final')->items())->pluck('id')->all())->toBe([$video->id]);
});

it('puts a new post on top and reorders the posts on the screen among themselves', function () {
    $a = $this->gallery->createVideo($this->admin, 'https://youtu.be/dQw4w9WgXcQ', 'A', '2026-11-25');
    $b = $this->gallery->createVideo($this->admin, 'https://youtu.be/dQw4w9WgXcQ', 'B', '2026-11-01');
    $c = $this->gallery->createVideo($this->admin, 'https://youtu.be/dQw4w9WgXcQ', 'C', '2026-11-10');
    $d = $this->gallery->createVideo($this->admin, 'https://youtu.be/dQw4w9WgXcQ', 'D', '2026-11-05');

    $ids = fn () => collect($this->gallery->feed($this->teacher, null, null)->items())->pluck('id')->all();

    // The newest post is on top, whatever its date.
    expect($ids())->toBe([$d->id, $c->id, $b->id, $a->id]);

    // Drag A to the top.
    $this->gallery->reorderPosts([$a->id, $d->id, $c->id, $b->id]);
    expect($ids())->toBe([$a->id, $d->id, $c->id, $b->id]);

    // Only the posts shown (one date range) swap; the others keep their place.
    $this->gallery->reorderPosts([$b->id, $c->id]);
    expect($ids())->toBe([$a->id, $d->id, $b->id, $c->id]);

    // A removed post in the list refuses the whole move.
    $c->delete();
    expect(galleryErrors(fn () => $this->gallery->reorderPosts([$c->id, $b->id])))->toBe(['order'])
        ->and($ids())->toBe([$a->id, $d->id, $b->id]);

    // A new post still starts on top.
    $e = $this->gallery->createVideo($this->admin, 'https://youtu.be/dQw4w9WgXcQ', 'E', '2026-10-01');
    expect($ids()[0])->toBe($e->id);
});

it('removes a post as a soft delete: out of the feed, row and files kept', function () {
    $post = $this->gallery->createPhotos($this->admin, [($this->photo)('1.jpg', 60, 60)], null, '2026-11-20');
    $path = $post->media->first()->path;

    $this->gallery->remove($post);

    expect(GalleryPost::query()->find($post->id))->toBeNull()
        ->and(GalleryPost::withTrashed()->find($post->id)?->deleted_at)->not->toBeNull()
        ->and($this->gallery->feed($this->teacher, null, null)->total())->toBe(0);

    Storage::disk('public')->assertExists($path);
});

it('saves and unsaves a post, twice the same as once, private to each user', function () {
    $post = $this->gallery->createVideo($this->admin, 'https://youtu.be/dQw4w9WgXcQ', null, '2026-11-20');

    $this->gallery->save($post, $this->parent);
    $this->gallery->save($post, $this->parent);

    expect(GallerySave::query()->where('post_id', $post->id)->count())->toBe(1)
        ->and($this->gallery->feed($this->parent, null, null)->items()[0]->is_saved)->toBeTrue()
        ->and($this->gallery->feed($this->teacher, null, null)->items()[0]->is_saved)->toBeFalse()
        ->and($this->gallery->feed($this->parent, null, null, savedOnly: true)->total())->toBe(1)
        ->and($this->gallery->feed($this->teacher, null, null, savedOnly: true)->total())->toBe(0);

    $this->gallery->unsave($post, $this->parent);
    $this->gallery->unsave($post, $this->parent);

    expect(GallerySave::query()->count())->toBe(0)
        ->and($this->gallery->feed($this->parent, null, null)->items()[0]->is_saved)->toBeFalse();
});

it('gives the feed newest first, filtered by dates and by words in the caption', function () {
    $old = $this->gallery->createVideo($this->admin, 'https://youtu.be/dQw4w9WgXcQ', 'Science fair', '2026-10-05');
    $mid = $this->gallery->createVideo($this->admin, 'https://youtu.be/dQw4w9WgXcQ', 'Sports day', '2026-11-10');
    $new = $this->gallery->createVideo($this->admin, 'https://youtu.be/dQw4w9WgXcQ', 'Sports prizes', '2026-11-25');
    $sameDay = $this->gallery->createVideo($this->admin, 'https://youtu.be/dQw4w9WgXcQ', 'Later the same day', '2026-11-25');

    $ids = fn ($page) => collect($page->items())->pluck('id')->all();

    expect($ids($this->gallery->feed($this->teacher, null, null)))->toBe([$sameDay->id, $new->id, $mid->id, $old->id])
        ->and($ids($this->gallery->feed($this->teacher, '2026-11-01', '2026-11-24')))->toBe([$mid->id])
        ->and($ids($this->gallery->feed($this->teacher, '2026-11-10', null)))->toBe([$sameDay->id, $new->id, $mid->id])
        ->and($ids($this->gallery->feed($this->teacher, null, '2026-11-10')))->toBe([$mid->id, $old->id])
        ->and($ids($this->gallery->feed($this->teacher, null, null, 'sports')))->toBe([$new->id, $mid->id])
        // A broken date is no filter at all.
        ->and($ids($this->gallery->feed($this->teacher, 'rubbish', '')))->toHaveCount(4);

    $page = $this->gallery->feed($this->teacher, null, null, perPage: 3);
    expect($page->perPage())->toBe(3)
        ->and($page->lastPage())->toBe(2)
        ->and($page->items()[0]->relationLoaded('media'))->toBeTrue();
});

it('writes the posts, media and saves through the gallery connection', function () {
    $main = DB::connection();
    $gallery = DB::connection('gallery');
    $main->flushQueryLog();
    $gallery->flushQueryLog();
    $main->enableQueryLog();
    $gallery->enableQueryLog();

    $post = $this->gallery->createPhotos($this->admin, [($this->photo)('1.jpg', 60, 60)], null, '2026-11-20');
    $this->gallery->save($post, $this->teacher);

    $writes = fn ($connection) => collect($connection->getQueryLog())->pluck('query')
        ->filter(fn (string $sql) => preg_match('/^insert into [`"]?gallery_/i', $sql))->values();

    expect($writes($gallery))->toHaveCount(3)
        ->and($writes($main))->toHaveCount(0)
        ->and($post->getConnectionName())->toBe('gallery')
        ->and((new GalleryMedia)->getConnectionName())->toBe('gallery')
        ->and((new GallerySave)->getConnectionName())->toBe('gallery')
        ->and($post->poster()?->id)->toBe($this->admin->id);
});

it('pushes "New in Gallery" to every app user who may see it, never the poster', function () {
    foreach ([$this->admin, $this->teacher, $this->parent] as $i => $user) {
        Device::create(['user_id' => $user->id, 'token' => 'gallery-tok-'.$i, 'platform' => 'android']);
    }
    // No phone, no push.
    User::factory()->create(['role_id' => $this->teacher->role_id]);

    $post = $this->gallery->createVideo($this->admin, 'https://youtu.be/dQw4w9WgXcQ', null, '2026-11-20');

    expect(collect($this->push->sent)->pluck('userId')->sort()->values()->all())->toBe(collect([$this->teacher->id, $this->parent->id])->sort()->values()->all())
        ->and($this->push->sent[0]->title)->toBe('New in Gallery')
        ->and($this->push->sent[0]->body)->toBe('New video')
        ->and($this->push->sent[0]->route)->toBe(GalleryService::PUSH_ROUTE)
        ->and($this->push->sent[0]->id)->toBe((string) $post->id);

    $this->push->sent = [];
    $this->gallery->createPhotos($this->teacher, [($this->photo)('1.jpg', 60, 60)], str_repeat('Long words ', 20), '2026-11-20');

    expect(collect($this->push->sent)->pluck('userId')->all())->not->toContain($this->teacher->id)
        ->and(mb_strlen($this->push->sent[0]->body))->toBeLessThanOrEqual(83);

    $this->push->sent = [];
    $this->gallery->createPhotos($this->admin, [($this->photo)('1.jpg', 60, 60)], null, '2026-11-20');
    expect($this->push->sent[0]->body)->toBe('New photos');
});

it('still makes the post when the push fails', function () {
    Device::create(['user_id' => $this->teacher->id, 'token' => 'gallery-tok-x', 'platform' => 'android']);

    app()->instance(Push::class, new class extends Push
    {
        public function enabled(): bool
        {
            return true;
        }

        public function queue(array $messages): void
        {
            throw new RuntimeException('Firebase is down');
        }
    });
    app()->forgetInstance(GalleryService::class);

    $post = app(GalleryService::class)->createVideo($this->admin, 'https://youtu.be/dQw4w9WgXcQ', null, '2026-11-20');

    expect($post->exists)->toBeTrue()
        ->and(GalleryPost::query()->count())->toBe(1);
});

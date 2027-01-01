<?php

use App\Livewire\Communication\Gallery;
use App\Models\AcademicSession;
use App\Models\Gallery\GalleryMedia;
use App\Models\Gallery\GalleryPost;
use App\Models\MediaServerSetting;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Services\Gallery\GalleryService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Gallery\Mp4Source;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
| An MP4 as a Gallery video (owner, 2026-12-30): a link to one, or a file up
| to the size set on School details (5 MB at first), beside YouTube. It plays
| on the page and, through the ERP's player page, in the app.
*/

beforeEach(function () {
    Http::preventStrayRequests();
    Http::fake(['www.youtube.com/oembed*' => Http::response(['width' => 200, 'height' => 113])]);
    Storage::fake('public');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'scope' => 'staff'])->id]);
    $this->gallery = app(GalleryService::class);
    $this->mp4 = fn (int $kb = 10, string $name = 'a.mp4') => UploadedFile::fake()
        ->createWithContent($name, "\0\0\0\x18ftypmp42".str_repeat('x', $kb * 1024 - 12));
    $this->link = 'https://media.example.com/sports/day.mp4?v=2';
});

it('keeps an uploaded MP4 with its picture and size, and deletes both when it is replaced', function () {
    $post = $this->gallery->createMp4($this->admin, Mp4Source::upload(($this->mp4)(), UploadedFile::fake()->image('p.jpg', 640, 360), 640, 360), 'Race', '2026-12-20', 'Sports Day');
    $media = $post->media->sole();

    expect($post->kind)->toBe('video')
        ->and($media->only(['type', 'store', 'width', 'height', 'file_url']))->toBe(['type' => 'video', 'store' => 'local', 'width' => 640, 'height' => 360, 'file_url' => null])
        ->and($media->url())->toEndWith('.mp4')
        ->and($media->thumbUrl())->toEndWith('_thumb.webp');
    Storage::disk('public')->assertExists([$media->path, $media->thumb_path]);

    // Words changed only: the video stays.
    expect($this->gallery->updatePost($post, 'New words', '2026-12-20')->media->sole()->path)->toBe($media->path);

    $changed = $this->gallery->updatePost($post, 'Race', '2026-12-20', youtubeUrl: 'https://youtu.be/dQw4w9WgXcQ')->media->sole();
    expect($changed->type)->toBe('youtube')->and($changed->path)->toBeNull();
    Storage::disk('public')->assertMissing([$media->path, $media->thumb_path]);
});

it('takes a link to an MP4, and nothing else as a link', function () {
    $media = $this->gallery->createMp4($this->admin, Mp4Source::link($this->link), null, '2026-12-20')->media->sole();

    expect($media->isLink())->toBeTrue()->and($media->url())->toBe($this->link)->and($media->thumbUrl())->toBeNull();

    foreach (['http://a.com/a.mp4', 'https://a.com/a.mov', 'https://a.com/watch?f=a.mp4', 'https://u:p@a.com/a.mp4', 'javascript:alert(1)//.mp4', ''] as $bad) {
        expect(fn () => $this->gallery->createMp4($this->admin, Mp4Source::link($bad), null, '2026-12-20'))->toThrow(ValidationException::class);
    }
});

it('refuses a file that is not an MP4 or is over the size set on School details', function () {
    $try = fn (UploadedFile $file) => fn () => $this->gallery->createMp4($this->admin, Mp4Source::upload($file), null, '2026-12-20');

    expect($try(UploadedFile::fake()->createWithContent('page.mp4', '<html>hello</html>')))->toThrow(ValidationException::class)
        ->and($try(($this->mp4)(10, 'a.mov')))->toThrow(ValidationException::class)
        ->and($try(($this->mp4)(5121)))->toThrow(ValidationException::class, '5 MB')
        ->and($try(($this->mp4)(5120))())->toBeInstanceOf(GalleryPost::class);

    MediaServerSetting::current()->fill(['video_max_mb' => 1])->save();
    expect($try(($this->mp4)(1025)))->toThrow(ValidationException::class, '1 MB');
});

it('takes a photo up to the size set on School details', function () {
    $photo = UploadedFile::fake()->image('a.jpg', 300, 300)->size(3000);
    $try = fn () => $this->gallery->createPhotos($this->admin, [$photo], null, '2026-12-20');

    expect($try)->toThrow(ValidationException::class, '2 MB');

    MediaServerSetting::current()->fill(['photo_max_mb' => 4])->save();
    expect($try())->toBeInstanceOf(GalleryPost::class);
});

it('posts and changes an MP4 from the form', function () {
    $page = Livewire::actingAs($this->admin)->test(Gallery::class)
        ->call('create')->call('setKind', 'video')
        ->assertSee('Where is the video?')
        ->call('setVideoFrom', 'upload')
        ->assertSee('up to 5 MB')
        ->call('savePost')->assertHasErrors('mp4')
        ->set('mp4', ($this->mp4)())
        ->set('mp4Size', [1080, 1920])
        ->call('savePost')->assertHasNoErrors();

    $post = GalleryPost::sole();
    expect($post->media->sole()->only(['type', 'width', 'height']))->toBe(['type' => 'video', 'width' => 1080, 'height' => 1920]);

    $page->call('view', $post->id)->assertSeeHtml('dusk="gallery-mp4"')
        ->call('edit', $post->id)->assertSet('form.video_from', 'upload')
        ->set('form.caption', 'Only the words')->call('savePost')->assertHasNoErrors()
        ->call('edit', $post->id)->call('setVideoFrom', 'link')
        ->set('form.mp4_url', 'https://a.com/film')->assertHasErrors('form.mp4_url')
        ->set('form.mp4_url', $this->link)->call('savePost')->assertHasNoErrors();

    expect(GalleryMedia::sole()->file_url)->toBe($this->link)
        ->and($post->refresh()->caption)->toBe('Only the words');

    // Back to a file without choosing one: the link is not a file.
    $page->call('edit', $post->id)->assertSet('form.video_from', 'link')
        ->call('setVideoFrom', 'upload')->call('savePost')->assertHasErrors('mp4');
});

it('plays in the app through the player page, only with its token and while it shows', function () {
    $post = $this->gallery->createMp4($this->admin, Mp4Source::link($this->link), null, '2026-12-20');
    Sanctum::actingAs($this->admin, ['*']);

    $media = $this->getJson('/api/v1/gallery')->assertOk()->json('data.0.media.0');
    expect($media['type'])->toBe('video')->and($media['url'])->toBe($this->link)->and($media['player_id'])->toStartWith('file/');

    $page = $this->get('/gallery/player/'.$media['player_id'].'?mute=1&start=3')->assertOk()->assertSee('day.mp4');
    expect($page->headers->get('Content-Security-Policy'))->toContain('media-src https:')->not->toContain('youtube');

    $this->get('/gallery/player/file/'.$media['id'].'/'.str_repeat('a', 32))->assertNotFound();

    $post->update(['show_until' => now()->subDay()->toDateString()]);
    $this->get('/gallery/player/'.$media['player_id'])->assertNotFound();
});

it('sends an MP4 on this server in parts, so it can be moved forward', function () {
    Storage::disk('public')->put('gallery/a.mp4', str_repeat('x', 1000));

    $this->get('/public-files/gallery/a.mp4', ['Range' => 'bytes=0-99'])->assertStatus(206)->assertHeader('Content-Range', 'bytes 0-99/1000');
});

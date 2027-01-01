<?php

use App\Livewire\Settings\MediaServer as MediaServerCard;
use App\Models\AcademicSession;
use App\Models\Gallery\GalleryMedia;
use App\Models\MediaServerSetting;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Services\Gallery\GalleryService;
use App\Support\Context\SchoolContext;
use App\Support\Gallery\Mp4Source;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Media\S3Signature;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
| Settings -> School details -> Gallery files (owner, 2026-12-30): new Gallery
| photos and videos go to this server, Cloudflare R2 or Cloudinary, and each
| file is deleted from where it was put.
*/

beforeEach(function () {
    Http::preventStrayRequests();
    Storage::fake('public');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->super = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->gallery = app(GalleryService::class);
    $this->account = str_repeat('ab', 16);
    $this->r2 = [
        'provider' => 'r2', 'r2_account_id' => $this->account, 'r2_bucket' => 'school-media',
        'r2_access_key_id' => 'TESTKEYID0123456789', 'r2_secret' => 'test-secret', 'r2_public_url' => 'https://pub-1.r2.dev',
    ];
    $this->cloudinary = [
        'provider' => 'cloudinary', 'cloudinary_cloud_name' => 'my-school',
        'cloudinary_api_key' => '123456789012345', 'cloudinary_secret' => 'test-secret',
    ];
    $this->use = fn (array $values) => MediaServerSetting::current()->fill($values)->save();
    $this->photos = fn (int $n = 1) => array_map(fn ($i) => UploadedFile::fake()->image("p{$i}.jpg", 300, 200), range(1, $n));
    $this->fill = function ($page, array $values) {
        foreach ($values as $key => $value) {
            $page->set('form.'.$key, $value);
        }

        return $page;
    };
});

it('signs a request as S3 asks for it', function () {
    // The PUT example of the AWS Signature Version 4 documentation.
    $headers = S3Signature::headers(
        'PUT', 'https://examplebucket.s3.amazonaws.com/test%24file.text', 'Welcome to Amazon S3.',
        'AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'us-east-1',
        new DateTimeImmutable('2013-05-24 00:00:00 UTC'),
        ['date' => 'Fri, 24 May 2013 00:00:00 GMT', 'x-amz-storage-class' => 'REDUCED_REDUNDANCY'],
    );

    expect($headers['Authorization'])->toEndWith('Signature=98ad721746da40c64f1a55b78f14c238d841ea1380cd77a1b5971af0ece108bd');
});

it('sends photos to Cloudflare R2 and deletes them from there, also after moving back', function () {
    Http::fake(['*' => Http::response('')]);
    ($this->use)($this->r2);

    $post = $this->gallery->createPhotos($this->super, ($this->photos)(2), null, '2026-12-20');
    [$first, $second] = $post->media->all();

    expect($first->store)->toBe('r2')
        ->and($first->url())->toBe('https://pub-1.r2.dev/'.$first->path)
        ->and($first->thumbUrl())->toBe('https://pub-1.r2.dev/'.$first->thumb_path)
        ->and(Storage::disk('public')->allFiles())->toBe([]);
    Http::assertSent(fn (Request $r) => $r->method() === 'PUT'
        && $r->url() === "https://{$this->account}.r2.cloudflarestorage.com/school-media/{$first->path}"
        && $r->hasHeader('Content-Type', 'image/webp')
        && str_starts_with($r->header('Authorization')[0], 'AWS4-HMAC-SHA256 Credential=TESTKEYID0123456789/'));

    ($this->use)(['provider' => 'local']);
    $this->gallery->updatePost($post, null, '2026-12-20', [$first->id], ($this->photos)());

    Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), $second->path));
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), $first->path));
    expect(GalleryMedia::query()->pluck('store')->sort()->values()->all())->toBe(['local', 'r2']);
});

it('sends an MP4 to Cloudinary as a video, signed', function () {
    Http::fake(['api.cloudinary.com/*' => fn (Request $r) => Http::response(['secure_url' => 'https://res.cloudinary.com/my-school/'.(str_contains($r->url(), '/video/') ? 'v.mp4' : 'p.webp')])]);
    ($this->use)($this->cloudinary);

    $file = UploadedFile::fake()->createWithContent('a.mp4', "\0\0\0\x18ftypmp42xxxx");
    $media = $this->gallery->createMp4($this->super, Mp4Source::upload($file, ($this->photos)()[0], 640, 360), null, '2026-12-20')->media->sole();

    expect($media->store)->toBe('cloudinary')
        ->and($media->url())->toBe('https://res.cloudinary.com/my-school/v.mp4')
        ->and($media->thumbUrl())->toBe('https://res.cloudinary.com/my-school/p.webp');
    Http::assertSent(function (Request $r) {
        $sent = collect($r->data())->pluck('contents', 'name');

        return $r->url() === 'https://api.cloudinary.com/v1_1/my-school/video/upload'
            && $sent['signature'] === sha1("public_id={$sent['public_id']}&timestamp={$sent['timestamp']}test-secret");
    });
});

it('posts nothing and leaves nothing behind when the media server fails half way', function () {
    $n = 0;
    Http::fake(function (Request $r) use (&$n) {
        return Http::response('', $r->method() === 'PUT' && ++$n === 2 ? 500 : 200);
    });
    ($this->use)($this->r2);

    expect(fn () => $this->gallery->createPhotos($this->super, ($this->photos)(2), null, '2026-12-20'))
        ->toThrow(ValidationException::class, 'Cloudflare R2');
    expect(GalleryMedia::query()->count())->toBe(0);
    expect(Http::recorded(fn (Request $r) => $r->method() === 'DELETE'))->toHaveCount(3);
});

it('checks the details before saving them, and never shows a saved secret', function () {
    $status = 403;
    Http::fake(function (Request $r) use (&$status) {
        return Http::response('', $status);
    });

    $page = ($this->fill)(Livewire::actingAs($this->super)->test(MediaServerCard::class), $this->r2)
        ->call('save')->assertHasErrors('server')->assertSee('refused the keys');
    expect(MediaServerSetting::query()->count())->toBe(0);

    $status = 200;
    $page->call('save')->assertHasNoErrors()->assertSet('form.r2_secret', '')->assertDontSee('test-secret');

    expect(MediaServerSetting::current()->r2_secret)->toBe('test-secret')
        ->and(DB::table('media_server_settings')->value('r2_secret'))->not->toContain('test-secret');

    // Empty keeps the secret; the sizes alone need no check.
    Http::fake();
    $page->set('form.photo_max_mb', 5)->set('form.video_max_mb', 20)->call('save')->assertHasNoErrors();
    expect(MediaServerSetting::current()->only(['photo_max_mb', 'video_max_mb', 'r2_secret']))
        ->toBe(['photo_max_mb' => 5, 'video_max_mb' => 20, 'r2_secret' => 'test-secret']);
});

it('says when the keys work but the bucket is not public', function () {
    Http::fake(['pub-1.r2.dev/*' => Http::response('', 401), '*' => Http::response('')]);

    ($this->fill)(Livewire::actingAs($this->super)->test(MediaServerCard::class), $this->r2)
        ->call('save')->assertHasErrors('server')->assertSee('public access');
});

it('is the super admin’s, and holds the sizes within limits', function () {
    $principal = User::factory()->create(['role_id' => Role::where('code', 'principal')->value('id')]);
    Livewire::actingAs($principal)->test(MediaServerCard::class)->assertForbidden();

    Livewire::actingAs($this->super)->test(MediaServerCard::class)
        ->set('form.photo_max_mb', 11)->set('form.video_max_mb', 51)
        ->call('save')->assertHasErrors(['form.photo_max_mb', 'form.video_max_mb']);
});

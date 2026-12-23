<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\SmartClass\Elibrary\Manage;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Subject;
use App\Models\User;
use App\Services\LoginControlService;
use App\Services\SmartClass\SmartClassSubjects;
use App\Services\SmartClass\SubjectIcons;
use App\Support\Access\ElibraryScope;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
| Subject logo (docs/design/smart-class-elibrary-plan.md 3.3, E14.1): an
| optional JPG, PNG or WebP (never SVG), at most 1 MB, checked by its bytes,
| redrawn to a 256 x 256 WebP on the private disk; "Remove logo"; a replaced
| logo leaves the disk when nothing else points at it; the web icon route
| (404 without a logo - the page draws the flat book itself).
*/

/** A real picture of this type, made with GD. */
function subjectLogo(string $type = 'png', int $w = 60, int $h = 30, string $name = ''): UploadedFile
{
    $image = imagecreatetruecolor($w, $h);
    imagefill($image, 0, 0, (int) imagecolorallocate($image, 200, 40, 40));
    ob_start();
    match ($type) {
        'jpg' => imagejpeg($image),
        'webp' => imagewebp($image),
        default => imagepng($image),
    };

    return UploadedFile::fake()->createWithContent($name !== '' ? $name : 'logo.'.$type, (string) ob_get_clean());
}

/** A PNG of random noise, bigger than 1 MB. */
function bigSubjectLogo(): UploadedFile
{
    $image = imagecreatetruecolor(800, 800);
    mt_srand(7);
    for ($x = 0; $x < 800; $x++) {
        for ($y = 0; $y < 800; $y++) {
            imagesetpixel($image, $x, $y, mt_rand(0, 0xFFFFFF));
        }
    }
    ob_start();
    imagepng($image, null, 0);

    return UploadedFile::fake()->createWithContent('big.png', (string) ob_get_clean());
}

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $role = fn (string $code, string $scope = 'staff') => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => $scope]);
    $this->admin = User::factory()->create(['role_id' => $role('admin')->id]);
    $this->teacher = User::factory()->create(['role_id' => $role('teacher')->id]);
    $this->clerk = User::factory()->create(['role_id' => $role('clerk')->id]);

    app(ParentScope::class)->forget();
    app(ElibraryScope::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->five = ElibraryClass::factory()->create(['name' => 'Class V']);
    $this->maths = Subject::factory()->inClass($this->five)->create(['name' => 'Mathematics', 'colour' => '#1565C0']);
    $this->novel = Subject::factory()->general()->create(['name' => 'Novel']);

    $this->lists = app(SmartClassSubjects::class);
});

// ------------------------------------------------------------- the service

it('keeps a PNG, JPG or WebP logo as a 256 x 256 WebP on the private disk', function (string $type) {
    $this->travelTo(now()->setDate(2026, 11, 16));

    $saved = $this->lists->saveSubject($this->admin, null, ['name' => 'Novel'], $this->novel, subjectLogo($type, 90, 30));

    expect($saved->icon_path)->toStartWith('smartclass/elibrary/subject-icons/2026/11/')->toEndWith('.webp');
    Storage::disk('local')->assertExists($saved->icon_path);
    $info = getimagesizefromstring((string) Storage::disk('local')->get($saved->icon_path));
    expect($info['mime'])->toBe('image/webp')->and($info[0])->toBe(256)->and($info[1])->toBe(256);
    expect(Storage::disk('public')->allFiles())->toBe([]);
})->with(['png', 'jpg', 'webp']);

it('refuses an SVG, a program renamed to .png and a logo over 1 MB', function () {
    $svg = UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
    $svgAsPng = UploadedFile::fake()->createWithContent('logo.png', '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>');
    $exe = UploadedFile::fake()->createWithContent('logo.png', "MZ\x90\x00".str_repeat("\x00", 200).'This program cannot be run in DOS mode');

    foreach ([$svg, $svgAsPng, $exe] as $file) {
        expect(fn () => $this->lists->saveSubject($this->admin, null, ['name' => 'Novel'], $this->novel, $file))
            ->toThrow(DomainRefusal::class, 'is not a JPG, PNG or WebP picture');
    }

    $big = bigSubjectLogo();
    expect($big->getSize())->toBeGreaterThan(SubjectIcons::MAX_BYTES);
    expect(fn () => $this->lists->saveSubject($this->admin, null, ['name' => 'Novel'], $this->novel, $big))
        ->toThrow(DomainRefusal::class, 'A book logo can be at most 1 MB');

    expect($this->novel->fresh()->icon_path)->toBeNull()
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('takes a logo off, and deletes a replaced logo only when no other subject points at it', function () {
    $first = $this->lists->saveSubject($this->admin, null, ['name' => 'Novel'], $this->novel, subjectLogo())->icon_path;

    // Another subject (a copy) shares the first file.
    $this->maths->forceFill(['icon_path' => $first])->save();

    $second = $this->lists->saveSubject($this->admin, null, ['name' => 'Novel'], $this->novel->fresh(), subjectLogo('jpg'))->icon_path;
    expect($second)->not->toBe($first);
    Storage::disk('local')->assertExists($first);   // Mathematics still uses it.

    $this->lists->saveSubject($this->admin, null, ['name' => 'Novel'], $this->novel->fresh(), null, removeLogo: true);
    expect($this->novel->fresh()->icon_path)->toBeNull();
    Storage::disk('local')->assertMissing($second);

    $this->lists->saveSubject($this->admin, $this->five->id, ['name' => 'Mathematics'], $this->maths->fresh(), null, removeLogo: true);
    Storage::disk('local')->assertMissing($first);
});

it('keeps the logo when the subject is saved without touching it', function () {
    $path = $this->lists->saveSubject($this->admin, null, ['name' => 'Novel'], $this->novel, subjectLogo())->icon_path;

    $this->lists->saveSubject($this->admin, null, ['name' => 'Novels', 'colour' => '#AA0000'], $this->novel->fresh());

    expect($this->novel->fresh()->icon_path)->toBe($path);
    Storage::disk('local')->assertExists($path);
});

it('does not let somebody without smartclass.subjects put a logo', function () {
    app(LoginControlService::class)->setAbility($this->teacher, 'smartclass.subjects', false, $this->admin);
    app(RoleAbilities::class)->forget();

    expect(fn () => $this->lists->saveSubject($this->teacher, null, ['name' => 'Novel'], $this->novel, subjectLogo()))
        ->toThrow(HttpException::class);
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

// ------------------------------------------------------------- the drawer

it('uploads, shows and removes a logo in the subject drawer, on both tabs', function () {
    $page = Livewire::actingAs($this->admin)->test(Manage::class)
        ->set('tab', 'general')
        ->call('editSubject', $this->novel->id)
        ->assertSee('Book logo')
        ->assertSee('No logo: a book picture in the book’s colour is shown.')
        ->set('logo', subjectLogo('png'))
        ->assertSee('New logo, kept when you save')
        ->call('saveSubject')
        ->assertHasNoErrors()
        ->assertSet('drawer', null);

    $path = $this->novel->fresh()->icon_path;
    expect($path)->not->toBeNull();
    Storage::disk('local')->assertExists($path);

    $page->call('editSubject', $this->novel->id)
        ->assertSee('Remove logo')
        ->assertSeeHtml(route('smartclass.elibrary.subject-icon', ['subject' => $this->novel->id]))
        ->set('removeLogo', true)
        ->assertSee('Logo taken off when you save')
        ->call('saveSubject')->assertHasNoErrors();

    expect($this->novel->fresh()->icon_path)->toBeNull();
    Storage::disk('local')->assertMissing($path);

    // Class tab: a new subject with a logo.
    Livewire::actingAs($this->admin)->test(Manage::class)
        ->set('tab', 'class')->call('open', 'class', $this->five->id)
        ->call('addSubject')->set('subjectForm.name', 'Science')->set('logo', subjectLogo('webp'))
        ->call('saveSubject')->assertHasNoErrors();

    expect(Subject::query()->where('name', 'Science')->firstOrFail()->icon_path)->toEndWith('.webp');
});

it('shows why a logo is refused, beside the logo box', function () {
    Livewire::actingAs($this->admin)->test(Manage::class)
        ->set('tab', 'general')
        ->call('editSubject', $this->novel->id)
        ->set('logo', UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>'))
        ->call('saveSubject')
        ->assertHasErrors('logo')
        ->assertSet('drawer', 'subject');

    Livewire::actingAs($this->admin)->test(Manage::class)
        ->set('tab', 'general')
        ->call('editSubject', $this->novel->id)
        ->set('logo', bigSubjectLogo())
        ->call('saveSubject')
        ->assertHasErrors('logo');

    // A program renamed to .png gets past the name check, and is stopped by its bytes.
    Livewire::actingAs($this->admin)->test(Manage::class)
        ->set('tab', 'general')
        ->call('editSubject', $this->novel->id)
        ->set('logo', UploadedFile::fake()->createWithContent('logo.png', "MZ\x90\x00".str_repeat("\x00", 200)))
        ->call('saveSubject')
        ->assertHasErrors('logo');

    expect($this->novel->fresh()->icon_path)->toBeNull();
});

it('draws the flat book on the subject rows and cards when there is no logo, and the logo when there is', function () {
    $this->lists->saveSubject($this->admin, $this->five->id, ['name' => 'Mathematics', 'colour' => '#1565C0'], $this->maths, subjectLogo());

    Livewire::actingAs($this->admin)->test(Manage::class)
        ->set('tab', 'general')
        ->assertSeeHtml('viewBox="0 0 64 64"')
        ->assertSeeHtml('var(--color-copper)');   // Novel has no colour.

    Livewire::actingAs($this->admin)->test(Manage::class)
        ->set('tab', 'class')->call('open', 'class', $this->five->id)
        ->assertSeeHtml(route('smartclass.elibrary.subject-icon', ['subject' => $this->maths->id]));
});

// ------------------------------------------------------------- the web route

it('serves the logo on the web to readers and managers; 404 without one; 403 to others', function () {
    $novel = $this->lists->saveSubject($this->admin, null, ['name' => 'Novel'], $this->novel, subjectLogo());
    $url = route('smartclass.elibrary.subject-icon', ['subject' => $novel->id]);

    // The clerk reads only: elibrary.view, no managing tick.
    $set = fn (string $ability, bool $on) => app(LoginControlService::class)->setAbility($this->clerk, $ability, $on, $this->admin);
    $set('elibrary.view', true);
    foreach (['elibrary.manage', 'elibrary.general', 'smartclass.subjects'] as $ability) {
        $set($ability, false);
    }
    app(RoleAbilities::class)->forget();

    $this->get($url)->assertRedirect();   // not signed in

    $response = $this->actingAs($this->admin)->get($url)->assertOk()->assertHeader('Content-Type', 'image/webp');
    expect($response->headers->get('Cache-Control'))->toContain('private');

    $this->actingAs($this->clerk)->get($url)->assertOk();   // a reader

    // No logo: 404 (the page draws the book).
    $this->actingAs($this->admin)->get(route('smartclass.elibrary.subject-icon', ['subject' => $this->maths->id]))->assertNotFound();
    $this->actingAs($this->admin)->get(route('smartclass.elibrary.subject-icon', ['subject' => 999999]))->assertNotFound();

    // A switched-off subject: a reader does not get it, a manager does.
    $novel->forceFill(['is_active' => false])->save();
    $this->actingAs($this->clerk)->get($url)->assertNotFound();
    $this->actingAs($this->admin)->get($url)->assertOk();

    // Somebody with no E-library tick at all.
    $set('elibrary.view', false);
    app(RoleAbilities::class)->forget();
    $this->actingAs($this->clerk)->get($url)->assertForbidden();
});

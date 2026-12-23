<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Communication\NoticeBoard;
use App\Livewire\Communication\Notices;
use App\Models\AcademicSession;
use App\Models\Homework;
use App\Models\Notice;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\User;
use App\Services\NoticeService;
use App\Services\StudentService;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Files\Attachment;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Text\WebLink;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
| A notice's one document and one link (owner, 2026-09-26): "notice ke
| against koi document upload bhi ho sakta hai, and koi URL bhi share ho
| sakta hai". Stored and served the way homework's file is - the same
| Support\Files\Attachment - behind a short-lived signed address.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));
    Storage::fake(config('uploads.disk', 'local'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    $six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $six->sections()->attach($a->id, ['school_id' => $this->school->id, 'is_active' => true]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(TeachingScope::class)->forget();

    $this->notices = app(NoticeService::class);

    $role = fn (string $code) => Role::where('code', $code)->firstOrFail();

    $this->principal = User::factory()->create(['name' => 'The Principal', 'role_id' => $role('principal')->id]);
    $this->teacher = User::factory()->create(['name' => 'Asha', 'role_id' => $role('teacher')->id]);
    Staff::factory()->create([
        'school_id' => $this->school->id, 'user_id' => $this->teacher->id, 'first_name' => 'Asha', 'last_name' => 'Rao',
        'employee_code' => 'EMP-001', 'status' => 'ACTIVE', 'is_teaching' => true, 'role_id' => $role('teacher')->id,
    ]);

    $admin = User::factory()->create(['role_id' => $role('admin')->id]);
    $this->tushar = app(StudentService::class)->admit([
        'admission_date' => now()->toDateString(), 'admission_type_code' => 'NEW',
        'school_class_id' => $six->id, 'section_id' => $a->id,
        'first_name' => 'Tushar', 'last_name' => 'Das', 'dob' => '2016-06-11', 'gender' => 'M',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => 'Subodh Das', 'father_mobile' => '9804349062', 'father_email' => 'subodh@example.com',
        'mother_name' => 'Ranu Das',
        'permanent_address' => '12 Lake Road', 'permanent_city' => 'Kolkata', 'permanent_district' => 'Kolkata',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700029',
        'emergency_name' => 'Subodh Das', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9804349062',
        'status' => 'ACTIVE',
    ], $admin->id);

    $this->parent = User::factory()->create(['name' => 'Subodh Das', 'role_id' => $role('parent')->id]);
    $this->tushar->fresh()->family->father->update(['user_id' => $this->parent->id]);
});

/** Save a notice as the principal, with or without a file. */
function noticeWithFile(array $data = [], ?UploadedFile $file = null, ?Notice $notice = null): Notice
{
    return app(NoticeService::class)->save(array_merge([
        'title' => 'Annual day circular',
        'audience' => 'ALL',
        'publish_on' => '2026-09-09',
    ], $data), $notice, test()->principal->id, $file);
}

function refusalOf(callable $work): DomainRefusal
{
    try {
        $work();
    } catch (DomainRefusal $refusal) {
        return $refusal;
    }

    throw new RuntimeException('Expected a refusal.');
}

// -------------------------------------------------------------- saving

it('saves a PDF and a link, putting https:// in front of a bare address', function () {
    $notice = noticeWithFile(['link_url' => 'forms.gle/annual-day'], UploadedFile::fake()->create('circular.pdf', 240, 'application/pdf'));

    expect($notice->link_url)->toBe('https://forms.gle/annual-day')
        ->and($notice->hasAttachment())->toBeTrue()
        ->and($notice->attachment_name)->toBe('circular.pdf')
        ->and($notice->attachment_mime)->toBe('application/pdf')
        ->and($notice->attachment_bytes)->toBe(240 * 1024)
        ->and($notice->attachmentLabel())->toBe('PDF · 240 KB')
        ->and($notice->attachment_path)->toStartWith('notices/'.$this->school->id.'/')->toEndWith('.pdf');

    Storage::disk($notice->attachment_disk)->assertExists($notice->attachment_path);
});

it('takes a photographed circular as it is, and labels it JPG', function () {
    $notice = noticeWithFile([], UploadedFile::fake()->image('circular.jpeg', 1200, 1600)->size(1229));

    expect($notice->attachment_mime)->toBe('image/jpeg')
        ->and($notice->attachmentIsPhoto())->toBeTrue()
        ->and($notice->attachmentLabel())->toBe('JPG · 1.2 MB')
        ->and($notice->attachment_path)->toEndWith('.jpg');
});

it('accepts PNG and WEBP photos and Word files', function (string $name, string $mime, string $label) {
    $notice = noticeWithFile([], UploadedFile::fake()->create($name, 30, $mime));

    expect($notice->attachmentLabel())->toBe($label);
})->with([
    ['sheet.png', 'image/png', 'PNG · 30 KB'],
    ['sheet.webp', 'image/webp', 'WEBP · 30 KB'],
    ['letter.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'DOCX · 30 KB'],
    ['letter.doc', 'application/msword', 'DOC · 30 KB'],
]);

it('refuses a file of the wrong kind or too large, on the attachment field, and stores nothing', function () {
    $wrong = refusalOf(fn () => noticeWithFile([], UploadedFile::fake()->create('setup.exe', 20, 'application/x-msdownload')));
    expect($wrong->field)->toBe('attachment')->and($wrong->getMessage())->toBe('Attach a PDF, a Word file or a photo.');

    // A renamed file is judged by what it is, not what it is called.
    $renamed = refusalOf(fn () => noticeWithFile([], UploadedFile::fake()->create('circular.pdf', 20, 'application/zip')));
    expect($renamed->field)->toBe('attachment');

    $big = refusalOf(fn () => noticeWithFile([], UploadedFile::fake()->create('big.pdf', 10241, 'application/pdf')));
    expect($big->field)->toBe('attachment')->and($big->getMessage())->toBe('The file is larger than 10 MB.');

    expect(Notice::count())->toBe(0)
        ->and(Storage::disk(config('uploads.disk', 'local'))->allFiles())->toBe([]);
});

it('refuses a link that is not a web address, on the link field', function () {
    $refusal = refusalOf(fn () => noticeWithFile(['link_url' => 'not a link at all']));

    expect($refusal->field)->toBe('link_url')
        ->and($refusal->getMessage())->toBe('That link does not look like a web address.');

    $long = refusalOf(fn () => noticeWithFile(['link_url' => 'https://example.com/'.str_repeat('a', 490)]));
    expect($long->field)->toBe('link_url');
});

it('does not leave a stored file behind when another field is refused', function () {
    refusalOf(fn () => noticeWithFile(['kind' => 'EVENT'], UploadedFile::fake()->create('circular.pdf', 20, 'application/pdf')));

    expect(Storage::disk(config('uploads.disk', 'local'))->allFiles())->toBe([]);
});

it('deletes the old file after a replace, and after a remove', function () {
    $notice = noticeWithFile([], UploadedFile::fake()->create('one.pdf', 20, 'application/pdf'));
    $first = $notice->attachment_path;

    $notice = noticeWithFile([], UploadedFile::fake()->create('two.png', 20, 'image/png'), $notice);
    $second = $notice->attachment_path;

    $disk = Storage::disk(config('uploads.disk', 'local'));
    $disk->assertMissing($first);
    $disk->assertExists($second);
    expect($notice->attachment_name)->toBe('two.png');

    // Saved again without a file: the one there is kept.
    $notice = noticeWithFile(['title' => 'Renamed'], null, $notice);
    expect($notice->attachment_path)->toBe($second);

    $notice = noticeWithFile(['remove_attachment' => true], null, $notice);
    $disk->assertMissing($second);
    expect($notice->hasAttachment())->toBeFalse()
        ->and($notice->attachment_name)->toBeNull()
        ->and($notice->attachmentLabel())->toBeNull();
});

// ------------------------------------------------------------ the file

it('downloads by the signed address, refuses it unsigned, and 404s once the notice is removed', function () {
    $notice = noticeWithFile([], UploadedFile::fake()->create('circular.pdf', 12, 'application/pdf'));
    $url = $this->notices->attachmentUrl($notice);

    expect($url)->toContain('/notice-files/'.$notice->id)->toContain('signature=');

    $this->get($url)->assertOk()->assertDownload('circular.pdf');
    $this->get(route('notice.attachment', $notice))->assertForbidden();

    $this->travel(31)->minutes();
    $this->get($url)->assertForbidden();
    $this->travelBack();
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));

    $url = $this->notices->attachmentUrl($notice);
    $this->notices->delete($notice); // a draft may be removed
    $this->get($url)->assertNotFound();

    expect($this->notices->attachmentUrl(noticeWithFile(['title' => 'Plain'])))->toBeNull();
});

// ------------------------------------------------------------- the API

it('sends link_url and the attachment on /notices and /notices/{id}', function () {
    $notice = $this->notices->publish(noticeWithFile(
        ['link_url' => 'https://example.com/form'],
        UploadedFile::fake()->create('circular.pdf', 240, 'application/pdf'),
    ), $this->principal->id);
    $plain = $this->notices->publish(noticeWithFile(['title' => 'No file']), $this->principal->id);

    Sanctum::actingAs($this->teacher, ['notices.view']);

    $list = collect($this->getJson('/api/v1/notices')->assertOk()->json('data'))->keyBy('id');
    $one = $this->getJson('/api/v1/notices/'.$notice->id)->assertOk()->json('data');

    foreach ([$list[$notice->id], $one] as $data) {
        expect($data['link_url'])->toBe('https://example.com/form')
            ->and(array_keys($data['attachment']))->toBe(['name', 'mime', 'bytes', 'label', 'url'])
            ->and($data['attachment']['name'])->toBe('circular.pdf')
            ->and($data['attachment']['mime'])->toBe('application/pdf')
            ->and($data['attachment']['bytes'])->toBe(240 * 1024)
            ->and($data['attachment']['label'])->toBe('PDF · 240 KB')
            ->and($data['attachment']['url'])->toContain('/notice-files/'.$notice->id)->toContain('signature=');
    }

    // Null rather than absent.
    expect($list[$plain->id])->toHaveKey('link_url')->toHaveKey('attachment')
        ->and($list[$plain->id]['link_url'])->toBeNull()
        ->and($list[$plain->id]['attachment'])->toBeNull();

    $this->get($one['attachment']['url'])->assertOk()->assertDownload('circular.pdf');
});

it('gives a parent reading a notice for their child the file', function () {
    $notice = $this->notices->publish(noticeWithFile([
        'audience' => Notice::CUSTOM,
        'recipients' => ['students' => [$this->tushar->id]],
    ], UploadedFile::fake()->image('trip.jpg')), $this->principal->id);

    Sanctum::actingAs($this->parent, ['notices.view']);

    $url = $this->getJson('/api/v1/notices/'.$notice->id)->assertOk()->json('data.attachment.url');
    expect($this->getJson('/api/v1/notices')->json('data.0.attachment.label'))->toStartWith('JPG · ');

    $this->get($url)->assertOk()->assertDownload('trip.jpg');
});

// ----------------------------------------------------------- the screens

it('uploads a document and a link from the board form, and lists them', function () {
    Livewire::actingAs($this->principal)->test(NoticeBoard::class)
        ->call('compose')
        ->set('form.title', 'Annual day')
        ->set('form.link_url', 'example.com/rsvp')
        ->set('attachment', UploadedFile::fake()->create('annual-day.pdf', 120, 'application/pdf'))
        ->call('saveAndPublish')
        ->assertHasNoErrors()
        ->assertSee('PDF · 120 KB')
        ->assertSee('/notice-files/', false);

    $notice = Notice::sole();
    expect($notice->link_url)->toBe('https://example.com/rsvp')
        ->and($notice->attachment_name)->toBe('annual-day.pdf')
        ->and($notice->isPublished())->toBeTrue();
});

it('refuses a wrong file on the board form under the file box', function () {
    Livewire::actingAs($this->principal)->test(NoticeBoard::class)
        ->call('compose')
        ->set('form.title', 'Annual day')
        ->set('attachment', UploadedFile::fake()->create('setup.exe', 20, 'application/x-msdownload'))
        ->assertHasErrors(['attachment'])
        ->call('save')
        ->assertHasErrors(['attachment']);

    expect(Notice::count())->toBe(0);
});

it('refuses a bad link on the board form under the link box', function () {
    Livewire::actingAs($this->principal)->test(NoticeBoard::class)
        ->call('compose')
        ->set('form.title', 'Annual day')
        ->set('form.link_url', 'not a link')
        ->call('save')
        ->assertHasErrors(['form.link_url']);
});

it('shows the current file when editing, and removes it on save only', function () {
    $notice = noticeWithFile([], UploadedFile::fake()->create('one.pdf', 20, 'application/pdf'));
    $path = $notice->attachment_path;

    $screen = Livewire::actingAs($this->principal)->test(NoticeBoard::class)
        ->call('edit', $notice->id)
        ->assertSee('one.pdf')
        ->assertSee('Remove file')
        ->call('toggleRemoveAttachment')
        ->assertSee('Removed on save')
        ->call('toggleRemoveAttachment')
        ->call('toggleRemoveAttachment');

    expect($notice->fresh()->hasAttachment())->toBeTrue();

    $screen->call('save')->assertHasNoErrors();

    expect($notice->fresh()->hasAttachment())->toBeFalse();
    Storage::disk(config('uploads.disk', 'local'))->assertMissing($path);
});

it('shows the file and the link to a reader who opens the notice, and a photo as a picture', function () {
    $photo = $this->notices->publish(noticeWithFile(['title' => 'Trip', 'link_url' => 'https://example.com/trip'], UploadedFile::fake()->image('trip.jpg')), $this->principal->id);

    Livewire::actingAs($this->teacher)->test(Notices::class)
        ->assertSee('JPG · ')
        ->call('open', $photo->id)
        ->assertSee('trip.jpg')
        ->assertSee('https://example.com/trip')
        ->assertSee('rel="noopener noreferrer"', false)
        ->assertSeeHtml('<img src=')
        ->assertSee('/notice-files/'.$photo->id, false);
});

// ------------------------------------------------------ the shared pieces

it('labels and normalises the same way for homework and notices', function () {
    expect(Attachment::label('application/pdf', 'a.pdf', 245760))->toBe('PDF · 240 KB')
        ->and(Attachment::label('image/jpeg', 'a.jpeg', 1258291))->toBe('JPG · 1.2 MB')
        ->and(Attachment::label('application/x-odd', 'a.odt', 10))->toBe('ODT · 1 KB')
        ->and(WebLink::normalise('  '))->toBeNull()
        ->and(WebLink::normalise('HTTP://example.com'))->toBe('HTTP://example.com')
        ->and(Homework::ATTACHMENT_MIMES)->toBe(Attachment::DOCUMENTS);
});

<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Chat\ChatPage;
use App\Models\AcademicSession;
use App\Models\Chat\Conversation;
use App\Models\Chat\File;
use App\Models\Chat\Message;
use App\Models\ChatSetting;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Services\Chat\ChatFeed;
use App\Services\Chat\ChatFiles;
use App\Services\Chat\ChatPeople;
use App\Services\Chat\ChatService;
use App\Services\Chat\GroupService;
use App\Services\PermissionService;
use App\Support\Access\RoleAbilities;
use App\Support\Chat\ChatScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
| Files on the web (staff-chat-tasks.md Phase 4, C4.1 - C4.6;
| staff-chat-plan.md 9): kept on the private disk at chat/<year>/<month>/,
| type and size from Chat settings, program files always refused, a preview
| for a photo, up to 10 files a send (each its own message), chat.send_files
| needed, downloads only for people who could see that message, and delete
| for everyone hides the file while it stays on disk.
*/

beforeEach(function () {
    Storage::fake('local');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->teacherRole = Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher', 'scope' => 'staff']);
    $this->admin = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'scope' => 'staff'])->id]);

    $this->staff = function (string $first, string $last): User {
        $user = User::factory()->create(['role_id' => $this->teacherRole->id, 'name' => strtolower($first)]);
        Staff::factory()->create(['user_id' => $user->id, 'first_name' => $first, 'middle_name' => null, 'last_name' => $last]);

        return $user;
    };

    $this->meena = ($this->staff)('Meena', 'Sharma');
    $this->ravi = ($this->staff)('Ravi', 'Kumar');
    $this->anil = ($this->staff)('Anil', 'Verma');

    $this->files = app(ChatFiles::class);
    $this->chat = app(ChatService::class);
    $this->feed = app(ChatFeed::class);

    $this->fresh = function () {
        app(ChatScope::class)->forget();
        app(ChatPeople::class)->forget();
    };

    $this->direct = $this->chat->openDirect($this->meena, $this->ravi->id);

    $this->sendFiles = function (User $from, Conversation $to, array $files): array {
        ($this->fresh)();

        return $this->files->send($from, $to->id, $files, array_map(fn () => (string) Str::uuid(), $files));
    };

    $this->pdf = fn (string $name = 'PT-marks-6A.pdf', int $kb = 48) => UploadedFile::fake()->create($name, $kb, 'application/pdf');
});

it('keeps a photo on the private disk with its preview, size and sha256', function () {
    $photo = UploadedFile::fake()->image('assembly.jpg', 1200, 800);
    [$message] = ($this->sendFiles)($this->meena, $this->direct, [$photo]);

    $file = File::query()->findOrFail($message->file_id);
    $year = now()->format('Y/m');

    expect($message->type)->toBe(Message::IMAGE)
        ->and($message->body)->toBeNull()
        ->and($file->disk_path)->toMatch('#^chat/'.preg_quote($year, '#').'/[A-Za-z0-9]{40}$#')
        ->and($file->thumb_path)->toBe($file->disk_path.'_thumb.webp')
        ->and($file->original_name)->toBe('assembly.jpg')
        ->and($file->mime)->toBe('image/jpeg')
        ->and($file->width)->toBe(1200)
        ->and($file->height)->toBe(800)
        ->and($file->sha256)->toBe(hash_file('sha256', $photo->getRealPath()))
        ->and($file->uploaded_by)->toBe($this->meena->id);

    Storage::disk('local')->assertExists([$file->disk_path, $file->thumb_path]);
    Storage::disk('public')->assertMissing($file->disk_path);

    [$w, $h] = getimagesizefromstring(Storage::disk('local')->get($file->thumb_path));
    expect(max($w, $h))->toBe(ChatFiles::THUMB_EDGE);

    // The chat shows it as a photo with its preview, and the list says "Photo".
    ($this->fresh)();
    $shown = $this->feed->messages($this->ravi, $this->direct->id)['messages'][0];
    expect($shown['file'])->toMatchArray(['name' => 'assembly.jpg', 'is_image' => true, 'width' => 1200, 'height' => 800])
        ->and($shown['file']['url'])->toBe(route('chat.file', ['file' => $file->id]))
        ->and($shown['file']['thumb_url'])->toContain('thumb=1')
        ->and($this->feed->conversations($this->ravi, [$this->direct->id])[0]['last']['text'])->toBe('Photo')
        ->and($this->feed->unreadCounts($this->ravi->id))->toBe([$this->direct->id => 1]);
});

it('sends a document as a file message with no preview', function () {
    [$message] = ($this->sendFiles)($this->meena, $this->direct, [($this->pdf)()]);
    $file = File::query()->findOrFail($message->file_id);

    expect($message->type)->toBe(Message::FILE)
        ->and($file->thumb_path)->toBeNull()
        ->and($file->width)->toBeNull()
        ->and($file->size_bytes)->toBe(48 * 1024);

    ($this->fresh)();
    expect($this->feed->messages($this->ravi, $this->direct->id)['messages'][0]['file'])
        ->toMatchArray(['name' => 'PT-marks-6A.pdf', 'extension' => 'pdf', 'is_image' => false, 'size_label' => '48 KB', 'thumb_url' => null]);
});

it('sends up to ten files, each its own message in order, and refuses eleven', function () {
    $ten = array_map(fn (int $i) => ($this->pdf)("sheet-{$i}.pdf", $i), range(1, 10));
    $sent = ($this->sendFiles)($this->meena, $this->direct, $ten);

    expect($sent)->toHaveCount(10)
        ->and(array_map(fn (Message $m) => File::query()->find($m->file_id)->original_name, $sent))->toBe(array_map(fn ($i) => "sheet-{$i}.pdf", range(1, 10)))
        ->and(Message::query()->where('conversation_id', $this->direct->id)->count())->toBe(10);

    $before = File::query()->count();
    $eleven = array_map(fn (int $i) => ($this->pdf)("x-{$i}.pdf", 1), range(1, 11));
    expect(fn () => ($this->sendFiles)($this->meena, $this->direct, $eleven))->toThrow(DomainRefusal::class, 'Up to 10 files');
    expect(File::query()->count())->toBe($before);
});

it('refuses program files whatever their name says, and sends none of a set with one bad file', function () {
    foreach ([
        UploadedFile::fake()->create('setup.exe', 10, 'application/x-dosexec'),
        UploadedFile::fake()->create('shell.php', 1, 'text/x-php'),
        UploadedFile::fake()->create('page.html', 1, 'text/html'),
        UploadedFile::fake()->create('script.js', 1, 'text/javascript'),
        UploadedFile::fake()->create('noextension', 1, 'application/pdf'),
        // A program renamed to look like a document or a picture.
        UploadedFile::fake()->create('marks.pdf', 10, 'application/x-dosexec'),
        UploadedFile::fake()->create('photo.jpg', 10, 'text/x-php'),
    ] as $bad) {
        expect(fn () => ($this->sendFiles)($this->meena, $this->direct, [($this->pdf)(), $bad]))
            ->toThrow(DomainRefusal::class);
    }

    expect(Message::query()->where('conversation_id', $this->direct->id)->count())->toBe(0)
        ->and(File::query()->count())->toBe(0);

    expect(fn () => ($this->sendFiles)($this->meena, $this->direct, [UploadedFile::fake()->create('setup.exe', 10, 'application/x-dosexec')]))
        ->toThrow(DomainRefusal::class, 'Program and script files are never allowed');

    // A ".jpg" whose bytes are not a picture at all.
    expect(fn () => ($this->sendFiles)($this->meena, $this->direct, [UploadedFile::fake()->create('fake.jpg', 10, 'application/pdf')]))
        ->toThrow(DomainRefusal::class, 'is not really a picture');
});

it('follows the file types and size on Chat settings', function () {
    ChatSetting::current()->forceFill(['allowed_file_types' => ['pdf'], 'max_file_mb' => 1])->save();

    expect(fn () => ($this->sendFiles)($this->meena, $this->direct, [UploadedFile::fake()->image('a.png')]))
        ->toThrow(DomainRefusal::class, '“a.png” cannot be sent. Allowed file types: pdf.');

    expect(fn () => ($this->sendFiles)($this->meena, $this->direct, [($this->pdf)('big.pdf', 1500)]))
        ->toThrow(DomainRefusal::class, '“big.pdf” is 1.5 MB. A file can be at most 1 MB.');

    expect(fn () => ($this->sendFiles)($this->meena, $this->direct, [($this->pdf)('empty.pdf', 0)]))
        ->toThrow(DomainRefusal::class, 'is empty');

    expect(($this->sendFiles)($this->meena, $this->direct, [($this->pdf)('ok.pdf', 900)]))->toHaveCount(1);

    // "jpeg" is read as "jpg".
    ChatSetting::current()->forceFill(['allowed_file_types' => ['jpg'], 'max_file_mb' => 5])->save();
    expect(($this->sendFiles)($this->meena, $this->direct, [UploadedFile::fake()->image('photo.JPEG')]))->toHaveCount(1);

    expect($this->files->limits())->toMatchArray(['extensions' => ['jpg'], 'max_per_send' => 10]);
});

it('needs chat.send_files: without it only text, no attach button, 403 on the door', function () {
    app(PermissionService::class)->set($this->teacherRole, 'chat.send_files', false, $this->admin);
    app(RoleAbilities::class)->forget();

    expect($this->files->canSendFiles($this->meena))->toBeFalse();
    expect(fn () => ($this->sendFiles)($this->meena, $this->direct, [($this->pdf)()]))->toThrow(HttpException::class);

    // Text still goes.
    ($this->fresh)();
    expect($this->chat->send($this->meena, $this->direct->id, 'Text only', (string) Str::uuid())->body)->toBe('Text only');

    $this->actingAs($this->meena)
        ->post(route('chat.send-files', ['conversation' => $this->direct->id]), ['files' => [($this->pdf)()], 'client_uuids' => [(string) Str::uuid()]], ['Accept' => 'application/json'])
        ->assertForbidden();

    $this->actingAs($this->meena)->get(route('chat.index'))->assertOk()->assertDontSee('data-chat-attach', false);
    expect(File::query()->count())->toBe(0);
});

it('shows the attach button with the limits to somebody who may send files', function () {
    $this->actingAs($this->meena)->get(route('chat.index'))
        ->assertOk()
        ->assertSee('data-chat-attach', false)
        ->assertSee('Attach files (up to 10, 5 MB each)');
});

it('refuses before keeping a byte when the person may not send in that chat', function () {
    $outsider = ($this->staff)('Om', 'Prakash');
    expect(fn () => ($this->sendFiles)($outsider, $this->direct, [($this->pdf)()]))->toThrow(HttpException::class);

    ($this->fresh)();
    $group = app(GroupService::class)->create($this->meena, 'Notices', [$this->ravi->id], null, true);
    expect(fn () => ($this->sendFiles)($this->ravi, $group, [($this->pdf)()]))->toThrow(DomainRefusal::class, 'Only the group admins can send');

    expect(File::query()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles('chat'))->toBe([]);
});

it('saves a repeated send once, and keeps the same bytes on disk once', function () {
    $uuid = (string) Str::uuid();
    ($this->fresh)();
    $one = $this->files->sendOne($this->meena, $this->direct->id, ($this->pdf)(), $uuid);
    ($this->fresh)();
    $again = $this->files->sendOne($this->meena, $this->direct->id, ($this->pdf)(), $uuid);

    expect($again->id)->toBe($one->id)->and(File::query()->count())->toBe(1);

    // The same bytes again, as a new send: a new message and file row, one copy on disk.
    [$third] = ($this->sendFiles)($this->meena, $this->direct, [($this->pdf)('copy.pdf')]);
    $a = File::query()->find($one->file_id);
    $b = File::query()->find($third->file_id);

    expect($b->id)->not->toBe($a->id)
        ->and($b->disk_path)->toBe($a->disk_path)
        ->and($b->original_name)->toBe('copy.pdf')
        ->and(Storage::disk('local')->allFiles('chat'))->toHaveCount(1);
});

it('lets only people who could see the message download the file', function () {
    $group = app(GroupService::class)->create($this->meena, 'Class 6', [$this->ravi->id]);
    ($this->fresh)();
    [$photo, $pdf] = ($this->sendFiles)($this->meena, $group, [UploadedFile::fake()->image('board.png', 300, 200), ($this->pdf)()]);

    $pdfUrl = route('chat.file', ['file' => $pdf->file_id]);
    $photoUrl = route('chat.file', ['file' => $photo->file_id]);

    // A member: a document downloads, a photo shows, the preview is WebP.
    $download = $this->actingAs($this->ravi)->get($pdfUrl)->assertOk();
    expect($download->headers->get('Content-Disposition'))->toContain('attachment')->toContain('PT-marks-6A.pdf')
        ->and($download->headers->get('X-Content-Type-Options'))->toBe('nosniff');
    $this->actingAs($this->ravi)->get($photoUrl)->assertOk()->assertHeader('Content-Type', 'image/png');
    $this->actingAs($this->ravi)->get($photoUrl.'?thumb=1')->assertOk()->assertHeader('Content-Type', 'image/webp');
    expect($this->actingAs($this->ravi)->get($photoUrl.'?download=1')->headers->get('Content-Disposition'))->toContain('attachment');

    // Somebody never in the chat.
    $this->actingAs($this->anil)->get($pdfUrl)->assertForbidden();

    // Somebody who joined after it was sent.
    $this->travel(2)->seconds();
    ($this->fresh)();
    app(GroupService::class)->addMembers($this->meena, $group->id, [$this->anil->id]);
    ($this->fresh)();
    $this->actingAs($this->anil)->get($pdfUrl)->assertForbidden();

    // Somebody who left after it was sent still may.
    ($this->fresh)();
    app(GroupService::class)->leave($this->ravi, $group->id);
    ($this->fresh)();
    $this->actingAs($this->ravi)->get($pdfUrl)->assertOk();

    // Nobody without chat.use.
    app(PermissionService::class)->set($this->teacherRole, 'chat.use', false, $this->admin);
    app(RoleAbilities::class)->forget();
    $this->actingAs($this->meena)->get($pdfUrl)->assertForbidden();

    $this->actingAs($this->admin)->get(route('chat.file', ['file' => 999999]))->assertNotFound();
});

it('hides a file deleted for everyone and keeps it on disk', function () {
    [$message] = ($this->sendFiles)($this->meena, $this->direct, [($this->pdf)()]);
    $file = File::query()->findOrFail($message->file_id);
    ($this->fresh)();
    $cursor = $this->feed->cursor($this->ravi);

    ($this->fresh)();
    $this->chat->deleteForEveryone($this->meena, $message->id);

    $this->actingAs($this->ravi)->get(route('chat.file', ['file' => $file->id]))->assertNotFound();
    $this->actingAs($this->meena)->get(route('chat.file', ['file' => $file->id]))->assertNotFound();
    Storage::disk('local')->assertExists($file->disk_path);
    expect(File::query()->find($file->id))->not->toBeNull();

    ($this->fresh)();
    $shown = $this->feed->messages($this->ravi, $this->direct->id)['messages'][0];
    expect($shown['deleted'])->toBeTrue()->and($shown['file'])->toBeNull();

    ($this->fresh)();
    $answer = $this->feed->poll($this->ravi, $cursor['after'], $cursor['since'], $cursor['ev'], $this->direct->id);
    $updated = collect($answer['updated'])->firstWhere('id', $message->id);
    expect($updated)->not->toBeNull()
        ->and($updated['deleted'])->toBeTrue()
        ->and($updated['file'])->toBeNull();
});

it('takes files through the page door and answers the messages, or says why not', function () {
    $uuids = [(string) Str::uuid(), (string) Str::uuid()];

    $response = $this->actingAs($this->meena)->post(
        route('chat.send-files', ['conversation' => $this->direct->id]),
        ['files' => [UploadedFile::fake()->image('a.jpg'), ($this->pdf)()], 'client_uuids' => $uuids],
        ['Accept' => 'application/json'],
    )->assertOk();

    expect(collect($response->json('messages'))->pluck('client_uuid')->all())->toBe($uuids)
        ->and($response->json('messages.0.type'))->toBe('image')
        ->and($response->json('messages.1.file.name'))->toBe('PT-marks-6A.pdf');

    $this->actingAs($this->meena)->post(
        route('chat.send-files', ['conversation' => $this->direct->id]),
        ['files' => [UploadedFile::fake()->create('setup.exe', 5, 'application/x-dosexec')], 'client_uuids' => [(string) Str::uuid()]],
        ['Accept' => 'application/json'],
    )->assertStatus(422)->assertJsonPath('message', '“setup.exe” cannot be sent. Program and script files are never allowed in chat.');

    $this->actingAs($this->meena)->post(
        route('chat.send-files', ['conversation' => $this->direct->id]),
        ['client_uuids' => [(string) Str::uuid()]],
        ['Accept' => 'application/json'],
    )->assertStatus(422)->assertJsonValidationErrors(['files']);

    // Not in the chat.
    $this->actingAs($this->anil)->post(
        route('chat.send-files', ['conversation' => $this->direct->id]),
        ['files' => [($this->pdf)()], 'client_uuids' => [(string) Str::uuid()]],
        ['Accept' => 'application/json'],
    )->assertForbidden();
});

it('hands the page its file limits on the first render', function () {
    $this->actingAs($this->meena);
    $boot = Livewire::test(ChatPage::class)->viewData('boot');

    expect($boot['files'])->toMatchArray(['can' => true, 'max_per_send' => 10])
        ->and($boot['files']['url'])->toEndWith('/chat/conversations/0/files');
});

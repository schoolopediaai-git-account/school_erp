<?php

use App\Models\Chat\File;
use App\Models\Chat\Message;
use App\Models\User;
use App\Services\Chat\ChatFiles;
use App\Services\Chat\ChatService;
use App\Services\Chat\GroupService;
use App\Support\Chat\ChatScope;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Dusk\Browser;

/*
| Groups and files on a real browser (staff-chat-plan.md 7, 9, 10.1;
| ADR-018): a group with grey lines, a photo and a PDF at 360 / 768 / 1280,
| Group info, + New group, the attach tray and the photo viewer - with no
| sideways scroll anywhere.
|
| It writes one group to the dev database (the super admin and two staff
| who may chat) and removes exactly that group's rows and files afterwards.
*/

if (! function_exists('assertNoSidewaysScroll')) {
    function assertNoSidewaysScroll(Browser $browser, string $where): void
    {
        $overflow = $browser->script(
            'return document.documentElement.scrollWidth - document.documentElement.clientWidth;'
        )[0];

        expect($overflow)->toBeLessThanOrEqual(1, "{$where}: body scrolls sideways by {$overflow}px");
    }
}

/** Removes one group, its rows and the files only it used. */
function forgetTestGroup(int $conversationId): void
{
    $chat = DB::connection('chat');
    $fileIds = $chat->table('chat_messages')->where('conversation_id', $conversationId)->whereNotNull('file_id')->pluck('file_id')->all();
    $photo = $chat->table('chat_conversations')->where('id', $conversationId)->value('photo_path');

    foreach (['chat_events', 'chat_read_marks', 'chat_delivery_marks', 'chat_hidden_messages'] as $table) {
        $chat->table($table)->where('conversation_id', $conversationId)->delete();
    }

    $chat->table('chat_messages')->where('conversation_id', $conversationId)->update(['reply_to_id' => null]);
    $chat->table('chat_messages')->where('conversation_id', $conversationId)->delete();
    $chat->table('chat_members')->where('conversation_id', $conversationId)->delete();
    $chat->table('chat_conversations')->where('id', $conversationId)->delete();

    foreach (File::query()->whereIn('id', $fileIds)->get() as $file) {
        $shared = File::query()->where('disk_path', $file->disk_path)->whereKeyNot($file->id)->exists();
        if (! $shared) {
            Storage::disk(ChatFiles::DISK)->delete(array_filter([$file->disk_path, $file->thumb_path]));
        }
        $file->delete();
    }

    if ($photo !== null) {
        Storage::disk(ChatFiles::DISK)->delete($photo);
    }
}

it('shows a group with grey lines and files, Group info, + New group and attaching, at every width', function () {
    $base = 'http://localhost:8001';
    $me = User::query()->findOrFail(1);

    $others = User::query()
        ->whereKeyNot(1)
        ->whereNull('blocked_at')
        ->whereHas('staff', fn ($q) => $q->where('status', 'ACTIVE'))
        ->orderBy('id')
        ->limit(40)
        ->get()
        ->filter(fn (User $u) => $u->can('chat.use'))
        ->take(2)
        ->values();

    if ($others->count() < 2) {
        $this->markTestSkipped('Fewer than two active staff with chat on the dev database.');
    }

    $groups = app(GroupService::class);
    $group = $groups->create($me, 'Dusk group '.now()->format('His'), $others->pluck('id')->all());

    try {
        $files = app(ChatFiles::class);
        $chat = app(ChatService::class);

        app(ChatScope::class)->forget();
        $chat->send($me, $group->id, 'Please see the sheet and the photo from assembly.', (string) Str::uuid());

        // A photo with its own colour, so it never shares bytes with a real file.
        $img = imagecreatetruecolor(1200, 800);
        imagefill($img, 0, 0, imagecolorallocate($img, random_int(60, 200), random_int(60, 200), random_int(60, 200)));
        $path = tempnam(sys_get_temp_dir(), 'dusk').'.jpg';
        imagejpeg($img, $path);
        $pdfPath = tempnam(sys_get_temp_dir(), 'dusk').'.pdf';
        file_put_contents($pdfPath, "%PDF-1.4\n% Dusk ".Str::random(20)."\n%%EOF\n");

        app(ChatScope::class)->forget();
        $files->send($me, $group->id, [
            new UploadedFile($path, 'assembly-photo.jpg', 'image/jpeg', null, true),
            new UploadedFile($pdfPath, 'PT-marks-6A-final-list-for-the-class-teacher.pdf', 'application/pdf', null, true),
        ], [(string) Str::uuid(), (string) Str::uuid()]);

        app(ChatScope::class)->forget();
        $groups->rename($me, $group->id, $group->title.' (6A)');
        $groups->makeAdmin($me, $group->id, $others[0]->id);

        $this->browse(function (Browser $browser) use ($base, $group) {
            $browser->visit($base.'/_dusk/login/1/web');

            foreach (['mobile' => 360, 'tablet' => 768, 'desktop' => 1280] as $band => $width) {
                $browser->resizeViewport($width, 860)
                    ->visit($base.'/chat?c='.$group->id)
                    ->waitFor('[data-chat-line]')
                    ->waitFor('[data-chat-file]')
                    ->waitFor('[data-chat-photo] img');
                $browser->pause(700)->screenshot("chat-group-open-{$band}");
                assertNoSidewaysScroll($browser, "Group chat at {$width}");

                // The photo, full size.
                $browser->script("document.querySelector('[data-chat-photo]').click()");
                $browser->waitFor('[data-chat-viewer] img')->pause(400)->screenshot("chat-photo-viewer-{$band}");
                assertNoSidewaysScroll($browser, "Photo viewer at {$width}");
                $browser->script("window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))");
                $browser->pause(300)->assertMissing('[data-chat-viewer]');

                // Group info.
                $browser->script("document.querySelector('[data-chat-heading]').click()");
                $browser->waitFor('[data-group-members]')->assertPresent('[data-group-leave]')->assertPresent('[data-admin], [data-unadmin]');
                $browser->pause(500)->screenshot("chat-group-info-{$band}");
                assertNoSidewaysScroll($browser, "Group info at {$width}");

                $browser->script("document.querySelector('[data-group-add]').click()");
                $browser->waitFor('[data-group-adding]')->pause(400)->screenshot("chat-group-add-{$band}");
                assertNoSidewaysScroll($browser, "Add people at {$width}");
                $browser->script("window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))");
                $browser->pause(700);

                // The attach tray with a file chosen (not sent).
                $browser->attach('[data-chat-file-input]', __DIR__.'/../../public/favicon.ico');
                $browser->pause(300);
                // .ico is not allowed: a toast says so, nothing waits to go.
                $browser->assertMissing('[data-chat-tray]');
                $browser->screenshot("chat-attach-refused-{$band}");

                // + New, as a group.
                $browser->visit($base.'/chat')->waitFor('[data-chat-new]');
                $browser->click('[data-chat-new]')->waitFor('[data-pick-mode="group"]');
                $browser->script("document.querySelector('[data-pick-mode=\"group\"]').click()");
                $browser->waitFor('[data-group-title]')->pause(300);
                $browser->script("document.querySelector('[data-chat-picker] [data-pick]').click()");
                $browser->waitFor('[data-group-chips]')->pause(500)->screenshot("chat-new-group-{$band}");
                assertNoSidewaysScroll($browser, "New group at {$width}");
                $browser->script("window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))");
                $browser->pause(600);
            }

            // The tray with real files, at the phone width.
            $browser->resizeViewport(360, 760)->visit($base.'/chat?c='.$group->id)->waitFor('[data-chat-line]')->waitFor('[data-chat-file-input]');
            $img = imagecreatetruecolor(300, 200);
            $tmp = tempnam(sys_get_temp_dir(), 'dusk').'.png';
            imagepng($img, $tmp);
            $browser->attach('[data-chat-file-input]', $tmp)->waitFor('[data-chat-tray]');
            $browser->pause(300)->screenshot('chat-attach-tray-mobile');
            assertNoSidewaysScroll($browser, 'Attach tray at 360');

            // Send it: it goes up, then shows as a photo message.
            $before = Message::query()->where('conversation_id', $group->id)->count();
            $browser->click('[data-chat-send]')->waitUntilMissing('[data-chat-tray]');
            $browser->waitUntil("document.querySelectorAll('[data-chat-photo]').length === 2", 10)->pause(800);
            expect(Message::query()->where('conversation_id', $group->id)->count())->toBe($before + 1);
            $browser->assertMissing('[role="progressbar"]');
            $browser->screenshot('chat-attach-sent-mobile');

            // Leave from the chat's menu: the app's own confirm, then no composer.
            $browser->resizeViewport(1280, 860)->visit($base.'/chat?c='.$group->id)->waitFor('[data-chat-line]');
            $browser->click('[data-chat-menu]')->waitFor('[data-leave-group]')->click('[data-leave-group]')
                ->waitForText('Leave this group?')->pause(300);
            $browser->screenshot('chat-leave-confirm-desktop');
            $browser->click('[data-app-confirm] [data-app-confirm-ok]:not([style*="display: none"])')
                ->waitForTextIn('[data-chat-thread] footer', 'You are no longer in this chat.', 10)
                ->waitForTextIn('[data-chat-messages]', 'You left', 10)
                ->assertMissing('[data-chat-composer]');
            $browser->pause(400)->screenshot('chat-left-group-desktop');
        });
    } finally {
        forgetTestGroup($group->id);
    }
});

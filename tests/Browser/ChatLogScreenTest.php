<?php

use App\Models\Chat\File;
use App\Models\User;
use App\Services\Chat\ChatFiles;
use App\Services\Chat\ChatLog;
use App\Services\Chat\ChatPeople;
use App\Services\Chat\ChatService;
use App\Services\Chat\GroupService;
use App\Support\Chat\ChatScope;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Dusk\Browser;

/*
| Settings -> Chat log on a real browser (staff-chat-plan.md 10.3; ADR-018):
| the list of chats and an open chat - a deleted message, an edited one, a
| photo, grey lines and the change list - at 360 / 768 / 1280 with no
| sideways scroll.
|
| It writes one group to the dev chat database and removes exactly that
| group's rows and files afterwards, and the activity log rows it caused.
*/

/** Removes the one group this test made, its rows and its files. */
function forgetChatLogDuskGroup(int $conversationId): void
{
    $chat = DB::connection('chat');
    $fileIds = $chat->table('chat_messages')->where('conversation_id', $conversationId)->whereNotNull('file_id')->pluck('file_id')->all();

    foreach (['chat_events', 'chat_read_marks', 'chat_delivery_marks', 'chat_hidden_messages'] as $table) {
        $chat->table($table)->where('conversation_id', $conversationId)->delete();
    }

    $chat->table('chat_messages')->where('conversation_id', $conversationId)->update(['reply_to_id' => null]);
    $chat->table('chat_messages')->where('conversation_id', $conversationId)->delete();
    $chat->table('chat_members')->where('conversation_id', $conversationId)->delete();
    $chat->table('chat_conversations')->where('id', $conversationId)->delete();

    foreach (File::query()->whereIn('id', $fileIds)->get() as $file) {
        if (! File::query()->where('disk_path', $file->disk_path)->whereKeyNot($file->id)->exists()) {
            Storage::disk(ChatFiles::DISK)->delete(array_filter([$file->disk_path, $file->thumb_path]));
        }
        $chat->table('chat_files')->where('id', $file->id)->delete();
    }
}

it('shows the chat log list and an open chat at every width', function () {
    $base = 'http://localhost:8001';
    $me = User::query()->findOrFail(1);

    if (! $me->can('chat.view_logs')) {
        $this->markTestSkipped('User 1 cannot open the Chat log on the dev database.');
    }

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

    $startedAt = now()->subSecond();
    $lastActivityId = (int) DB::table('activity_logs')->max('id');
    $group = app(GroupService::class)->create($me, 'Dusk chat log '.now()->format('His'), $others->pluck('id')->all());

    try {
        $chat = app(ChatService::class);
        $fresh = function () {
            app(ChatScope::class)->forget();
            app(ChatPeople::class)->forget();
        };

        $fresh();
        $chat->send($me, $group->id, 'Please check the PT marks sheet before Friday, and tell me if any roll number is missing from the list.', (string) Str::uuid());
        $fresh();
        $gone = $chat->send($me, $group->id, 'The fee list for 6A is wrong - ignore it.', (string) Str::uuid());
        $fresh();
        $chat->deleteForEveryone($me, $gone->id);
        $fresh();
        $changed = $chat->send($me, $group->id, 'Meeting at 10 in the staff room.', (string) Str::uuid());
        $fresh();
        $chat->edit($me, $changed->id, 'Meeting at 11 in the staff room.');

        $img = imagecreatetruecolor(900, 600);
        imagefill($img, 0, 0, imagecolorallocate($img, random_int(60, 200), random_int(60, 200), random_int(60, 200)));
        $path = tempnam(sys_get_temp_dir(), 'dusk').'.jpg';
        imagejpeg($img, $path);
        $fresh();
        app(ChatFiles::class)->send($me, $group->id, [new UploadedFile($path, 'notice-board-photo-for-the-chat-log.jpg', 'image/jpeg', null, true)], [(string) Str::uuid()]);

        $this->browse(function (Browser $browser) use ($base, $group) {
            $browser->visit($base.'/_dusk/login/1/web');

            foreach (['mobile' => 360, 'tablet' => 768, 'desktop' => 1280] as $band => $width) {
                $browser->resizeViewport($width, 900)
                    ->visit($base.'/settings/chat-log?group='.$group->id)
                    ->waitFor('[data-chat-log-row]')
                    ->pause(400)
                    ->screenshot("chat-log-list-{$band}");
                assertChatLogNoSidewaysScroll($browser, "Chat log list at {$width}");

                $browser->script("document.querySelector('[data-chat-log-open]').click()");
                $browser->waitFor('[data-chat-log-messages]')
                    ->waitFor('[data-chat-log-deleted]')
                    ->assertPresent('[data-chat-log-edited]')
                    ->assertPresent('[data-chat-log-line]')
                    ->assertSee('The fee list for 6A is wrong')
                    ->assertSee('Meeting at 10 in the staff room.')
                    ->pause(600)
                    ->screenshot("chat-log-open-{$band}");
                assertChatLogNoSidewaysScroll($browser, "Open chat at {$width}");

                $browser->script("document.querySelector('[data-chat-log-tab=changes]').click()");
                $browser->waitFor('[data-chat-log-events]')->pause(400)->screenshot("chat-log-changes-{$band}");
                assertChatLogNoSidewaysScroll($browser, "Changes at {$width}");
            }
        });
    } finally {
        forgetChatLogDuskGroup($group->id);
        DB::table('activity_logs')
            ->where('id', '>', $lastActivityId)
            ->where('created_at', '>=', $startedAt)
            ->whereIn('action', [ChatLog::ACTION_OPENED, ChatLog::ACTION_FILE])
            ->delete();
    }
});

function assertChatLogNoSidewaysScroll(Browser $browser, string $where): void
{
    $overflow = $browser->script(
        'return document.documentElement.scrollWidth - document.documentElement.clientWidth;'
    )[0];

    expect($overflow)->toBeLessThanOrEqual(1, "{$where}: body scrolls sideways by {$overflow}px");
}

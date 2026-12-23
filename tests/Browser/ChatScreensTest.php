<?php

use App\Models\Chat\Conversation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Dusk\Browser;

/*
| Staff chat on a real browser (ADR-018): Settings -> Chat settings, and the
| Chat page at 360 / 768 / 1280 with no sideways scroll; then two staff
| chatting in two browsers until the sender sees two blue ticks
| (staff-chat-plan.md 13, Phase 2 "done when").
|
| The two-browser part writes one direct chat to the dev database and
| removes exactly that chat's rows afterwards - and is skipped if the two
| already have a chat there, so nothing real is touched.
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

/** Removes one chat and everything in it - only the chat this test made. */
function forgetTestChat(int $conversationId): void
{
    $chat = DB::connection('chat');

    foreach (['chat_events', 'chat_read_marks', 'chat_delivery_marks', 'chat_hidden_messages'] as $table) {
        $chat->table($table)->where('conversation_id', $conversationId)->delete();
    }

    $chat->table('chat_messages')->where('conversation_id', $conversationId)->update(['reply_to_id' => null]);
    $chat->table('chat_messages')->where('conversation_id', $conversationId)->delete();
    $chat->table('chat_members')->where('conversation_id', $conversationId)->delete();
    $chat->table('chat_conversations')->where('id', $conversationId)->delete();
}

it('shows Chat settings and the Chat page at every width', function () {
    $this->browse(function (Browser $browser) {
        // Only localhost:8001 is licensed, so full addresses; user 1 is the
        // dev install's first account, the super admin, with every chat tick.
        $base = 'http://localhost:8001';
        $browser->visit($base.'/_dusk/login/1/web');

        foreach (['mobile' => 360, 'tablet' => 768, 'desktop' => 1280] as $band => $width) {
            $browser->resizeViewport($width, 1400)
                ->visit($base.'/settings/chat')
                ->waitForText('Chat settings')
                ->assertSee('Photo (JPG)')
                ->assertSee('This server takes files up to');
            $browser->pause(400)->screenshot("chat-settings-{$band}");
            assertNoSidewaysScroll($browser, "Chat settings at {$width}");

            $browser->resizeViewport($width, 800)
                ->visit($base.'/chat')
                ->waitFor('[data-chat-list]')
                ->assertPresent('[data-chat-new]')
                ->assertPresent('[data-topbar-chat]');
            $browser->pause(400)->screenshot("chat-page-{$band}");
            assertNoSidewaysScroll($browser, "Chat page at {$width}");

            // + New: the staff picker drawer.
            $browser->click('[data-chat-new]')->waitForText('Pick a staff member to chat with.');
            $browser->pause(500)->screenshot("chat-new-{$band}");
            assertNoSidewaysScroll($browser, "New chat drawer at {$width}");
            $browser->script("window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))");
            $browser->pause(600);
        }

        // The sidebar entry, with Communication open on the Chat page.
        $browser->resizeViewport(1280, 900)->visit($base.'/chat')
            ->waitFor('a[aria-current="page"][href$="/chat"]');
        $browser->screenshot('chat-sidebar-desktop');
    });
});

it('lets two staff chat in two browsers, ending in two blue ticks', function () {
    $base = 'http://localhost:8001';

    // The super admin and the first active teacher who may chat.
    $sender = User::query()->findOrFail(1);
    $reader = User::query()
        ->whereKeyNot(1)
        ->whereNull('blocked_at')
        ->whereHas('staff', fn ($q) => $q->where('status', 'ACTIVE'))
        ->whereHas('role', fn ($q) => $q->where('code', 'teacher'))
        ->orderBy('id')
        ->get()
        ->first(fn (User $u) => $u->can('chat.use'));

    if ($reader === null) {
        $this->markTestSkipped('No active teacher with chat on the dev database.');
    }

    $key = Conversation::directKey($sender->id, $reader->id);

    if (Conversation::query()->where('direct_key', $key)->exists()) {
        $this->markTestSkipped('These two already have a chat on the dev database; it is left alone.');
    }

    $readerName = $reader->staff?->fullName() ?: $reader->name;
    $text = 'Dusk check '.now()->format('His');

    try {
        $this->browse(function (Browser $one, Browser $two) use ($base, $reader, $readerName, $text) {
            $one->visit($base.'/_dusk/login/1/web')->resizeViewport(1280, 900);
            $two->visit($base.'/_dusk/login/'.$reader->id.'/web')->resizeViewport(360, 760);

            // The sender starts the chat from + New.
            $one->visit($base.'/chat')->waitFor('[data-chat-list]')
                ->click('[data-chat-new]')->waitForText('Pick a staff member to chat with.')
                ->type('#pickSearch', mb_substr($readerName, 0, 5))
                ->waitFor('[data-pick="'.$reader->id.'"]')
                ->pause(600);
            // A script click: the drawer's slide leaves WebDriver aiming at
            // where the row was a moment ago.
            $one->script(sprintf('document.querySelector(%s).click()', json_encode('[data-pick="'.$reader->id.'"]')));
            $one
                ->waitFor('[data-chat-composer]')
                ->waitForTextIn('[data-chat-title]', $readerName);

            $one->type('[data-chat-composer]', $text)->keys('[data-chat-composer]', '{enter}')
                ->waitForTextIn('[data-chat-messages]', $text)
                // Saved: one grey tick (the clock is gone).
                ->waitFor('[data-chat-messages] [title="Sent"], [data-chat-messages] [title="Delivered"]', 10);
            $one->screenshot('chat-two-sender-sent');

            // The reader, on a phone: the chat is bold with a count, then opens full screen.
            $two->visit($base.'/chat')->waitFor('[data-chat-row]')
                ->waitForText($text, 10)
                ->assertPresent('[data-topbar-chat-count]');
            $two->screenshot('chat-two-reader-list-mobile');
            assertNoSidewaysScroll($two, 'Chat list at 360');

            $two->click('[data-chat-row]')->waitForTextIn('[data-chat-messages]', $text)
                ->assertVisible('[data-chat-back]');
            $two->pause(500)->screenshot('chat-two-reader-open-mobile');
            assertNoSidewaysScroll($two, 'Open chat at 360');

            // The reader answers; the sender sees it arrive and two blue ticks on their own.
            $two->type('[data-chat-composer]', 'Got it')->keys('[data-chat-composer]', '{enter}')
                ->waitForTextIn('[data-chat-messages]', 'Got it');

            $one->waitForTextIn('[data-chat-messages]', 'Got it', 10)
                ->waitFor('[data-chat-messages] [title="Read"]', 10);
            $one->screenshot('chat-two-sender-read');

            // Message info on the sender's message.
            $one->mouseover('[data-chat-messages] [data-message-id]')
                ->click('[data-chat-messages] [data-message-id] [data-message-menu]')
                ->waitFor('[data-message-info]')
                ->click('[data-message-info]')
                ->waitForLabel('Read by')
                ->assertSee($readerName);
            $one->pause(400)->screenshot('chat-two-message-info');

            // Back to the list on the phone.
            $two->click('[data-chat-back]')->waitFor('[data-chat-row]')->assertMissing('[data-chat-composer]');

            // The open chat at tablet width: list and chat side by side.
            $two->resizeViewport(768, 900)->click('[data-chat-row]')->waitForTextIn('[data-chat-messages]', 'Got it');
            $two->pause(400)->screenshot('chat-two-reader-open-tablet');
            assertNoSidewaysScroll($two, 'Open chat at 768');

            // The sender changes, then deletes for everyone, their first
            // message; the reader's open chat follows on its next poll.
            $one->script("window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))");
            $one->pause(600)
                ->mouseover('[data-chat-messages] [data-message-id]')
                ->click('[data-chat-messages] [data-message-id] [data-message-menu]')
                ->waitFor('[data-message-edit]')
                ->click('[data-message-edit]')
                ->waitForTextIn('[data-chat-thread] footer', 'Edit message');
            $one->script("const c = document.querySelector('[data-chat-composer]'); c.value = 'Dusk check, changed'; c.dispatchEvent(new Event('input'));");
            $one->keys('[data-chat-composer]', '{enter}')
                ->waitForTextIn('[data-chat-messages]', 'Dusk check, changed')
                ->assertSeeIn('[data-chat-messages]', 'Edited');
            $two->waitForTextIn('[data-chat-messages]', 'Dusk check, changed', 10);

            $one->mouseover('[data-chat-messages] [data-message-id]')
                ->click('[data-chat-messages] [data-message-id] [data-message-menu]')
                ->waitFor('[data-delete-everyone]')
                ->click('[data-delete-everyone]')
                ->waitForText('Delete this message for everyone?')
                ->pause(300);
            $one->screenshot('chat-two-delete-confirm');
            $one->click('[data-app-confirm] [data-app-confirm-ok]:not([style*="display: none"])')
                ->waitForTextIn('[data-chat-messages]', 'You deleted this message');
            $two->waitForTextIn('[data-chat-messages]', 'This message was deleted', 10)
                ->assertDontSeeIn('[data-chat-messages]', 'Dusk check, changed');
            $two->screenshot('chat-two-reader-deleted-tablet');
        });
    } finally {
        $made = Conversation::query()->where('direct_key', $key)->value('id');

        if ($made !== null) {
            forgetTestChat((int) $made);
        }
    }
});

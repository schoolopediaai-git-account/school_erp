<?php

use App\Models\Chat\Conversation;
use App\Models\User;
use App\Services\Chat\ChatService;
use App\Services\Chat\GroupService;
use App\Support\Chat\ChatScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Dusk\Browser;

/*
| A one-to-one chat from a group on a real browser (staff-chat-plan.md 15,
| owner 2026-11-13): Message beside a member in Group info and "Message
| privately" in a group message's menu, at 360 / 768 / 1280.
|
| It writes one group to the dev chat database (the super admin and two
| staff who may chat) and removes exactly that group's rows afterwards,
| and the one-to-one chat too - only when this test made it.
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

it('opens a one-to-one chat from Group info and from a group message, at every width', function () {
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

    $other = $others[0];
    $key = Conversation::directKey(1, (int) $other->id);
    $hadDirect = Conversation::query()->where('direct_key', $key)->exists();

    $group = app(GroupService::class)->create($me, 'Dusk private '.now()->format('His'), $others->pluck('id')->all());

    $forget = function (int $id): void {
        $chat = DB::connection('chat');
        foreach (['chat_events', 'chat_read_marks', 'chat_delivery_marks', 'chat_hidden_messages'] as $table) {
            $chat->table($table)->where('conversation_id', $id)->delete();
        }
        $chat->table('chat_messages')->where('conversation_id', $id)->update(['reply_to_id' => null]);
        $chat->table('chat_messages')->where('conversation_id', $id)->delete();
        $chat->table('chat_members')->where('conversation_id', $id)->delete();
        $chat->table('chat_conversations')->where('id', $id)->delete();
    };

    try {
        app(ChatScope::class)->forget();
        app(ChatService::class)->send($other, $group->id, 'Dusk: can we talk about the PT sheet?', (string) Str::uuid());

        $this->browse(function (Browser $browser) use ($base, $group, $other) {
            $browser->visit($base.'/_dusk/login/1/web');

            foreach (['mobile' => 360, 'tablet' => 768, 'desktop' => 1280] as $band => $width) {
                // Group info: Message beside the others.
                $browser->resizeViewport($width, 860)
                    ->visit($base.'/chat?c='.$group->id)
                    ->waitFor('[data-chat-line]');
                $browser->script("document.querySelector('[data-chat-heading]').click()");
                $browser->waitFor('[data-message-member="'.$other->id.'"]')->pause(500)->screenshot("chat-group-info-message-{$band}");
                assertNoSidewaysScroll($browser, "Group info at {$width}");

                $browser->script("document.querySelector('[data-message-member=\"{$other->id}\"]').click()");
                $browser->waitUntilMissing('[data-group-members]')
                    ->waitUntil("new URLSearchParams(location.search).get('c') !== '{$group->id}'", 10)
                    ->waitFor('[data-chat-composer]')
                    ->pause(700)->screenshot("chat-direct-from-group-{$band}");
                assertNoSidewaysScroll($browser, "Direct chat at {$width}");

                // The message menu: Message privately on theirs.
                $browser->visit($base.'/chat?c='.$group->id)
                    ->waitUntil("[...document.querySelectorAll('[data-chat-messages] [data-message-id]')].some((m) => m.textContent.includes('Dusk: can we talk'))", 10)
                    ->pause(300);
                $browser->script(<<<'JS'
                    const buttons = [...document.querySelectorAll('[data-message-menu]')];
                    const theirs = buttons.find((b) => b.closest('[data-message-id]').textContent.includes('Dusk: can we talk'));
                    theirs.click();
                JS);
                $browser->waitFor('[data-message-privately]:not([style*="display: none"])')->pause(300)->screenshot("chat-message-privately-{$band}");

                $browser->script("[...document.querySelectorAll('[data-message-privately]')].find((b) => b.offsetParent !== null).click()");
                $browser->waitUntil("new URLSearchParams(location.search).get('c') !== '{$group->id}'", 10)
                    ->waitFor('[data-chat-composer]')->pause(500);
            }
        });

        expect(Conversation::query()->where('direct_key', $key)->exists())->toBeTrue();
    } finally {
        $forget($group->id);

        if (! $hadDirect) {
            $direct = Conversation::query()->where('direct_key', $key)->first();
            if ($direct !== null) {
                $forget($direct->id);
            }
        }
    }
});

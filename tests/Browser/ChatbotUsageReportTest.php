<?php

use App\Models\ChatLog;
use Laravel\Dusk\Browser;

/*
| Reports -> Chatbot usage at a laptop, a tablet and a phone: no sideways
| scroll, and a count opens the questions behind it in the drawer.
| On the dev database: read-only, except the remove test, which removes
| only a question it made itself and deletes it again.
*/

it('lays the chatbot usage report out at every width without a sideways scroll', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(1280, 1000)->visit('http://localhost:8001/_dusk/login/1/web');

        foreach ([[1280, 1600, 'laptop'], [768, 2000, 'tablet'], [360, 3200, 'phone']] as [$width, $height, $shot]) {
            $browser->resize($width, $height)
                ->visit('http://localhost:8001/reports/chatbot-usage')
                ->waitFor('h1', 10)->pause(1200);

            expect(strtolower($browser->text('h1')))->toBe('chatbot usage');

            $browser->screenshot('chatbot-usage-'.$shot);

            $overflow = $browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0];
            expect($overflow)->toBeLessThanOrEqual(0);

            if ($shot === 'laptop') {
                // At a laptop the whole table fits: the totals are never behind a scroll.
                expect($browser->script("const w = document.querySelector('table[data-stack]').parentElement; return w.scrollWidth - w.clientWidth;")[0])->toBeLessThanOrEqual(0);
            }
        }
    });
});

it('opens the questions behind a count in the drawer, at a laptop and a phone', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(1280, 1000)->visit('http://localhost:8001/_dusk/login/1/web');

        foreach ([[1280, 1000, 'laptop', 'tfoot [data-count="questions"] button'], [360, 800, 'phone', '[data-totals="phone"] button']] as [$width, $height, $shot, $count]) {
            $browser->resize($width, $height)
                ->visit('http://localhost:8001/reports/chatbot-usage')
                ->waitFor($count, 10)
                ->click($count)
                ->waitFor('[role="dialog"] [data-list]', 10)->pause(700);

            expect(strtolower($browser->text('[role="dialog"] [data-drawer-title]')))->toContain('questions — all users');
            expect($browser->script("return document.querySelectorAll('[role=\"dialog\"] [data-list] > li').length;")[0])->toBeGreaterThan(0);

            $browser->screenshot('chatbot-usage-list-'.$shot);

            $overflow = $browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0];
            expect($overflow)->toBeLessThanOrEqual(0);
        }

        // A person, then one of their counts, then back to them.
        $browser->resize(1280, 1000)
            ->visit('http://localhost:8001/reports/chatbot-usage')
            ->waitFor('td[data-cell="identity"] button', 10)
            ->click('td[data-cell="identity"] button')
            ->waitFor('[role="dialog"] [data-section="counts"]', 10)->pause(500)
            ->screenshot('chatbot-usage-person-laptop')
            ->click('[role="dialog"] [data-section="counts"] button')
            ->waitFor('[role="dialog"] [data-list]', 10)
            ->pause(500)
            ->screenshot('chatbot-usage-person-list-laptop');

        expect(strtolower($browser->text('[role="dialog"] header')))->toContain('back to');
    });
});

it('removes one unanswered question from its list at a laptop', function () {
    // Its own throwaway question, the newest so it is first in the list: the
    // dev database's real questions are never touched, and this one is gone
    // for good at the end (2026-10-05: an earlier version removed a real one).
    $mine = ChatLog::withoutGlobalScopes()->create([
        'school_id' => 1, 'user_id' => 1, 'text' => 'dusk throwaway question '.uniqid(),
        'normalized' => 'dusk throwaway question', 'language' => 'en', 'outcome' => 'unanswered',
    ]);

    try {
        chatbotUsageRemoveFirst($mine);
    } finally {
        ChatLog::withoutGlobalScopes()->withTrashed()->whereKey($mine->id)->forceDelete();
    }
});

function chatbotUsageRemoveFirst(ChatLog $mine): void
{
    test()->browse(function (Browser $browser) use ($mine) {
        $browser->resize(1280, 1000)->visit('http://localhost:8001/_dusk/login/1/web');

        $browser->visit('http://localhost:8001/reports/chatbot-usage?list=unanswered')
            ->waitFor('[role="dialog"] [data-list="questions"] [data-remove]', 10)->pause(500);

        $before = $browser->script("return document.querySelectorAll('[role=\"dialog\"] [data-list] > li').length;")[0];
        $browser->screenshot('chatbot-usage-remove-before-laptop');

        $browser->click('[role="dialog"] [data-list="questions"] [data-remove]')
            ->waitFor('[role="alertdialog"]', 10)->pause(400)
            ->screenshot('chatbot-usage-remove-confirm-laptop')
            ->click('[role="alertdialog"] button:last-child')
            ->waitUntilMissing('[role="alertdialog"]', 10)->pause(1200)
            ->screenshot('chatbot-usage-remove-after-laptop');

        $after = $browser->script("return document.querySelectorAll('[role=\"dialog\"] [data-list] > li').length;")[0];
        expect($after)->toBe($before - 1)
            // The one removed was this test's own question.
            ->and(ChatLog::withoutGlobalScopes()->withTrashed()->find($mine->id)?->trashed())->toBeTrue();
    });
}

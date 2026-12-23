<?php

use Laravel\Dusk\Browser;

/*
| The school assistant in a real browser: the window opens from its top bar
| button,
| a question gets a typed-out reply, and on a phone the window is the whole
| screen. English only (owner, 2026-10-22): a Hindi question is asked again
| in English, and the window has no language toggle. Asks only read-only questions - nothing on the record changes.
| Only localhost is licensed, so it signs in and browses there, not APP_URL.
*/

const CHATBOT_HOST = 'http://localhost:8001';

function chatbotOpen(Browser $browser, string $path): Browser
{
    $browser->visit(CHATBOT_HOST.'/_dusk/login/1')
        ->visit(CHATBOT_HOST.$path)
        // Present, not visible: below lg the first match (the top bar one,
        // teleported earlier in the page) is hidden.
        ->waitUntil('document.querySelector("[data-chatbot-open]") !== null', 10)
        // The top bar button from lg up, the round floating one below it.
        ->script('[...document.querySelectorAll("[data-chatbot-open]")].find(b => b.offsetParent !== null || getComputedStyle(b).position === "fixed" && getComputedStyle(b).display !== "none").click();');

    return $browser->waitFor('[wire\\:model="draft"]', 10);
}

it('opens the assistant and types out a reply at 1280', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(1280, 900);

        chatbotOpen($browser, '/attendance')
            ->screenshot('chatbot-welcome-1280')
            // The button sits in the top bar and shows pressed while open.
            ->assertPresent('header #topbar-chatbot [aria-controls="chatbot-window"][aria-expanded="true"]');

        // The window starts just under the top bar and runs to 1rem off the bottom.
        $box = $browser->script('const w = document.querySelector(".u-chat-window").getBoundingClientRect(); const h = document.querySelector("header").getBoundingClientRect(); return [Math.round(w.top - h.bottom), Math.round(window.innerHeight - w.bottom)];')[0];
        expect($box[0])->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual(12)
            ->and($box[1])->toBe(16);

        $browser
            ->type('[wire\\:model="draft"]', 'how do I add a new student')
            ->keys('[wire\\:model="draft"]', '{enter}')
            ->pause(700)
            ->screenshot('chatbot-typing-1280')
            ->pause(3500)
            ->screenshot('chatbot-reply-1280');

        expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])
            ->toBeLessThanOrEqual(0);

        // Quick questions hide from their heading, and come back.
        $browser->click('[aria-controls="chatbot-quick-list"]')->pause(400)
            ->assertMissing('#chatbot-quick-list button')
            ->screenshot('chatbot-quick-hidden-1280')
            ->click('[aria-controls="chatbot-quick-list"]')->pause(400)
            ->assertVisible('#chatbot-quick-list button');
    });
});

it('opens from the top bar button, closes from it and with Escape', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(1280, 900);

        chatbotOpen($browser, '/students')
            ->screenshot('chatbot-topbar-open-1280')
            // The same top bar button closes it again...
            ->click('header [aria-controls="chatbot-window"]')
            ->waitUntilMissing('#chatbot-window', 5)
            ->assertPresent('header [aria-controls="chatbot-window"][aria-expanded="false"]')
            ->screenshot('chatbot-topbar-closed-1280')
            // ...and Escape inside the chat closes it too.
            ->click('header [aria-controls="chatbot-window"]')
            ->waitFor('[wire\\:model="draft"]', 10)
            ->keys('[wire\\:model="draft"]', '{escape}')
            ->waitUntilMissing('#chatbot-window', 5);
    });
});

it('fills the phone screen and asks for a Devanagari question in English at 360', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(360, 740)
            ->visit(CHATBOT_HOST.'/_dusk/login/1')
            ->visit(CHATBOT_HOST.'/students')
            ->waitFor('[data-chatbot-open="floating"]', 10)
            // On a phone the button stays the round one at the bottom right;
            // the top bar has no room and shows none.
            ->assertVisible('[data-chatbot-open="floating"]')
            ->assertMissing('header [data-chatbot-open="topbar"]:not(.hidden)')
            ->screenshot('chatbot-button-360');

        expect($browser->script('return getComputedStyle(document.querySelector(\'header [data-chatbot-open="topbar"]\')).display;')[0])->toBe('none');

        chatbotOpen($browser, '/students')
            ->type('[wire\\:model="draft"]', 'आज कौन अनुपस्थित है')
            ->keys('[wire\\:model="draft"]', '{enter}')
            ->pause(4000)
            ->screenshot('chatbot-reply-360');

        $box = $browser->script('const w = document.querySelector(".u-chat-window").getBoundingClientRect(); return [Math.round(w.width), Math.round(w.height), Math.round(window.visualViewport.width), Math.round(window.visualViewport.height)];')[0];

        // The new reply typed itself out - its bubble is not left empty.
        expect($browser->script('const t = [...document.querySelectorAll("[data-text]")].pop(); return [t.textContent.length, t.dataset.text.length];')[0])
            ->sequence(fn ($typed) => $typed->toBeGreaterThan(0), fn ($full) => $full->toBeGreaterThan(0));

        expect($box[0])->toBe($box[2])
            ->and($box[1])->toBe($box[3]);

        // The reply asks for the question in English, in Roman letters only.
        $reply = $browser->script('return [...document.querySelectorAll("[data-text]")].pop().dataset.text;')[0];
        expect($reply)->toContain('Please ask your question in English')
            ->not->toMatch('/\p{Devanagari}/u');

        // No language toggle, and the window's own words are English (the
        // person's typed question stays as they typed it).
        $browser->assertMissing('#chatbot-window header button[lang="hi-Latn"]');

        expect($browser->script('return /[\u0900-\u097F]/.test([...document.querySelectorAll("#chatbot-window header, #chatbot-window footer, #chatbot-window [data-text], #chatbot-quick-list")].map(e => e.innerText + (e.querySelector("input")?.placeholder ?? "")).join(" "));')[0])->toBeFalse()
            ->and($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])->toBeLessThanOrEqual(0);
    });
});

it('fits the window header at 768 and 1280, with no language toggle', function () {
    $this->browse(function (Browser $browser) {
        foreach ([768, 1280] as $width) {
            $browser->resize($width, 900);

            chatbotOpen($browser, '/attendance')
                ->assertMissing('#chatbot-window header button[lang="hi-Latn"]')
                ->screenshot('chatbot-header-'.$width);

            // The title and close button share one row without spilling.
            $header = $browser->script('const h = document.querySelector("#chatbot-window header"); return [h.scrollWidth, h.clientWidth];')[0];
            expect($header[0])->toBeLessThanOrEqual($header[1]);
        }
    });
});

<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;
use Tests\TestCase;

/*
| Feature tests run against the same database engine as the app. Testing on
| SQLite while shipping on MySQL hides exactly the differences ADR-014 is about
| (strict mode, generated columns, collation, GROUP BY behaviour).
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
| Browser tests drive a real Chrome against the running dev server, so they use
| the development database rather than the test one. They exist to verify what
| a feature test cannot see: that a screen actually holds up at 360, 768 and
| 1280 (ADR-018).
*/

pest()->extend(DuskTestCase::class)->in('Browser');

/*
| Labels, buttons and column headings are uppercased by CSS (.t-label and
| .t-overline), and innerText reflects text-transform - so assertSee('Run by')
| fails against a heading that reads "RUN BY". That has caught four tests now,
| so it gets a helper rather than a fifth patch.
*/
Browser::macro('assertSeeLabel', function (string $text) {
    /** @var Browser $this */
    return $this->assertSee(mb_strtoupper($text));
});

/*
| resize() sets the *window*, and the browser keeps a slice of it for chrome and
| the scrollbar - so resize(768, ...) lands the CSS viewport at about 752 and a
| min-width: 768 rule silently does not apply. This asks the page how wide it
| actually is and corrects, so a test named 768 is testing 768.
*/
Browser::macro('resizeViewport', function (int $width, int $height) {
    /** @var Browser $this */
    $this->resize($width, $height);

    $inner = $this->script('return window.innerWidth;')[0];

    return $inner === $width ? $this : $this->resize($width + ($width - $inner), $height);
});

Browser::macro('waitForLabel', function (string $text, ?int $seconds = null) {
    /** @var Browser $this */
    return $this->waitForText(mb_strtoupper($text), $seconds);
});

/*
| An action on a table row, whether it is a button or an item in the row's
| Actions menu (x-row-actions draws one button for a single action and a menu
| for several, and the menu is teleported to <body>). Tests that reached for
| "the button in the last cell" broke the day a screen gained a second action,
| which is a change in what the row offers, not in what the test is about.
|
| Three steps, and the first one matters: the menu closes on a window scroll,
| so bringing the row into view has to finish before the menu is opened.
*/
Browser::macro('rowAction', function (string $rowText, string $action) {
    /** @var Browser $this */
    $row = json_encode($rowText);
    $wanted = json_encode(mb_strtoupper($action));

    $this->script(<<<JS
        const row = Array.from(document.querySelectorAll("tbody tr")).find(r => r.innerText.includes({$row}));
        if (! row) { throw new Error("no row saying " + {$row}); }
        row.scrollIntoView({ block: "center", behavior: "auto" });
    JS);

    $this->pause(300);

    $this->script(<<<JS
        const row = Array.from(document.querySelectorAll("tbody tr")).find(r => r.innerText.includes({$row}));
        const here = Array.from(row.querySelectorAll("button, a")).find(b => b.innerText.trim().toUpperCase() === {$wanted});
        if (here) { here.click(); } else { row.querySelector('[aria-haspopup="menu"]').click(); }
    JS);

    $this->pause(600);

    // Only the menu that is open: every row has one of its own, teleported to
    // <body> and hidden, and they all say the same things. checkVisibility,
    // not offsetParent - a fixed element has no offsetParent while on screen.
    // Nothing to do here when the row had the action as a button of its own.
    $this->script(<<<JS
        const item = Array.from(document.querySelectorAll('[role="menu"]'))
            .filter(m => (m.checkVisibility ? m.checkVisibility() : m.getBoundingClientRect().height > 0))
            .flatMap(m => Array.from(m.querySelectorAll("button, a")))
            .find(b => b.innerText.trim().toUpperCase() === {$wanted});
        if (item) { item.click(); }
    JS);

    return $this->pause(300);
});

Browser::macro('pressLabel', function (string $text) {
    /** @var Browser $this */
    return $this->press(mb_strtoupper($text));
});

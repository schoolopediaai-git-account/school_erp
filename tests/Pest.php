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

Browser::macro('pressLabel', function (string $text) {
    /** @var Browser $this */
    return $this->press(mb_strtoupper($text));
});

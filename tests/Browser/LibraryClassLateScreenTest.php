<?php

use Laravel\Dusk\Browser;

/*
| A class teacher's late library books, read only (LIBRARY_PLAN.md §12), at
| 360, 768 and 1280 (ADR-018), and the barcode entry on the ID card design
| panel. Runs on the dev database and only reads: user 2 is a teacher who is
| class teacher of a section in a library; user 1 is the super admin.
*/

it('shows a class teacher their class’s late books, read only, at every width', function () {
    $this->browse(function (Browser $browser) {
        $overflow = fn () => $browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0];

        $browser->resize(1280, 900)->visit('http://localhost:8001/_dusk/login/2/web')
            ->visit('http://localhost:8001/library/overdue/my-class')
            ->waitForText('Late library books', 15)
            ->assertSee('You can only look here')
            ->assertDontSee('Remind parents')
            ->assertSee('Late books of my class');

        foreach ([360, 768, 1280] as $width) {
            $browser->resizeViewport($width, 900)->pause(600);
            expect($overflow())->toBeLessThanOrEqual(0, "page scrolls sideways at {$width}");
            $browser->screenshot("library-class-late-{$width}");
        }

        // The librarian's own list stays shut to a teacher.
        $browser->visit('http://localhost:8001/library/overdue')->assertSee('403');
    });
});

it('offers the barcode on the ID card design panel', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(1280, 900)->visit('http://localhost:8001/_dusk/login/1/web')
            ->visit('http://localhost:8001/students/id-cards')
            ->waitForText('Card design', 15)
            ->pause(1500)
            ->script("Array.from(document.querySelectorAll('button')).find(b => b.textContent.includes('Change size'))?.click();");
        $browser->waitUntil("document.body.textContent.includes('Details text size')", 10)->assertSee('Barcode (library card)');

        foreach ([360, 1280] as $width) {
            $browser->resizeViewport($width, 900)->pause(500);
            $browser->script("Array.from(document.querySelectorAll('span')).find(s => s.innerText.trim() === 'Barcode (library card)')?.scrollIntoView({block: 'center'});");
            $browser->pause(300)->screenshot("id-card-design-barcode-{$width}");
        }
    });
});

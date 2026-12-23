<?php

use App\Models\User;
use Laravel\Dusk\Browser;

/*
| The admission document list on a real browser (ADR-018): the public page's
| "Documents to upload online" table and the Documents editor on Admission
| settings, at 360 / 768 / 1280, with no sideways scroll. Read-only: it saves
| nothing.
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

it('shows the document list and its editor at every width', function () {
    $this->browse(function (Browser $browser) {
        foreach (['mobile' => 360, 'tablet' => 768, 'desktop' => 1280] as $band => $width) {
            $browser->resizeViewport($width, 1100)
                ->visit('/admission')
                ->waitFor('table[data-stack]')
                ->script("document.querySelector('table[data-stack]').scrollIntoView()");
            $browser->pause(400)->screenshot("admission-documents-{$band}");
            assertNoSidewaysScroll($browser, "Landing at {$width}");
        }

        $browser->loginAs(User::query()->where('email', 'admin@school.test')->firstOrFail());

        foreach (['mobile' => 360, 'tablet' => 768, 'desktop' => 1280] as $band => $width) {
            $browser->resizeViewport($width, 1100)
                ->visit('/admissions/settings')
                ->waitFor('table[data-stack]')
                ->script("document.querySelector('form[wire\\\\:submit=\"saveDocuments\"]').scrollIntoView()");
            $browser->pause(600)->screenshot("admissions-settings-documents-{$band}");
            assertNoSidewaysScroll($browser, "Settings at {$width}");
        }
    });
});

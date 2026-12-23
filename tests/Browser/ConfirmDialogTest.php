<?php

use Facebook\WebDriver\Exception\NoAlertOpenException;
use Facebook\WebDriver\Exception\NoSuchAlertException;
use Facebook\WebDriver\WebDriverKeys;
use Illuminate\Support\Facades\DB;
use Laravel\Dusk\Browser;

/*
| No browser "localhost says ... OK / Cancel" box anywhere (owner,
| 2026-10-06): every wire:confirm and every script that asked
| window.confirm() now opens the app's own dialog (<x-confirm-dialog />,
| resources/js/app-confirm.js).
|
| Runs on the development site (http://localhost:8001, .env.dusk.local) and
| only ever presses Cancel or answers a confirm that changes nothing, so the
| school's records are untouched.
*/

// Only localhost is licensed; 127.0.0.1 (APP_URL in .env.dusk.local) shows the licence page.
const DIALOG_SITE = 'http://localhost:8001';

/** window.confirm is replaced by a counter: any native ask is caught and refused. */
function watchNativeDialogs(Browser $browser): void
{
    $browser->script('window.__nativeAsks = 0; window.confirm = () => { window.__nativeAsks++; return false; }; window.alert = () => { window.__nativeAsks++; }; window.prompt = () => { window.__nativeAsks++; return null; };');
}

function assertNoNativeDialog(Browser $browser): void
{
    try {
        $text = $browser->driver->switchTo()->alert()->getText();
        $open = true;
    } catch (NoSuchAlertException|NoAlertOpenException) {
        $open = false;
        $text = null;
    }

    expect($open)->toBeFalse("A native dialog is open: {$text}");
    expect($browser->script('return window.__nativeAsks ?? 0;')[0])->toBe(0);
}

function subjectMasterPage(Browser $browser, int $width, int $height): array
{
    $subject = DB::table('subjects')->orderBy('id')->first(['id', 'name']);

    $browser->resize($width, $height)
        ->visit(DIALOG_SITE.'/_dusk/login/1')
        ->visit(DIALOG_SITE.'/settings/subjects?subject='.$subject->id)
        ->waitForText($subject->name, 20)
        ->pause(500);
    watchNativeDialogs($browser);

    return [$subject, (string) $browser->script("return document.querySelector('.t-num')?.innerText ?? '';")[0]];
}

function clickNone(Browser $browser): void
{
    $browser->script("[...document.querySelectorAll('button')].find(b => b.textContent.trim() === 'None').click();");
}

it('asks in the app dialog, and Cancel changes nothing', function () {
    $this->browse(function (Browser $browser) {
        [$subject, $before] = subjectMasterPage($browser, 1280, 900);

        clickNone($browser);
        $browser->waitFor('[role=alertdialog]', 5)->pause(250);
        assertNoNativeDialog($browser);

        $browser->assertSeeIn('#app-confirm-title', 'Take '.$subject->name.' off every class?')
            // A removal: the confirm button is the red one, and it says what it does.
            ->assertVisible('[data-app-confirm] .bg-error')
            ->assertSeeIn('[data-app-confirm] .bg-error', 'TAKE OFF EVERY CLASS')
            ->screenshot('confirm-dialog-1280');

        // The confirm button has the focus; Tab cycles inside the dialog.
        expect($browser->script("return document.activeElement.matches('[data-app-confirm-ok]');")[0])->toBeTrue();
        $browser->driver->getKeyboard()->sendKeys(WebDriverKeys::TAB);
        $browser->driver->getKeyboard()->sendKeys(WebDriverKeys::TAB);
        expect($browser->script("return !!document.activeElement.closest('[role=alertdialog]');")[0])->toBeTrue();

        $browser->click('[data-app-confirm-cancel]')
            ->waitUntilMissing('[role=alertdialog]', 5)
            ->pause(800);

        expect((string) $browser->script("return document.querySelector('.t-num')?.innerText ?? '';")[0])->toBe($before);
        assertNoNativeDialog($browser);

        // Escape is Cancel too.
        clickNone($browser);
        $browser->waitFor('[role=alertdialog]', 5);
        $browser->driver->getKeyboard()->sendKeys(WebDriverKeys::ESCAPE);
        $browser->waitUntilMissing('[role=alertdialog]', 5)->pause(800);
        expect((string) $browser->script("return document.querySelector('.t-num')?.innerText ?? '';")[0])->toBe($before);
        assertNoNativeDialog($browser);
    });
});

it('fits a phone, buttons stacked', function () {
    $this->browse(function (Browser $browser) {
        subjectMasterPage($browser, 360, 780);

        clickNone($browser);
        $browser->waitFor('[role=alertdialog]', 5)->pause(250)
            ->screenshot('confirm-dialog-360');
        assertNoNativeDialog($browser);

        $sideways = $browser->script('return document.documentElement.scrollWidth > window.innerWidth;')[0];
        expect($sideways)->toBeFalse();

        $browser->click('[data-app-confirm-cancel]')->waitUntilMissing('[role=alertdialog]', 5);
    });
});

it('answers a script that asks, Enter for yes and Escape for no', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(1280, 900)->visit(DIALOG_SITE.'/_dusk/login/1')->visit(DIALOG_SITE.'/dashboard')->pause(800);
        watchNativeDialogs($browser);

        $browser->script("window.__answer = 'waiting'; appConfirm({ message: 'Copy the periods? Periods already set here are replaced.', confirmLabel: 'Copy' }).then(ok => window.__answer = ok);");
        $browser->waitFor('[role=alertdialog]', 5)
            ->assertSeeIn('#app-confirm-title', 'Copy the periods?')
            ->assertSeeIn('#app-confirm-body', 'Periods already set here are replaced.');
        $browser->driver->getKeyboard()->sendKeys(WebDriverKeys::ENTER);
        $browser->waitUntilMissing('[role=alertdialog]', 5);
        expect($browser->script('return window.__answer;')[0])->toBeTrue();

        $browser->script("window.__answer = 'waiting'; appConfirm('Remove this photograph?').then(ok => window.__answer = ok);");
        $browser->waitFor('[role=alertdialog]', 5);
        $browser->driver->getKeyboard()->sendKeys(WebDriverKeys::ESCAPE);
        $browser->waitUntilMissing('[role=alertdialog]', 5);
        expect($browser->script('return window.__answer;')[0])->toBeFalse();

        // Two asked at once are answered one after the other.
        $browser->script("window.__answers = []; appConfirm('First?').then(ok => window.__answers.push(['first', ok])); appConfirm('Second?').then(ok => window.__answers.push(['second', ok]));");
        $browser->waitFor('[role=alertdialog]', 5)->assertSeeIn('#app-confirm-title', 'First?')
            ->click('[data-app-confirm-cancel]')->pause(300)
            ->waitFor('[role=alertdialog]', 5)->assertSeeIn('#app-confirm-title', 'Second?')
            ->click('[data-app-confirm-cancel]')->waitUntilMissing('[role=alertdialog]', 5);
        expect($browser->script('return window.__answers;')[0])->toBe([['first', false], ['second', false]]);

        assertNoNativeDialog($browser);
    });
});

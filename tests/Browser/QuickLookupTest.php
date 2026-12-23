<?php

use App\Models\Lookup;
use App\Models\User;
use Laravel\Dusk\Browser;

/*
| "+ Add to …" under a list dropdown, driven for real: the popup adds the value
| and the dropdown shows it, chosen, without a page refresh. A feature test can
| prove the event is sent; only a browser proves the dropdown hears it - and
| that Livewire's redraw of the form afterwards does not take the choice away.
|
| Runs against the development server and database (.env.dusk.local), so every
| value it adds is removed again at the end.
*/

function quickLookupSignIn(Browser $browser): Browser
{
    // The development database's admin, without its password.
    return $browser->loginAs(User::query()->where('email', 'admin@school.test')->firstOrFail());
}

/** Add a value through the popup under one dropdown, and read the dropdown back. */
function quickAdd(Browser $browser, string $field, string $name): array
{
    $browser->waitFor('[data-quick-add="'.$field.'"]')
        // Clear of the form's sticky footer.
        ->script("document.querySelector('[data-quick-add=\"{$field}\"]').scrollIntoView({ block: 'center' })");

    $browser->click('[data-quick-add="'.$field.'"]')
        ->waitFor('[aria-labelledby="quick-lookup-title"]')
        ->type('name', $name)
        ->click('[aria-labelledby="quick-lookup-title"] button[type="submit"]')
        ->waitUntilMissing('[aria-labelledby="quick-lookup-title"]')
        // The form's own redraw, when the dropdown saves as it changes.
        ->pause(800);

    $id = str_replace('-', '.', $field);

    return $browser->script("
        const select = document.getElementById('{$id}');
        return { value: select.value, labels: Array.from(select.options).map((o) => o.text) };
    ")[0];
}

it('adds a value to a dropdown that saves as it changes, and keeps it chosen after the form redraws', function () {
    $name = 'ZZ Probe '.substr(md5((string) microtime(true)), 0, 6);

    try {
        $this->browse(function (Browser $browser) use ($name) {
            quickLookupSignIn($browser->resize(1280, 1000))->visit('/students/create');

            $state = quickAdd($browser, 'form-admission_type_code', $name);

            expect($state['labels'])->toContain($name)
                ->and($state['value'])->toBe(Lookup::query()->where('type', 'admission_type')->where('name', $name)->value('code'));

            $browser->assertSeeIn('button[aria-controls="form-admission_type_code-listbox"]', $name);
        });
    } finally {
        Lookup::query()->where('name', $name)->delete();
    }
});

it('adds a value to a dropdown that waits for the next step, and keeps it through that step', function () {
    $name = 'ZZ Probe '.substr(md5((string) microtime(true)), 0, 6);

    try {
        $this->browse(function (Browser $browser) use ($name) {
            quickLookupSignIn($browser->resize(1280, 1000))->visit('/students/create?step=2');

            $state = quickAdd($browser, 'form-religion_code', $name);

            expect($state['labels'])->toContain($name)
                ->and($state['value'])->toBe(Lookup::query()->where('type', 'religion')->where('name', $name)->value('code'));

            $browser->assertSeeIn('button[aria-controls="form-religion_code-listbox"]', $name);
        });
    } finally {
        Lookup::query()->where('name', $name)->delete();
    }
});

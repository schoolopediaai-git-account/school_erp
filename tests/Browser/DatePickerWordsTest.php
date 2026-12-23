<?php

use App\Models\User;
use Laravel\Dusk\Browser;

/*
| The calendar's words - months, weekdays, its refusals - come from the server
| through __(), so Settings -> Content can reword them like any other text.
| Driven for real, because the words are drawn by the browser.
*/

it('draws the calendar with the words the server sends, and refuses in them', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(1280, 1000)
            ->loginAs(User::query()->where('email', 'admin@school.test')->firstOrFail())
            ->visit('/students/create?step=2')
            ->waitForText('Student details')
            ->click('button[aria-label="Open calendar"]')
            ->waitFor('[role="dialog"]');

        $words = $browser->script(<<<'JS'
            const el = document.querySelector('[x-data^="datePicker"]');
            const d = Alpine.$data(el);
            return { months: d.months.length, first: d.months[0], weekday: d.weekdays[0], future: d.words.future };
        JS)[0];

        expect($words)->toEqual(['months' => 12, 'first' => 'January', 'weekday' => 'Mo', 'future' => 'This date cannot be in the future.']);
    });
});

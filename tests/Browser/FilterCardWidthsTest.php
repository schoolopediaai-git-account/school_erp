<?php

use Laravel\Dusk\Browser;

/*
| Filter cards with a From / To date range use one compact layout: the
| fields sit side by side in fixed widths from 640 up and wrap when the line
| is full; below 640 each field is the full width. Read-only: it only opens
| the pages.
*/

dataset('filter pages', [
    'tc-fee-adjustments' => ['/reports/fees/tc-adjustments', 'tc-adjust'],
    'fee-concessions' => ['/reports/fees/concessions', 'fee-concessions'],
    'fee-collection' => ['/reports/fees/collection?show=receipts', 'fee-collection'],
    'day-book' => ['/accounts/day-book', 'day-book'],
    'visitor-report' => ['/front-desk/visitors/report', 'visitor-report'],
    'chatbot-usage' => ['/reports/chatbot-usage', 'chatbot-usage'],
    'bank-closing' => ['/accounts/bank', 'bank-closing'],
    'bank-petty' => ['/accounts/bank?tab=petty', 'bank-petty'],
    'bank-cheques' => ['/accounts/bank?tab=cheques', 'bank-cheques'],
    'enquiries' => ['/admissions/enquiries', 'enquiries'],
    'enquiry-report' => ['/admissions/enquiries/report', 'enquiry-report'],
    'appointments' => ['/front-desk/appointments?when=custom', 'appointments'],
    'complaints' => ['/front-desk/complaints', 'complaints'],
    'inventory-entries' => ['/inventory/entries?period=custom', 'inventory-entries'],
    'activity-log' => ['/settings/activity', 'activity-log'],
    'chat-log' => ['/settings/chat-log', 'chat-log'],
]);

it('filter widths', function (string $path, string $shot) {
    $this->browse(function (Browser $browser) use ($path, $shot) {
        $browser->resize(1280, 1000)->visit('http://localhost:8001/_dusk/login/1/web');

        foreach ([[1280, 1100, 'laptop'], [360, 2400, 'phone']] as [$width, $height, $label]) {
            $browser->resize($width, $height)
                ->visit('http://localhost:8001'.$path)
                ->waitFor('h1', 15)->pause(1500);

            $browser->screenshot('filters-'.$shot.'-'.$label);

            expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])->toBeLessThanOrEqual(0);

            // The wrapper that holds the From date: every field in it.
            $widths = $browser->script(<<<'JS'
                const from = document.querySelector('[name="from"], [id="from"], [wire\\:model\\.live="from"], [wire\\:model="from"]');
                const row = from ? from.closest('.flex.flex-wrap.gap-4') : null;
                if (! row) return null;
                return [...row.children].filter(c => c.classList.contains('w-full')).map(c => Math.round(c.getBoundingClientRect().width));
            JS)[0];

            file_put_contents(__DIR__.'/screenshots/filters-widths.log', sprintf("%s @%d: %s\n", $shot, $width, json_encode($widths)), FILE_APPEND);
            expect($widths)->not->toBeNull()->not->toBeEmpty();

            if ($width === 1280) {
                // 11rem selects and dates, 16rem search: never wider.
                foreach ($widths as $w) {
                    expect(in_array($w, [144, 176, 256], true))->toBeTrue();
                }
            } else {
                expect(count(array_unique($widths)))->toBe(1);
            }
        }
    });
})->with('filter pages');

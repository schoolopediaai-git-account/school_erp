<?php

use Laravel\Dusk\Browser;

/*
| Class-wise fees (M08-63): Fee setup (the class fee chart first), the Excel import
| page and Collect fees open at the three widths of ADR-018 with Livewire and
| Alpine running, no script error in the console, and no sideways scroll.
| Read-only - nothing is saved on the dev database.
*/

dataset('class-wise-widths', [360, 768, 1280]);

it('opens the class-wise fee screens with their scripts running', function (int $width) {
    $pages = [
        'chart' => '/fees/setup',
        'fine' => '/fees/setup?tab=fine',
        'overview' => '/fees/setup?tab=overview',
        'import' => '/fees/setup/import',
        'collect' => '/fees/collect',
    ];

    $this->browse(function (Browser $browser) use ($width, $pages) {
        $browser->resize($width, 1000)->visit('http://localhost:8001/_dusk/login/1/web');

        foreach ($pages as $name => $path) {
            $browser->visit('http://localhost:8001'.$path)->pause(1200);

            $overflow = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];
            $running = $browser->script('return typeof window.Alpine !== "undefined" && typeof window.Livewire !== "undefined";')[0];
            $errors = collect($browser->driver->manage()->getLog('browser'))
                ->filter(fn (array $entry) => $entry['level'] === 'SEVERE')
                ->pluck('message')
                ->all();
            $browser->screenshot("fees-class-wise-$name-$width");

            $browser->assertDontSee('Server Error');
            expect($running)->toBeTrue("Livewire / Alpine not running on $path");
            expect($errors)->toBe([], "$path logs script errors at $width");
            expect($overflow)->toBeLessThanOrEqual(0, "$path scrolls sideways by {$overflow}px at $width");
        }
    });
})->with('class-wise-widths');

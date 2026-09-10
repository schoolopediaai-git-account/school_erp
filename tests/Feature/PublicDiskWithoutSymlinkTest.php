<?php

use Illuminate\Support\Facades\Storage;

/*
| The public disk has to work on a host where `php artisan storage:link` cannot
| be run - no shell - and where the subfolder .htaccess denies /storage anyway.
| Its URL points at a route that streams the file instead.
*/

it('gives the public disk a URL that does not depend on a symlink', function () {
    $url = Storage::disk('public')->url('brochure.pdf');

    expect($url)->toBe(url('public-files/brochure.pdf'))
        // Absolute: a root-relative "/…" resolves against the domain root, not
        // the subfolder the app is served from.
        ->and($url)->toStartWith('http')
        ->and($url)->not->toContain('/storage/');
});

it('serves a file from the public disk through the application', function () {
    Storage::disk('public')->put('notices/holiday.txt', 'School closed on Monday.');

    $response = $this->get('/public-files/notices/holiday.txt');

    $response->assertOk();

    expect($response->streamedContent())->toBe('School closed on Monday.');

    Storage::disk('public')->delete('notices/holiday.txt');
});

it('serves it to a guest, because a public file is public', function () {
    Storage::disk('public')->put('logo.txt', 'mark');

    $this->assertGuest();
    $this->get('/public-files/logo.txt')->assertOk();

    Storage::disk('public')->delete('logo.txt');
});

it('refuses a path that tries to climb out of the disk', function () {
    // ../../.env is the whole reason a file-serving route gets written
    // carefully rather than quickly.
    $this->get('/public-files/../../.env')->assertNotFound();
    $this->get('/public-files/notices/../../../.env')->assertNotFound();
});

it('404s a file that is not there', function () {
    $this->get('/public-files/nothing.txt')->assertNotFound();
});

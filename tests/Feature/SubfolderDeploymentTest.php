<?php

use App\Models\User;

/*
| The application is served from a subfolder in production -
| schoolopedia.ai.in/school-erp - and Livewire is the one part of the stack that
| does not survive that on its own.
|
| Both of its URLs come from a route's raw URI with the base path stripped
| (FrontendAssets::js and HandleRequests::getUpdateUri each ask the URL
| generator for absolute:false). The browser then resolves "/livewire/..."
| against the domain root, gets a 404, and nothing works: no Livewire, no
| Alpine, and every x-cloak element stays hidden. The live dashboard rendered
| with perfect CSS and no sidebar at all.
|
| These tests fail if somebody removes the two lines in the layout that fix it.
*/

beforeEach(function () {
    $this->user = User::factory()->create();
});

it('points Livewire at the application, not at the domain root', function () {
    $html = $this->actingAs($this->user)->get('/dashboard')->getContent();

    preg_match('/<script src="([^"]+livewire[^"]*)"/', $html, $script);

    expect($script[1] ?? '')->toStartWith('http')
        // A bare "/livewire/..." is the bug: correct only at the domain root.
        ->and($script[1] ?? '')->not->toStartWith('/livewire');
});

it('gives Livewire an update endpoint that carries the base path', function () {
    $html = $this->actingAs($this->user)->get('/dashboard')->getContent();

    expect($html)->toContain('data-update-uri="'.url('livewire/update').'"');
});

it('puts our update-uri ahead of Livewire’s own, because the first one wins', function () {
    // Livewire reads document.querySelector('[data-update-uri]') - the first
    // element in document order. Ours is a meta in the head; Livewire writes
    // its own root-relative one on the script tag at the end of the body. Swap
    // the order and the bug comes back silently.
    $html = $this->actingAs($this->user)->get('/dashboard')->getContent();

    $ours = strpos($html, 'data-update-uri="'.url('livewire/update').'"');
    $livewires = strpos($html, 'data-update-uri="/livewire/update"');

    expect($ours)->not->toBeFalse()
        ->and($livewires)->not->toBeFalse()
        ->and($ours)->toBeLessThan($livewires);
});

it('asks for the script filename Livewire actually registered', function () {
    // Livewire serves livewire.js while app.debug is on and livewire.min.js
    // when it is off. Hardcoding the minified name 404s in development and
    // works in production, which is the worst way round to find out.
    $expected = config('app.debug') ? 'livewire/livewire.js' : 'livewire/livewire.min.js';

    expect($this->actingAs($this->user)->get('/dashboard')->getContent())
        ->toContain('<script src="'.url($expected));
});

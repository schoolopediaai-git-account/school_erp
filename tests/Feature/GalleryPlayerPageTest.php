<?php

/*
| The mobile app's Gallery video player page (GalleryPlayerController).
|
| YouTube plays only when a real site embeds it, so the app opens this page
| in its web view. It must open without signing in, carry nothing of the
| school's, and put nothing in the page but a checked video id.
*/

it('opens without signing in and embeds the video', function () {
    $response = $this->get('/gallery/player/azQ2R-5pSJo?mute=1&start=12');

    $response->assertOk()
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertSee('https://www.youtube.com/iframe_api', false)
        ->assertSee('"video":"azQ2R-5pSJo","muted":true,"start":12', false)
        ->assertSee('window.galleryPlayer', false);

    expect($response->headers->get('Content-Security-Policy'))
        ->toContain("default-src 'none'")
        ->toContain('frame-src https://www.youtube.com');
});

it('starts with sound and from the beginning unless told otherwise', function () {
    $this->get('/gallery/player/CTtov0tcufY?start=-5')
        ->assertOk()
        ->assertSee('"video":"CTtov0tcufY","muted":false,"start":0', false);
});

it('sets no cookie and starts no session', function () {
    $response = $this->get('/gallery/player/Mjbr_4QUYNo');

    $response->assertOk();
    expect($response->headers->getCookies())->toBe([]);
});

it('refuses anything that is not a YouTube video id', function (string $id) {
    $this->get('/gallery/player/'.$id)->assertNotFound();
})->with([
    'too short' => ['abc'],
    'too long' => ['abcdefghijkl'],
    'script' => ['<script>xx'],
    'quote' => ['abc"defghij'],
]);

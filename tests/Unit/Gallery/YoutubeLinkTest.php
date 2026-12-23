<?php

use App\Support\Gallery\YoutubeLink;

/*
| The YouTube link pasted into a Gallery video post (gallery-plan.md 9): the
| video id out of every usual shape of link, and nothing out of anything else.
*/

it('finds the video id in :dataset', function (string $url) {
    expect(YoutubeLink::videoId($url))->toBe('dQw4w9WgXcQ');
})->with([
    'a watch link' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
    'a watch link with extra parameters first' => 'https://www.youtube.com/watch?feature=share&v=dQw4w9WgXcQ&t=42s',
    'a watch link with a playlist after' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ&list=PL123&index=2',
    'the mobile site' => 'https://m.youtube.com/watch?v=dQw4w9WgXcQ',
    'YouTube Music' => 'https://music.youtube.com/watch?v=dQw4w9WgXcQ',
    'no www' => 'https://youtube.com/watch?v=dQw4w9WgXcQ',
    'no https' => 'www.youtube.com/watch?v=dQw4w9WgXcQ',
    'plain http' => 'http://youtube.com/watch?v=dQw4w9WgXcQ',
    'a short link' => 'https://youtu.be/dQw4w9WgXcQ',
    'a short link with share parameters' => 'https://youtu.be/dQw4w9WgXcQ?si=AbCdEf123&t=5',
    'a Shorts link' => 'https://www.youtube.com/shorts/dQw4w9WgXcQ',
    'a Shorts link with parameters' => 'https://youtube.com/shorts/dQw4w9WgXcQ?feature=share',
    'an embed link' => 'https://www.youtube.com/embed/dQw4w9WgXcQ',
    'a no-cookie embed link' => 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?rel=0',
    'a live link' => 'https://www.youtube.com/live/dQw4w9WgXcQ',
    'spaces around it' => "  https://youtu.be/dQw4w9WgXcQ \n",
    'a capital host' => 'https://WWW.YOUTUBE.COM/watch?v=dQw4w9WgXcQ',
]);

it('keeps the id exactly, dashes and underscores included', function () {
    expect(YoutubeLink::videoId('https://youtu.be/a-B_c1D2e3F'))->toBe('a-B_c1D2e3F');
});

it('finds nothing in :dataset', function (string $url) {
    expect(YoutubeLink::videoId($url))->toBeNull();
})->with([
    'an empty string' => '',
    'plain words' => 'my video',
    'another site' => 'https://vimeo.com/123456789',
    'a look-alike host' => 'https://youtube.com.evil.example/watch?v=dQw4w9WgXcQ',
    'a channel' => 'https://www.youtube.com/channel/UCuAXFkgsw1L7xaCfnd5JJOw',
    'a playlist only' => 'https://www.youtube.com/playlist?list=PL123',
    'the home page' => 'https://www.youtube.com/',
    'a watch link without v' => 'https://www.youtube.com/watch?feature=share',
    'an id too short' => 'https://youtu.be/dQw4w9WgXc',
    'an id too long' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQQ',
    'an id with a bad character' => 'https://youtu.be/dQw4w9WgX$Q',
    'a script' => 'javascript:alert(1)',
]);

it('builds the watch and thumbnail links back from the id', function () {
    expect(YoutubeLink::watchUrl('dQw4w9WgXcQ'))->toBe('https://www.youtube.com/watch?v=dQw4w9WgXcQ')
        ->and(YoutubeLink::thumbnailUrl('dQw4w9WgXcQ'))->toBe('https://i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg');
});

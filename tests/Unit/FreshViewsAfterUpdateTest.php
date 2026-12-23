<?php

use App\Support\Deploy\FreshViewsAfterUpdate;

/*
| After an update the compiled views go once, so the new screens show on an
| FTP-only host (owner 2026-11-16, Patan 1.27.1 kept the old screens).
| Runs in a temporary folder of its own.
*/

beforeEach(function () {
    $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'fresh-views-'.uniqid();
    mkdir($this->dir.DIRECTORY_SEPARATOR.'views', 0777, true);

    $this->version = $this->dir.DIRECTORY_SEPARATOR.'VERSION';
    $this->views = $this->dir.DIRECTORY_SEPARATOR.'views';
    $this->marker = $this->dir.DIRECTORY_SEPARATOR.'views-version';

    $this->compile = function (string $name) {
        file_put_contents($this->views.DIRECTORY_SEPARATOR.$name.'.php', '<?php // compiled');
    };
});

afterEach(function () {
    foreach (array_diff(scandir($this->views) ?: [], ['.', '..']) as $f) {
        unlink($this->views.DIRECTORY_SEPARATOR.$f);
    }
    rmdir($this->views);
    foreach (glob($this->dir.DIRECTORY_SEPARATOR.'*') ?: [] as $f) {
        unlink($f);
    }
    rmdir($this->dir);
});

it('clears the compiled views once when VERSION changes, then leaves them', function () {
    file_put_contents($this->version, "1.27.0\n");
    ($this->compile)('a');

    // First request on a server that never recorded a version: cleared once.
    expect(FreshViewsAfterUpdate::check($this->version, $this->views, $this->marker))->toBeTrue()
        ->and(glob($this->views.'/*.php'))->toBe([])
        ->and(trim(file_get_contents($this->marker)))->toBe('1.27.0');

    // The same version: views made since are kept.
    ($this->compile)('b');
    expect(FreshViewsAfterUpdate::check($this->version, $this->views, $this->marker))->toBeFalse()
        ->and(glob($this->views.'/*.php'))->toHaveCount(1);

    // An update arrives: cleared again, and the new version written down.
    file_put_contents($this->version, '1.27.1');
    expect(FreshViewsAfterUpdate::check($this->version, $this->views, $this->marker))->toBeTrue()
        ->and(glob($this->views.'/*.php'))->toBe([])
        ->and(trim(file_get_contents($this->marker)))->toBe('1.27.1');
});

it('does nothing without a VERSION file, and leaves other files alone', function () {
    ($this->compile)('a');
    file_put_contents($this->views.DIRECTORY_SEPARATOR.'.gitignore', "*\n");

    expect(FreshViewsAfterUpdate::check($this->version, $this->views, $this->marker))->toBeFalse()
        ->and(glob($this->views.'/*.php'))->toHaveCount(1);

    file_put_contents($this->version, '1.27.2');
    FreshViewsAfterUpdate::check($this->version, $this->views, $this->marker);

    expect(is_file($this->views.DIRECTORY_SEPARATOR.'.gitignore'))->toBeTrue();
});

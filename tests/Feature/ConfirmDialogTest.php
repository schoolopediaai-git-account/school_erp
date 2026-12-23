<?php

use Illuminate\Support\Facades\Blade;

/*
| <x-confirm-dialog />: the one dialog every wire:confirm and "leave without
| saving?" asks (resources/js/app-confirm.js), instead of the browser's own
| "localhost says ..." box. The browser behaviour is in
| tests/Browser/ConfirmDialogTest.php; this checks what the server sends.
*/

it('draws an alertdialog with Cancel, both confirm styles and its translated defaults', function () {
    $html = Blade::render('<x-confirm-dialog />');

    expect($html)->toContain('data-app-confirm')
        ->toContain('x-data="confirmDialog"')
        ->toContain('role="alertdialog"')
        ->toContain('aria-modal="true"')
        ->toContain('aria-labelledby="app-confirm-title"')
        ->toContain('data-app-confirm-cancel')
        ->toContain('data-default-title="Please confirm"')
        ->toContain('data-leave-title="Leave without saving?"')
        // Above drawers (z-50) and the chat (z-55), under toasts (z-60).
        ->toContain('z-[58]')
        ->and(substr_count($html, 'x-on:click="answer(true)"'))->toBe(2);
});

it('is on every layout that runs Livewire', function (string $layout) {
    $source = file_get_contents(resource_path("views/components/layouts/{$layout}.blade.php"));

    expect($source)->toContain('<x-confirm-dialog />');
})->with(['app', 'public']);

it('keeps a row action confirm on the button for the dialog to read', function () {
    $html = Blade::render('<x-row-actions :actions="$actions" />', ['actions' => [
        ['label' => 'Remove', 'click' => 'remove(3)', 'confirm' => 'Remove Term 1?', 'danger' => true],
    ]]);

    expect($html)->toContain('wire:confirm="Remove Term 1?"')
        // Red: the dialog's confirm button turns red for it.
        ->toContain('text-error');
});

it('leaves no native confirm, alert or prompt in the views or scripts', function () {
    $hits = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path()));

    foreach ($files as $file) {
        if (! $file->isFile() || ! preg_match('/\.(php|js)$/', $file->getFilename())) {
            continue;
        }
        // The dialog's own fallback for a page without it.
        if ($file->getFilename() === 'app-confirm.js') {
            continue;
        }

        foreach (file($file->getPathname()) as $n => $line) {
            // A call with something to ask: confirm('...'), window.alert(x).
            // The clock picker's own confirm() method takes nothing.
            if (preg_match('/(?<![\w$.])(?:window\.)?(?:confirm|alert|prompt)\(\s*[^)\s]/', $line)
                && ! preg_match('/^\s*(\*|\/\/|\{\{--)/', $line)) {
                $hits[] = $file->getFilename().':'.($n + 1).': '.trim($line);
            }
        }
    }

    expect($hits)->toBe([]);
});

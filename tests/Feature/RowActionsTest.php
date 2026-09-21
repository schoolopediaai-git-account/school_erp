<?php

use Illuminate\Support\Facades\Blade;

/*
| x-row-actions: a row with more than one action gets one "Actions" menu; a
| row with one gets just that button.
*/

it('puts two or more actions in one menu, removing last', function () {
    $html = Blade::render('<x-row-actions :actions="$actions" />', ['actions' => [
        ['label' => 'Delete', 'click' => "\$set('confirmingDelete', 4)", 'danger' => true],
        ['label' => 'Edit', 'click' => 'edit(4)', 'active' => true],
        null,
        ['label' => 'Profile', 'href' => 'http://example.test/staff/4'],
    ]]);

    expect($html)->toContain('x-data="rowActions"')
        ->toContain('aria-haspopup="menu"')
        ->toContain('x-teleport="body"')
        ->toContain('wire:click="edit(4)"')
        ->toContain('href="http://example.test/staff/4"')
        ->toContain('wire:navigate')
        ->toContain('role="separator"')
        ->and(substr_count($html, 'role="menuitem"'))->toBe(3)
        ->and(strpos($html, '>Delete<'))->toBeGreaterThan(strpos($html, '>Profile<'));
});

it('shows a lone action as its own button', function () {
    $html = Blade::render('<x-row-actions :actions="$actions" />', ['actions' => [
        ['label' => 'Deactivate', 'click' => 'toggleActive(7)'],
        null,
    ]]);

    expect($html)->not->toContain('rowActions')
        ->toContain('<button')
        ->toContain('wire:click="toggleActive(7)"')
        ->toContain('Deactivate');
});

it('renders nothing when there is nothing to do', function () {
    expect(trim(Blade::render('<x-row-actions :actions="[null]" />')))->toBe('');
});

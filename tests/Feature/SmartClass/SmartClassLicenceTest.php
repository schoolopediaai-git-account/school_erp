<?php

use App\Livewire\Settings\Licence;
use App\Support\License\LicenseModules;
use Insidedigit\ErpLicence\LicenseState;

/*
| Smart class licence codes (smart-class-elibrary-plan.md 4): smart_class is
| the group, smart_elibrary / smart_games / smart_quiz its sub-modules. A
| sub-module works only when smart_class is on too. All four are paid add-ons
| (plan 15, Q1): unlike every other code they are OFF unless the licence names
| them - a licence (file or online answer) that does not know them must not
| switch them on.
|
| Checked on LicenseState and LicenseModules directly: the abilities
| themselves belong to another task, so the ability names below are only
| examples of each prefix.
*/

const SMART_CODES = ['smart_class', 'smart_elibrary', 'smart_games', 'smart_quiz'];

const SMART_ABILITIES = [
    'smartclass.subjects', 'smartclass.subjects:add',
    'elibrary.view', 'elibrary.manage', 'elibrary.child',
    'games.view', 'games.child',
    'quiz.view', 'quiz.child',
];

/** An allowed licence with these modules on, issued knowing $catalogue. */
function smartLicence(array $modules, ?array $catalogue = LicenseModules::CODES): LicenseState
{
    return new LicenseState(reason: null, modules: $modules, catalogue: $catalogue);
}

it('knows all four Smart class codes, with the group and its parts in MAP', function () {
    expect(LicenseState::MODULES)->toContain(...SMART_CODES)
        // Gallery (gallery-plan.md 7, Q5) is a paid add-on of its own after them.
        ->and(LicenseState::OPT_IN_MODULES)->toBe([...SMART_CODES, 'gallery'])
        ->and(LicenseModules::MAP['smart_class'])->toBe(['smartclass.*', 'elibrary.*', 'games.*', 'quiz.*'])
        ->and(LicenseModules::MAP['smart_elibrary'])->toBe(['elibrary.*'])
        ->and(LicenseModules::MAP['smart_games'])->toBe(['games.*'])
        ->and(LicenseModules::MAP['smart_quiz'])->toBe(['quiz.*'])
        // Every code the package knows has a line in MAP, and the other way round.
        ->and(array_keys(LicenseModules::MAP))->toEqualCanonicalizing(LicenseState::MODULES);
});

it('takes every Smart class ability away when smart_class is off, whatever the sub-module ticks say', function () {
    $state = smartLicence(array_values(array_diff(LicenseModules::CODES, ['smart_class'])));

    // The sub-modules are listed, but with Smart class off they are off too -
    // on the Licence page as much as in the menu.
    expect($state->disabledModules())->toBe(SMART_CODES)
        ->and($state->hasModule('smart_elibrary'))->toBeFalse()
        ->and($state->hasModule('smart_games'))->toBeFalse()
        ->and($state->hasModule('smart_quiz'))->toBeFalse()
        ->and(LicenseModules::strip([...SMART_ABILITIES, 'students.view', 'library.counter'], $state->disabledModules()))
        ->toBe(['students.view', 'library.counter']);

    foreach (SMART_ABILITIES as $ability) {
        expect(LicenseModules::isOff($ability, ['smart_class']))->toBeTrue();
    }
});

it('takes only the E-library away when smart_elibrary alone is off - Smart class subjects, Games and Quiz stay', function () {
    $state = smartLicence(array_values(array_diff(LicenseModules::CODES, ['smart_elibrary'])));

    expect($state->disabledModules())->toBe(['smart_elibrary'])
        ->and(LicenseModules::strip(SMART_ABILITIES, $state->disabledModules()))
        ->toBe(['smartclass.subjects', 'smartclass.subjects:add', 'games.view', 'games.child', 'quiz.view', 'quiz.child']);
});

it('takes only :dataset away when that sub-module alone is off', function (string $code, string $prefix) {
    $kept = LicenseModules::strip(SMART_ABILITIES, [$code]);

    expect(collect($kept)->filter(fn (string $a) => str_starts_with($a, $prefix))->all())->toBe([])
        ->and($kept)->toContain('smartclass.subjects')
        ->and(count($kept))->toBe(count(SMART_ABILITIES) - collect(SMART_ABILITIES)->filter(fn (string $a) => str_starts_with($a, $prefix))->count());
})->with([
    'Games' => ['smart_games', 'games.'],
    'Quiz' => ['smart_quiz', 'quiz.'],
]);

it('keeps every Smart class ability when all four codes are on', function () {
    $state = smartLicence(LicenseModules::CODES);

    expect($state->disabledModules())->toBe([])
        ->and(LicenseModules::strip(SMART_ABILITIES, $state->disabledModules()))->toBe(SMART_ABILITIES);
});

it('keeps the Smart class codes off when the licence does not know them - an ERP updated before the License server', function () {
    // The License server before its update: neither the list nor the
    // catalogue names the smart codes. Any other code it does not know stays
    // on; these four stay off.
    $old = array_values(array_diff(LicenseModules::CODES, SMART_CODES));
    $state = smartLicence($old, $old);

    expect($state->disabledModules())->toBe(SMART_CODES)
        ->and(LicenseModules::strip(SMART_ABILITIES, $state->disabledModules()))->toBe([]);

    foreach (SMART_CODES as $code) {
        expect($state->hasModule($code))->toBeFalse();
    }
});

it('keeps the Smart class codes off on an old file with no catalogue, while other newer modules stay on', function () {
    $state = smartLicence(LicenseState::FIRST_MODULES, null);

    expect($state->hasModule('library'))->toBeTrue()
        ->and($state->hasModule('staff_chat'))->toBeTrue()
        // Gallery, the other paid add-on, is off on such a file too.
        ->and($state->disabledModules())->toBe([...SMART_CODES, 'gallery']);
});

it('switches a Smart class code on only when the licence lists it', function () {
    $state = smartLicence([...LicenseState::FIRST_MODULES, 'smart_class', 'smart_elibrary'], null);

    expect($state->hasModule('smart_class'))->toBeTrue()
        ->and($state->hasModule('smart_elibrary'))->toBeTrue()
        ->and($state->hasModule('smart_games'))->toBeFalse()
        ->and($state->hasModule('smart_quiz'))->toBeFalse()
        ->and(LicenseModules::strip(SMART_ABILITIES, $state->disabledModules()))
        ->toBe(['smartclass.subjects', 'smartclass.subjects:add', 'elibrary.view', 'elibrary.manage', 'elibrary.child']);
});

it('names all four codes in easy words on Settings -> Licence', function () {
    expect(Licence::moduleLabel('smart_class'))->toBe('Smart class')
        ->and(Licence::moduleLabel('smart_elibrary'))->toBe('Smart class – E-library')
        ->and(Licence::moduleLabel('smart_games'))->toBe('Smart class – Games')
        ->and(Licence::moduleLabel('smart_quiz'))->toBe('Smart class – Quiz');
});

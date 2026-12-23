<?php

use App\Livewire\Admissions\AdmissionSettings;
use App\Livewire\Admissions\ScanUpload;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

require_once __DIR__.'/Admissions/helpers.php';

/*
| "Show me how" on Scan paper forms and Admission settings: each page hands
| its view a walk-through, shows the button, and every balloon points at a
| thing that is really on the page (x-guide skips one that is not, so a typo
| in a target would silently drop a step).
|
| Targets that are conditional on purpose:
| - admissions-scan: scan-pages and scan-remove - only once files are chosen
|   (tested with that state below).
| - admissions-settings: settings-order - on the first document row, so only
|   when the school has document rules (the setup seeds them).
*/

beforeEach(function () {
    admissionSetup($this);
    $this->actingAs($this->admin);
});

/**
 * The page's guide is there, "Show me how" is shown, and every target the
 * page has not been told to leave out is in the HTML.
 *
 * @param  list<string>  $conditional
 */
function assertAdmissionsSetupGuide(Testable $page, array $conditional = []): void
{
    $steps = $page->viewData('guide');
    $html = $page->html();

    expect($steps)->toBeArray()->not->toBeEmpty()
        ->and(count($steps))->toBeGreaterThanOrEqual(3)->toBeLessThanOrEqual(6)
        ->and($html)->toContain('Show me how');

    foreach ($steps as $step) {
        expect($step['title'] ?? '')->not->toBe('')
            ->and($step['body'] ?? '')->not->toBe('');

        if (! isset($step['target'])) {
            continue;
        }

        expect($step['target'])->toMatch('/^\[data-guide="[a-z-]+"\]$/');
        $name = (string) preg_replace('/^\[data-guide="([a-z-]+)"\]$/', '$1', $step['target']);

        if (! in_array($name, $conditional, true)) {
            expect($html)->toContain('data-guide="'.$name.'"');
        }
    }
}

it('walks through Scan paper forms, the page list once files are chosen', function () {
    assertAdmissionsSetupGuide(Livewire::test(ScanUpload::class)->assertSee('Show me how'), ['scan-pages', 'scan-remove']);

    // Files chosen: the page list and its Remove are there too.
    $page = Livewire::test(ScanUpload::class)->set('scans', [admissionPdf('page-1.pdf'), admissionPdf('page-2.pdf')]);
    expect($page->html())->toContain('data-guide="scan-pages"')
        ->and(substr_count($page->html(), 'data-guide="scan-remove"'))->toBe(1);
    assertAdmissionsSetupGuide($page);
});

it('walks through Admission settings, with the document order on the first row only', function () {
    $page = Livewire::test(AdmissionSettings::class)->assertSee('Show me how');

    // The seeded document rules are there, so the order buttons are too - once.
    expect($page->get('documents'))->not->toBeEmpty()
        ->and(substr_count($page->html(), 'data-guide="settings-order"'))->toBe(1);
    assertAdmissionsSetupGuide($page);
});

it('names the guide after the page', function () {
    expect(Livewire::test(ScanUpload::class)->html())->toContain('guide:admissions-scan')
        ->and(Livewire::test(AdmissionSettings::class)->html())->toContain('guide:admissions-settings');
});

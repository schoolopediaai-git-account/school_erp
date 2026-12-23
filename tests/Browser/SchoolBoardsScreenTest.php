<?php

use App\Models\School;
use App\Models\Student;
use App\Services\AcademicStructureService;
use App\Support\Context\SchoolContext;
use Laravel\Dusk\Browser;

/*
| Boards this school offers (School details) and the student's Board choice,
| at desktop and phone width. These run against the development database: the
| test offers a second board for the screenshots and puts the school back the
| way it found it.
*/

function boardsNoSidewaysScroll(Browser $browser): void
{
    $overflow = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];

    expect($overflow)->toBeLessThanOrEqual(0);
}

beforeEach(function () {
    $school = School::query()->firstOrFail();
    app(SchoolContext::class)->forget();
    $this->offeredBefore = $school->offeredBoardCodes();
    app(AcademicStructureService::class)->syncBoards($school, array_values(array_unique([...$this->offeredBefore, 'ICSE'])));
});

afterEach(function () {
    app(AcademicStructureService::class)->syncBoards(School::query()->firstOrFail(), $this->offeredBefore);
});

it('shows the boards this school offers at 1280 and 360', function () {
    $this->browse(function (Browser $browser) {
        foreach ([1280, 360] as $width) {
            $browser->visit('http://localhost:8001/_dusk/login/1/web')->resizeViewport($width, 1000)
                ->visit('http://localhost:8001/settings/school')
                ->waitForText('School details')
                ->pause(500)
                ->assertSeeLabel('Boards this school offers')
                ->assertSee('tick the others this school also teaches');

            // The main board is ticked and cannot be cleared.
            $main = $browser->script("return [...document.querySelectorAll('[data-school-boards] input[type=checkbox]')].filter(i => i.disabled && i.checked).length;")[0];
            $ticked = $browser->script("return [...document.querySelectorAll('[data-school-boards] input[type=checkbox]')].filter(i => i.checked).length;")[0];
            expect($main)->toBe(1)->and($ticked)->toBeGreaterThanOrEqual(2);

            $browser->script("document.querySelector('[data-school-boards]').scrollIntoView({block: 'center'});");
            $browser->pause(300)->screenshot("school-boards-{$width}");
            boardsNoSidewaysScroll($browser);
        }
    });
});

it('offers only those boards on the add and edit forms at 1280 and 360', function () {
    $student = Student::query()->whereNotNull('board_id')->orderBy('id')->firstOrFail();

    $this->browse(function (Browser $browser) use ($student) {
        foreach ([1280, 360] as $width) {
            foreach (['add' => '/students/create', 'edit' => "/students/{$student->id}/edit"] as $mode => $url) {
                $browser->visit('http://localhost:8001/_dusk/login/1/web')->resizeViewport($width, 1000)
                    ->visit('http://localhost:8001'.$url.'?step=1')
                    ->waitFor('[id="form.board_code"]')
                    ->pause(500);

                $options = $browser->script("return [...document.getElementById('form.board_code').options].map(o => o.value).filter(v => v);")[0];
                $chosen = $browser->script("return document.getElementById('form.board_code').value;")[0];

                expect($options)->toContain('CBSE', 'ICSE')->not->toContain('STATE', 'OTHER')
                    ->and($chosen)->toBe($mode === 'edit' ? $student->board_code : School::query()->first()->board);

                // Open the dropdown, so the screenshot shows what it offers.
                $browser->script("document.getElementById('form.board_code').closest('[x-data]').scrollIntoView({block: 'center'});");
                $browser->script("document.getElementById('form.board_code').closest('[x-data]').querySelector('button[role=combobox]').click();");
                $browser->pause(400)->screenshot("student-board-{$mode}-{$width}");
                boardsNoSidewaysScroll($browser);
            }
        }
    });
});

it('shows each student\'s board on the register at 1280, 768 and 360', function () {
    $this->browse(function (Browser $browser) {
        foreach ([1280, 768, 360] as $width) {
            $browser->visit('http://localhost:8001/_dusk/login/1/web')->resizeViewport($width, 1000)
                ->visit('http://localhost:8001/students')
                ->waitFor('[data-board]')
                ->pause(600);

            $boards = $browser->script("return [...document.querySelectorAll('td[data-board]')].map(td => td.innerText.trim());")[0];
            expect($boards)->not->toBeEmpty()->and($boards[0])->not->toBe('');

            if ($width === 1280) {
                // Every heading on one line, and the table inside its card.
                $tall = $browser->script("return [...document.querySelectorAll('table[data-stack] thead th')].filter(th => th.querySelector('button, span') && th.querySelector('button, span').getClientRects().length > 1).length;")[0];
                $tableOverflow = $browser->script("const t = document.querySelector('table[data-stack]'); return t.scrollWidth - t.parentElement.clientWidth;")[0];
                expect($tall)->toBe(0)->and($tableOverflow)->toBeLessThanOrEqual(0);
                $browser->assertSeeLabel('Board');
            }

            if ($width < 1280) {
                $browser->script("document.querySelector('td[data-board]').scrollIntoView({block: 'center'});");
                $browser->pause(300);
            }

            $browser->screenshot("students-board-column-{$width}");
            boardsNoSidewaysScroll($browser);
        }
    });
});

it('shows the RTE quota field on School details at 1280 and 360', function () {
    $this->browse(function (Browser $browser) {
        foreach ([1280, 360] as $width) {
            $browser->visit('http://localhost:8001/_dusk/login/1/web')->resizeViewport($width, 1000)
                ->visit('http://localhost:8001/settings/school')
                ->waitFor('[id="form.rte_quota_percent"]')
                ->pause(400)
                ->assertSeeLabel('RTE quota (%)')
                ->assertInputValue('[id="form.rte_quota_percent"]', School::query()->first()->rteQuotaText());

            $browser->script("document.getElementById('form.rte_quota_percent').scrollIntoView({block: 'center'});");
            $browser->pause(300)->screenshot("school-rte-quota-{$width}");
            boardsNoSidewaysScroll($browser);
        }
    });
});

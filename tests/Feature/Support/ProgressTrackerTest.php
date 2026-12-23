<?php

use App\Models\StudentImport;
use App\Support\Progress\BackgroundProgress;
use App\Support\Progress\ProgressStream;
use App\Support\Progress\ProgressTracker;
use Livewire\Component;

/*
| The step-by-step progress of a long action (owner, 2026-11-12): what the
| busy cover is told, and how often - throttled so a big file does not flood
| the request with messages, but never missing a step change or the end.
*/

/** A tracker on a clock the test moves; returns [tracker, &sent, &now]. */
function progressTracker(): array
{
    $box = new ArrayObject(['sent' => [], 'now' => 1000.0]);
    $tracker = new ProgressTracker(
        function (array $message) use ($box) {
            $sent = $box['sent'];
            $sent[] = $message;
            $box['sent'] = $sent;
        },
        fn () => $box['now'],
    );

    return [$tracker, $box];
}

it('says the steps and starts at the first one', function () {
    [$tracker, $box] = progressTracker();

    $tracker->steps(['Reading the file', ['label' => 'Checking the rows', 'unit' => 'rows', 'weight' => 3]]);

    expect($box['sent'])->toHaveCount(1)
        ->and($box['sent'][0])->toBe([
            'steps' => ['Reading the file', 'Checking the rows'],
            'step' => 1,
            'count' => null,
            'note' => null,
            'percent' => 0,
            'finished' => false,
        ]);
});

it('weights the bar by step and counts the rows of the running one', function () {
    [$tracker, $box] = progressTracker();
    $tracker->steps(['Reading the file', ['label' => 'Checking the rows', 'unit' => 'rows', 'weight' => 3]]);

    $tracker->move(2, 120, 450);

    // Step 1 (weight 1 of 4) done = 25%, plus 120/450 of step 2's 75% = 20%.
    expect(end($box['sent']))->toMatchArray(['step' => 2, 'count' => '120 of 450 rows', 'percent' => 45]);

    $tracker->move(2, 450, 450);
    expect(end($box['sent'])['percent'])->toBe(99);

    $tracker->finish();
    expect(end($box['sent']))->toMatchArray(['percent' => 100, 'finished' => true, 'count' => null]);
});

it('counts without a total while the file is still being read', function () {
    [$tracker, $box] = progressTracker();
    $tracker->steps([['label' => 'Reading the file', 'unit' => 'rows read'], 'Checking']);

    $box['now'] += 0.3;
    $tracker->move(1, 1200, null);

    expect(end($box['sent']))->toMatchArray(['count' => '1,200 rows read', 'percent' => 0]);
});

it('shows no count for a step with nothing to count', function () {
    [$tracker, $box] = progressTracker();
    $tracker->steps(['A', 'B']);

    $tracker->move(2, 0, 0);

    expect(end($box['sent'])['count'])->toBeNull();
});

it('sends on a step change, a whole-percent move or the last row, and otherwise at most every 250 ms', function () {
    [$tracker, $box] = progressTracker();
    $tracker->steps([['label' => 'Checking', 'unit' => 'rows']]);
    $box['sent'] = [];

    // 5,000 rows in the same instant: only the whole-percent moves go (1%..99%) and the last.
    for ($i = 1; $i <= 5000; $i++) {
        $tracker->move(1, $i, 5000);
    }

    expect(count($box['sent']))->toBe(100)
        ->and(end($box['sent'])['count'])->toBe('5,000 of 5,000 rows');

    // A slow step: 10 rows of 100,000 do not move the percent - sent again only after 250 ms.
    [$tracker, $box] = progressTracker();
    $tracker->steps([['label' => 'Writing', 'unit' => 'receipts']]);
    $box['sent'] = [];

    $tracker->move(1, 1, 100000);
    $tracker->move(1, 2, 100000);
    expect($box['sent'])->toHaveCount(0);

    $box['now'] += 0.1;
    $tracker->move(1, 3, 100000);
    expect($box['sent'])->toHaveCount(0);

    $box['now'] += 0.2;
    $tracker->move(1, 4, 100000);
    expect($box['sent'])->toHaveCount(1)
        ->and(end($box['sent'])['count'])->toBe('4 of 100,000 receipts');

    // Nothing changed, time gone by: nothing to say.
    $box['now'] += 5;
    $tracker->move(1, 4, 100000);
    expect($box['sent'])->toHaveCount(1);
});

it('always sends a step change, however soon', function () {
    [$tracker, $box] = progressTracker();
    $tracker->steps(['A', 'B', 'C']);
    $tracker->move(2);
    $tracker->move(3);

    expect(array_column($box['sent'], 'step'))->toBe([1, 2, 3]);
});

it('sends nothing before steps are given', function () {
    [$tracker, $box] = progressTracker();
    $tracker->move(1, 5, 10);
    $tracker->finish();

    expect($box['sent'])->toBe([]);
});

it('does not stream from the console - an artisan command or a test has no browser', function () {
    $component = new class extends Component
    {
        public function render(): string
        {
            return '<div></div>';
        }
    };

    ob_start();
    (new ProgressStream)->send($component, ['steps' => ['A'], 'step' => 1]);
    $echoed = ob_get_clean();

    expect($echoed)->toBe('');
});

it('builds the cover of work on the queue in the same shape, with no number for a step that has nothing to count', function () {
    $steps = ['Saving the file', ['label' => 'Saving the rows', 'unit' => 'rows', 'weight' => 3]];

    expect(BackgroundProgress::at($steps, 2, 717, 3623, 'fees.xlsx'))->toBe([
        'steps' => ['Saving the file', 'Saving the rows'],
        'step' => 2,
        'count' => '717 of 3,623 rows',
        'note' => 'fees.xlsx',
        'percent' => 39,
        'finished' => false,
    ])->and(BackgroundProgress::at($steps, 2, counted: false, count: '5 forms'))->toMatchArray([
        'count' => '5 forms', 'percent' => null,
    ]);
});

it('takes a run whose row has not moved for ten minutes as lost', function () {
    $row = new StudentImport;
    $row->updated_at = now()->subMinutes(9);
    expect(BackgroundProgress::isStale($row))->toBeFalse();

    $row->updated_at = now()->subMinutes(11);
    expect(BackgroundProgress::isStale($row))->toBeTrue();
});

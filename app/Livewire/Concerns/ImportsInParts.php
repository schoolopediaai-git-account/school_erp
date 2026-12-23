<?php

namespace App\Livewire\Concerns;

use App\Support\Progress\BackgroundProgress;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;

/**
 * An import that writes its rows in parts, one short request each (owner,
 * 2026-11-14: the live host stopped a long import part way - 612 of 3,623
 * fee receipts - and "baki import main vi same logic apply kardo").
 *
 * Import reads and checks the file in its own request, then hands the rows,
 * cut into parts, to startParts(). The page renders <x-import-parts> while
 * one is running; each part, once in, renders a new key and that asks for
 * the next one (the component's importNext(int $part)). Between the parts
 * the busy cover shows partsProgress(): "1,200 of 4,481 rows" and the bar.
 *
 * The parts and the results so far wait in a run-*.json under the page's
 * own folder in storage/app, never in the page's state (a 5,000-row sheet
 * would travel with every request). Nothing here touches the database.
 *
 * The component's importNext() does:
 *
 *     $run = $this->nextPart($part);        // null: nothing to do
 *     ... import $run['rows'] ...
 *     $run['result'] = merged results;
 *     $this->partDone($run) ? $this->finish($run) : null;
 */
trait ImportsInParts
{
    /** The run file of the import running in parts (relative to storage/app), or null. */
    #[Locked]
    public ?string $running = null;

    #[Locked]
    public int $partsDone = 0;

    #[Locked]
    public int $partsTotal = 0;

    #[Locked]
    public int $rowsDone = 0;

    #[Locked]
    public int $rowsTotal = 0;

    /**
     * Start an import in parts: kept in a run file under $dir, the page asks
     * for part 0 next.
     *
     * @param  list<list<array<string, mixed>>>  $parts
     * @param  array<string, mixed>  $run  anything else the parts need (headings, options, the results so far)
     */
    protected function startParts(string $dir, array $parts, array $run): void
    {
        $folder = storage_path('app/'.$dir);

        if (! is_dir($folder)) {
            mkdir($folder, 0775, true);
        }

        $this->running = $dir.'/run-'.now()->format('Y-m-d-His').'-'.Str::random(8).'.json';
        $this->partsDone = 0;
        $this->partsTotal = count($parts);
        $this->rowsDone = 0;
        $this->rowsTotal = array_sum(array_map('count', $parts));
        $this->writeRun(['parts' => $parts] + $run);
    }

    /**
     * The run with the rows of the part the page asks for under 'rows' - or
     * null when nothing runs, or that part is done already (asked twice).
     * 'rows' is [] when there are no parts at all.
     *
     * @return array<string, mixed>|null
     */
    protected function nextPart(int $part): ?array
    {
        if ($this->running === null || $part !== $this->partsDone) {
            return null;
        }

        $path = storage_path('app/'.$this->running);
        $run = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        if (! is_array($run)) {
            return ['lost' => true];
        }

        $run['rows'] = $run['parts'][$part] ?? [];

        return $run;
    }

    /**
     * The part in $run['rows'] is in: counted and kept. True when it was the
     * last one - then the run file is gone and the page shows the result.
     *
     * @param  array<string, mixed>  $run
     */
    protected function partDone(array $run): bool
    {
        if ($run['rows'] !== []) {
            $this->partsDone++;
            $this->rowsDone += count($run['rows']);
        }

        unset($run['rows']);

        if ($this->partsDone < $this->partsTotal) {
            $this->writeRun($run);

            return false;
        }

        $this->stopParts();

        return true;
    }

    /** No import running any more; its run file gone. */
    protected function stopParts(): void
    {
        if ($this->running !== null && is_file(storage_path('app/'.$this->running))) {
            @unlink(storage_path('app/'.$this->running));
        }

        $this->reset(['running', 'partsDone', 'partsTotal', 'rowsDone', 'rowsTotal']);
    }

    /**
     * The busy cover between the parts: the steps before $step ticked,
     * "1,200 of 4,481 rows" on $step. Null when nothing runs.
     *
     * @param  list<string|array{label: string, unit?: ?string, weight?: int|float}>  $steps
     * @return array<string, mixed>|null
     */
    protected function partsProgress(array $steps, int $step): ?array
    {
        return $this->running === null ? null : BackgroundProgress::at($steps, $step, $this->rowsDone, $this->rowsTotal);
    }

    /** @param  array<string, mixed>  $run */
    private function writeRun(array $run): void
    {
        file_put_contents(storage_path('app/'.$this->running), json_encode($run, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }
}

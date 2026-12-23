<?php

namespace App\Jobs;

use App\Services\Imports\SheetImporter;
use App\Support\Queue\WebQueueRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\MaxAttemptsExceededException;
use Throwable;

/**
 * An import on the `imports` queue: one chunk of the sheet per run
 * (ImportStudents, ImportStaff).
 *
 * Each run reads up to SheetImporter::CHUNK_ROWS rows (or runs for
 * CHUNK_SECONDS) and, when rows remain, queues itself again. Short runs are
 * the point: the school's host has no worker process, so the queue is driven
 * from web requests (WebQueueRunner), and a web request is stopped at 30
 * seconds. The import's cursor moves with every saved row, so a run cut off
 * part way loses nothing and repeats nothing.
 */
abstract class SheetImportJob implements ShouldQueue
{
    use Queueable;

    /** One attempt per run; the cursor, not a retry, carries it on. */
    public int $tries = 1;

    /** How many times a run the host killed may be picked up again. */
    private const MAX_RESUMES = 3;

    public function __construct(public int $importId, public int $resumes = 0) {}

    /** The import's service. */
    abstract protected function importer(): SheetImporter;

    /** @return class-string<Model> */
    abstract protected function importModel(): string;

    /** A short name for the tags - "student-import". */
    abstract protected function tag(): string;

    protected function run(SheetImporter $imports): void
    {
        $import = $this->import();

        if (! $import || ! $import->isWaiting()) {
            return;
        }

        if ($imports->runChunk($import)) {
            static::dispatch($this->importId)->onQueue(SheetImporter::QUEUE)->onConnection(WebQueueRunner::connection());
        }
    }

    /**
     * A run the host stopped mid-chunk comes back as "attempted too many
     * times". The rows it saved are counted, so it is simply queued again -
     * a few times, not forever, in case the same row is what stops it.
     * Anything else stops the import, and the row says why.
     */
    public function failed(?Throwable $e): void
    {
        $import = $this->import();

        if (! $import || ! $import->isWaiting()) {
            return;
        }

        if ($e instanceof MaxAttemptsExceededException && $this->resumes < self::MAX_RESUMES) {
            static::dispatch($this->importId, $this->resumes + 1)->onQueue(SheetImporter::QUEUE)->onConnection(WebQueueRunner::connection());

            return;
        }

        $this->importer()->failed($import, $e?->getMessage() ?: __('The import stopped before the end of the sheet.'));
    }

    /** @return array<int, string> */
    public function tags(): array
    {
        return [$this->tag(), 'import:'.$this->importId];
    }

    private function import(): ?Model
    {
        $model = $this->importModel();

        // scope-exempt: the queue has no school in context; the row has one.
        return $model::query()->withoutGlobalScopes()->find($this->importId);
    }
}

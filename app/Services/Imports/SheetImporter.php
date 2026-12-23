<?php

namespace App\Services\Imports;

use App\Exceptions\DomainRefusal;
use App\Exceptions\RowNotImported;
use App\Models\SheetImportChange;
use App\Models\User;
use App\Support\Imports\NotImported;
use App\Support\Imports\Sheet;
use App\Support\Imports\SheetExport;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * An export's own sheet read back onto a register, on the `imports` queue a
 * chunk at a time - the part every register's import has in common
 * (StudentImportService, StaffImportService). Each one says what a row means
 * (saveRow()); this carries the sheet from upload to the "Not imported"
 * workbook.
 *
 * - **The export is the template.** A heading is matched to the export's
 *   columns in the school's wording or in plain English, ignoring case.
 *   Columns the export does not have are ignored; missing ones are fine.
 * - **One row, one transaction.** Each row is saved in its own transaction,
 *   and the import's cursor and counts move inside that same transaction - so
 *   a run the host cuts off half way leaves every row either wholly in (and
 *   counted) or wholly out (and read again next time). One bad row never
 *   undoes another.
 * - **A row that cannot go in says why.** saveRow() throws RowNotImported
 *   with a sentence the office can act on; the row goes to the "Not
 *   imported" workbook with that sentence beside its cells.
 * - **A row that goes in says what it changed.** An import with a
 *   changeRegister() keeps a SheetImportChange for each row it saved: the
 *   person, and every export column that differs before and after
 *   (snapshot()). saveRow() names the person with rowIsAbout() before it
 *   writes and rowSaved() after.
 */
abstract class SheetImporter
{
    /** The queue imports run on (PROJECT_PLAN.md 8.4). */
    public const QUEUE = 'imports';

    /**
     * One run of the job reads at most this many rows, or for this long,
     * then queues the rest - a shared host stops a PHP request at 30 seconds,
     * and each run has to fit inside one.
     */
    public const CHUNK_ROWS = 100;

    public const CHUNK_SECONDS = 15;

    /** The person the row being saved is about (rowIsAbout(), rowSaved()). */
    private ?Model $rowRecord = null;

    /** @var array<string, string|int|float|null> their export row before the row was saved */
    private array $rowBefore = [];

    /** Upload limit, in KB. A sheet of 3,000 rows is well under 1 MB. */
    public const MAX_KB = 10240;

    /**
     * The day imports began keeping their change list (1.17.0). An import
     * from before has its list built afterwards (rebuildChanges()), without
     * the values an update replaced.
     */
    public const CHANGES_TRACKED_SINCE = '2026-10-31';

    /**
     * How far either side of an import's run a record's created_at may fall
     * and still count as added by it - the run's own clock and the row's
     * save are never exactly the same second.
     */
    private const REBUILD_WINDOW_MINUTES = 2;

    /** The toast after rebuildChanges(), in words. */
    private string $rebuildMessage = '';

    /** The export whose columns the sheet is read by. */
    abstract protected function export(): SheetExport;

    /** @return class-string<Model> the import's own model (TracksSheetImport) */
    abstract protected function importModel(): string;

    /** Queue a run of this import's job. */
    abstract protected function dispatchRun(int $importId): void;

    /** Where the uploads and the "Not imported" workbooks live, on the private disk. */
    abstract protected function folder(): string;

    /** The workbook's sheet name - "Students", "Staff". */
    abstract protected function sheetName(): string;

    /** The blank template's file name. */
    abstract protected function templateName(): string;

    /** @param string $headings the first few of the export's headings */
    abstract protected function noHeadingsMessage(string $headings): string;

    abstract protected function noRowsMessage(): string;

    /** The database column an export heading writes to, for a "too long" reason. */
    abstract protected function columnFor(string $label): ?string;

    /**
     * Check a row, then write it. Nothing is written until every value on it
     * has been found - one wrong value keeps the whole row out.
     *
     * @param  list<string>  $headings
     * @param  array<int, string>  $columns
     * @param  list<mixed>  $cells
     * @return 'created'|'updated'
     *
     * @throws RowNotImported
     */
    abstract protected function saveRow(Model $import, array $headings, array $columns, array $cells): string;

    /**
     * Which register the changes are kept under (SheetImportChange::STUDENTS,
     * ::STAFF) - none, and the import keeps no changes.
     */
    protected function changeRegister(): ?string
    {
        return null;
    }

    /**
     * A record as its export row: heading (in the school's wording) => cell.
     *
     * @return array<string, string|int|float|null>
     */
    protected function snapshot(Model $record): array
    {
        return [];
    }

    /** How the change list names a record - "Ravi Kumar (A-102)". */
    protected function whoOf(Model $record): ?string
    {
        return null;
    }

    /**
     * saveRow(), before it writes: the person this row is about, or null for
     * somebody new. Their export row now is the "before" of the change list.
     */
    protected function rowIsAbout(?Model $record): void
    {
        $this->rowRecord = $record;
        $this->rowBefore = $record !== null && $this->changeRegister() !== null ? $this->snapshot($record) : [];
    }

    /** saveRow(), after it writes: the person the row saved. */
    protected function rowSaved(Model $record): void
    {
        $this->rowRecord = $record;
    }

    /**
     * Take an uploaded sheet: keep it on the private disk, check it is one
     * this can read, and queue the import. Returns the row to watch.
     *
     * $onProgress($done, $total, $phase) as it goes, for a page's busy
     * cover: phase "save" (the file kept, 0 then 1 of 1), "read" (the rows
     * read so far, the total once the end is reached) and "start" (the
     * import queued, 0 then 1 of 1). Null does nothing.
     *
     * @param  array<string, mixed>  $attributes  anything else the import row carries
     * @param  (callable(int, ?int=, ?string=): void)|null  $onProgress
     */
    protected function begin(UploadedFile $file, User $user, array $attributes = [], ?callable $onProgress = null): Model
    {
        $extension = strtolower($file->getClientOriginalExtension());

        if (! in_array($extension, ['xlsx', 'csv'], true)) {
            throw DomainRefusal::forField('file', __('Upload the sheet as an Excel workbook (.xlsx) or a CSV file.'));
        }

        // One import of this kind at a time for the school.
        if ($this->imports()->whereIn('status', ['QUEUED', 'RUNNING'])->exists()) {
            throw DomainRefusal::forField('file', __('An import is still running. Wait for it to finish, then upload the next sheet.'));
        }

        $onProgress !== null && $onProgress(0, 1, 'save');
        $disk = (string) config('uploads.disk', 'local');
        $path = $file->storeAs($this->folder(), Str::ulid()->toString().'.'.$extension, $disk);

        if ($path === false) {
            throw DomainRefusal::forField('file', __('The file could not be saved. Try again.'));
        }

        $onProgress !== null && $onProgress(1, 1, 'save');

        try {
            [$columns, $total] = $this->inspect(Storage::disk($disk)->path($path), $onProgress);
        } catch (Throwable $e) {
            Storage::disk($disk)->delete($path);

            throw $e instanceof DomainRefusal
                ? $e
                : DomainRefusal::forField('file', __('That file could not be read. Save it again from Excel as .xlsx and upload that.'));
        }

        if ($columns === []) {
            Storage::disk($disk)->delete($path);

            throw DomainRefusal::forField('file', $this->noHeadingsMessage(implode(', ', array_slice($this->export()->headings(), 0, 6))));
        }

        if ($total === 0) {
            Storage::disk($disk)->delete($path);

            throw DomainRefusal::forField('file', $this->noRowsMessage());
        }

        $onProgress !== null && $onProgress(0, 1, 'start');
        $model = $this->importModel();

        $import = $model::create($attributes + [
            'user_id' => $user->id,
            'original_name' => Str::limit($file->getClientOriginalName(), 190, ''),
            'disk' => $disk,
            'path' => $path,
            'status' => 'QUEUED',
            'total_rows' => $total,
        ]);

        $this->dispatchRun((int) $import->getKey());
        $onProgress !== null && $onProgress(1, 1, 'start');

        return $import;
    }

    /**
     * The school's latest imports of this kind. A session-bound import (the
     * student sheet, whose rows enrol into a session) passes the session to
     * list only that session's; the others are not tied to a session.
     *
     * @return Collection<int, Model>
     */
    public function recent(int $limit = 10, ?int $sessionId = null): Collection
    {
        return $this->imports()
            ->when($sessionId !== null, fn (Builder $q) => $q->where('academic_session_id', $sessionId))
            ->with('user')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /**
     * Read the next chunk of rows. True when rows remain for another run.
     */
    public function runChunk(Model $import): bool
    {
        if (! $import->isWaiting()) {
            return false;
        }

        if ($import->status === 'QUEUED') {
            $import->update(['status' => 'RUNNING', 'started_at' => now(), 'error' => null]);
        }

        $deadline = microtime(true) + self::CHUNK_SECONDS;
        $done = 0;
        $headings = [];
        $columns = [];

        foreach (Sheet::rows($this->localPath($import)) as $number => $cells) {
            if ($number === 0) {
                $headings = array_map(fn ($cell) => (string) Sheet::text($cell), $cells);
                $columns = $this->columnsOf($cells);

                continue;
            }

            if ($number < $import->next_row) {
                continue;
            }

            if ($done >= self::CHUNK_ROWS || microtime(true) >= $deadline) {
                return true;
            }

            $this->importRow($import, $number, $headings, $columns, $cells);
            $import->refresh();
            $done++;
        }

        $this->finish($import, $headings);

        return false;
    }

    /** The job could not go on. The row says so, in words a person can read. */
    public function failed(Model $import, string $message): void
    {
        $import->update([
            'status' => 'FAILED',
            'error' => Str::limit($message, 500, ''),
            'finished_at' => now(),
        ]);
    }

    /** An empty copy of the export - the headings only - to fill in. */
    public function template(): StreamedResponse
    {
        return Sheet::download($this->templateName(), $this->sheetName(), $this->export()->headings(), [], $this->export()->requiredPositions());
    }

    /**
     * Which export column each position on the sheet is, by its heading.
     *
     * @param  list<mixed>  $cells  the heading row
     * @return array<int, string> position => English heading
     */
    public function columnsOf(array $cells): array
    {
        return Sheet::columnsOf($cells, $this->export()->labels(), $this->export()->headings());
    }

    /** @return Builder<Model> */
    protected function imports(): Builder
    {
        $model = $this->importModel();

        return $model::query();
    }

    /**
     * Whether the sheet has something in this column on this row.
     *
     * @param  array<int, string>  $columns
     * @param  list<mixed>  $cells
     */
    protected function filled(array $columns, array $cells, string $label): bool
    {
        $position = array_search($label, $columns, true);

        return $position !== false && Sheet::text($cells[$position] ?? null) !== null;
    }

    /**
     * The English headings that make up a row's name, for finding a record
     * by name when the sheet has no code (rebuildChanges()) - none here.
     *
     * @return list<string>
     */
    protected function nameColumns(): array
    {
        return [];
    }

    /** The English heading of a row's own code (admission no, employee code), if it has one. */
    protected function codeColumn(): ?string
    {
        return null;
    }

    /**
     * What kind of column an English heading is ('date', 'ignore', ...), as
     * the subclass's COLUMNS says - null for one it does not know.
     */
    protected function columnKind(string $label): ?string
    {
        return null;
    }

    /**
     * The register's records with a given code, removed ones too - the
     * column rebuildChanges() finds a coded row's person by.
     *
     * @return Builder<Model>
     */
    protected function recordsWithCode(Model $import, string $code): Builder
    {
        throw new DomainRefusal(__('This import cannot build a change list.'));
    }

    /**
     * The register's records, removed ones too, for rebuildChanges().
     *
     * @return Builder<Model>
     */
    protected function allRecords(Model $import): Builder
    {
        throw new DomainRefusal(__('This import cannot build a change list.'));
    }

    /** Whether the import already has its change list. */
    public function hasChanges(Model $import): bool
    {
        $register = $this->changeRegister();

        return $register !== null && SheetImportChange::query()
            ->where('register', $register)
            ->where('import_id', $import->getKey())
            ->exists();
    }

    /**
     * Of these imports, the ids that already have a change list - one query
     * for a whole list of imports.
     *
     * @param  iterable<Model>  $imports
     * @return list<int>
     */
    public function idsWithChanges(iterable $imports): array
    {
        $register = $this->changeRegister();
        $ids = [];

        foreach ($imports as $import) {
            $ids[] = (int) $import->getKey();
        }

        if ($register === null || $ids === []) {
            return [];
        }

        return SheetImportChange::query()
            ->where('register', $register)
            ->whereIn('import_id', $ids)
            ->distinct()
            ->pluck('import_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /** What the last rebuildChanges() did, as a sentence for the toast. */
    public function rebuildMessage(): string
    {
        return $this->rebuildMessage;
    }

    /**
     * The change list of an import made before imports kept one (before
     * CHANGES_TRACKED_SINCE), built afterwards from its stored sheet. Returns
     * the lines written; rebuildMessage() then says what was found.
     *
     * Each saved row of the sheet (rows set aside as "Not imported" are
     * skipped) is matched to its person the way imports worked then:
     *
     * - a filled code is the person with that code (a removed one too);
     * - a blank code always added somebody new under the next number, so it
     *   is the person added by this import - by the uploader, while it ran -
     *   with the row's name, each person used once.
     *
     * The person counts as added when they were created by the uploader
     * while the import ran (two minutes either side), otherwise updated. The
     * line lists every column the row filled in, with its value from the
     * sheet. The values an update replaced were never kept, so "before" says
     * Not recorded.
     *
     * $onProgress($done, $total, $phase) as it goes, for a page's busy
     * cover: phase "match" (the sheet's rows matched, of the import's
     * total_rows) and "save" (the change lines written). Null does nothing.
     *
     * @param  (callable(int, ?int=, ?string=): void)|null  $onProgress
     */
    public function rebuildChanges(Model $import, ?callable $onProgress = null): int
    {
        $register = $this->changeRegister();

        if ($import->status !== 'DONE') {
            throw new DomainRefusal(__('A change list can be built only for an import that has finished.'));
        }

        if ($register === null) {
            throw new DomainRefusal(__('This import cannot build a change list.'));
        }

        if ($this->hasChanges($import)) {
            throw new DomainRefusal(__('This import already has its change list. Press See changes.'));
        }

        $disk = Storage::disk($import->disk);

        if ($import->path === null || ! $disk->exists($import->path)) {
            throw new DomainRefusal(__('The sheet of this import is no longer on the server, so its change list cannot be built.'));
        }

        $start = ($import->started_at ?? $import->created_at)->copy()->subMinutes(self::REBUILD_WINDOW_MINUTES);
        $end = ($import->finished_at ?? now())->copy()->addMinutes(self::REBUILD_WINDOW_MINUTES);
        $userId = $import->user_id;
        $rejected = array_flip($import->rejects()->pluck('row_number')->map(fn ($n) => (int) $n)->all());

        $addedByImport = function (Model $record) use ($start, $end, $userId): bool {
            $created = $record->getAttribute('created_at');

            if ($created === null || $created->lt($start) || $created->gt($end)) {
                return false;
            }

            return ! array_key_exists('created_by', $record->getAttributes())
                || (int) $record->getAttribute('created_by') === (int) $userId;
        };

        // The people this import added, by name, oldest first - who a row
        // with no code was matched to.
        $addedQuery = $this->allRecords($import)->whereBetween('created_at', [$start, $end])->orderBy('id');
        if ($userId !== null) {
            $addedQuery->where('created_by', $userId);
        }
        $addedByName = [];
        foreach ($addedQuery->get() as $record) {
            $addedByName[$this->recordName($record)][] = $record;
        }

        $headings = [];
        $columns = [];
        $lines = [];
        $created = 0;
        $updated = 0;
        $unmatched = 0;
        $used = [];
        // The rows of the sheet that are somebody, as begin() counted them.
        $rowsTotal = max(0, (int) $import->total_rows);
        $rowsDone = 0;
        $onProgress !== null && $onProgress(0, $rowsTotal, 'match');

        foreach (Sheet::rows($disk->path($import->path)) as $number => $cells) {
            if ($number === 0) {
                $headings = array_map(fn ($cell) => (string) Sheet::text($cell), $cells);
                $columns = $this->columnsOf($cells);

                continue;
            }

            if (Sheet::isBlankRow($cells)) {
                continue;
            }

            $rowsDone++;
            $onProgress !== null && $onProgress($rowsDone, max($rowsTotal, $rowsDone), 'match');

            if (isset($rejected[$number])) {
                continue;
            }

            $cellOf = function (string $label) use ($columns, $cells): ?string {
                $position = array_search($label, $columns, true);

                return $position === false ? null : Sheet::text($cells[$position] ?? null);
            };

            $codeLabel = $this->codeColumn();
            $code = $codeLabel === null ? null : $cellOf($codeLabel);
            $record = null;

            if ($code !== null) {
                $record = $this->recordsWithCode($import, $code)->first();
            } else {
                $name = Sheet::normal(implode(' ', array_filter(array_map($cellOf, $this->nameColumns()))));

                foreach ($addedByName[$name] ?? [] as $candidate) {
                    if (! isset($used[$candidate->getKey()])) {
                        $record = $candidate;
                        break;
                    }
                }
            }

            if ($record === null) {
                $unmatched++;

                continue;
            }

            $used[$record->getKey()] = true;
            $outcome = $addedByImport($record) ? 'created' : 'updated';
            $outcome === 'created' ? $created++ : $updated++;

            $changes = [];
            foreach ($columns as $position => $label) {
                $raw = $cells[$position] ?? null;
                $text = Sheet::text($raw);

                if ($text === null || $this->columnKind($label) === 'ignore') {
                    continue;
                }

                if ($this->columnKind($label) === 'date' && ($date = Sheet::date($raw)) !== null) {
                    $text = CarbonImmutable::parse($date)->format('d/m/Y');
                }

                $changes[] = $outcome === 'created'
                    ? ['column' => $headings[$position] ?? __($label), 'old' => null, 'new' => $text]
                    : ['column' => $headings[$position] ?? __($label), 'old' => __('Not recorded'), 'new' => $text, 'not_recorded' => true];
            }

            $lines[] = [
                'school_id' => $import->school_id,
                'register' => $register,
                'import_id' => $import->getKey(),
                'row_number' => $number,
                'record_id' => $record->getKey(),
                'who' => Str::limit((string) $this->whoOf($record), 190, ''),
                'outcome' => $outcome,
                'changes' => $changes,
            ];
        }

        $onProgress !== null && $onProgress($rowsDone, max($rowsTotal, $rowsDone), 'match');
        $linesTotal = count($lines);
        $onProgress !== null && $onProgress(0, $linesTotal, 'save');

        DB::transaction(function () use ($lines, $linesTotal, $onProgress) {
            foreach ($lines as $i => $line) {
                SheetImportChange::create($line);
                $onProgress !== null && $onProgress($i + 1, $linesTotal, 'save');
            }
        });

        $message = __('Change list built: :added added, :updated updated.', ['added' => $created, 'updated' => $updated]);

        if ($created !== (int) $import->created_count || $updated !== (int) $import->updated_count) {
            $message .= ' '.__('The import itself counted :added added and :updated updated.', [
                'added' => (int) $import->created_count,
                'updated' => (int) $import->updated_count,
            ]);
        }

        if ($unmatched > 0) {
            $message .= ' '.trans_choice('{1}1 row could not be matched to a person, so the list may not be complete.|[2,*]:count rows could not be matched to a person, so the list may not be complete.', $unmatched, ['count' => $unmatched]);
        }

        if ($updated > 0) {
            $message .= ' '.__('The values before an update were not saved for imports made before :date, so they show as Not recorded.', [
                'date' => CarbonImmutable::parse(self::CHANGES_TRACKED_SINCE)->format('d/m/Y'),
            ]);
        }

        $this->rebuildMessage = $message;

        return count($lines);
    }

    /** A record's full name as rebuildChanges() compares it with a row's. */
    private function recordName(Model $record): string
    {
        return Sheet::normal(implode(' ', array_filter([
            (string) $record->getAttribute('first_name'),
            (string) $record->getAttribute('middle_name'),
            (string) $record->getAttribute('last_name'),
        ], fn (string $part) => trim($part) !== '')));
    }

    /**
     * The sheet's heading columns and how many rows it holds - the check
     * made before a file is accepted.
     *
     * $onProgress($rowsRead, null, 'read') after each row - the total is not
     * known until the end - then ($total, $total, 'read').
     *
     * @param  (callable(int, ?int=, ?string=): void)|null  $onProgress
     * @return array{0: array<int, string>, 1: int}
     */
    private function inspect(string $file, ?callable $onProgress = null): array
    {
        $columns = [];
        $total = 0;

        foreach (Sheet::rows($file) as $number => $cells) {
            if ($number === 0) {
                $columns = $this->columnsOf($cells);

                if ($columns === []) {
                    break;
                }

                continue;
            }

            if (! Sheet::isBlankRow($cells)) {
                $total++;
                $onProgress !== null && $onProgress($total, null, 'read');
            }
        }

        $onProgress !== null && $columns !== [] && $onProgress($total, $total, 'read');

        return [$columns, $total];
    }

    /**
     * One row: saved, or set aside with its reason.
     *
     * @param  list<string>  $headings
     * @param  array<int, string>  $columns
     * @param  list<mixed>  $cells
     */
    private function importRow(Model $import, int $number, array $headings, array $columns, array $cells): void
    {
        // scope-exempt: the row is the import's own, found by id.
        $own = fn () => $import->newQuery()->withoutGlobalScopes()->whereKey($import->getKey());

        // An empty line in the sheet is nobody: skipped, not counted.
        if (Sheet::isBlankRow($cells)) {
            $own()->update(['next_row' => $number + 1]);

            return;
        }

        $reason = null;
        $this->rowRecord = null;
        $this->rowBefore = [];

        try {
            DB::transaction(function () use ($import, $own, $number, $headings, $columns, $cells) {
                $outcome = $this->saveRow($import, $headings, $columns, $cells);
                $counter = $outcome === 'created' ? 'created_count' : 'updated_count';
                $this->keepChanges($import, $number, $outcome);

                $own()->update([
                    'next_row' => $number + 1,
                    'processed_rows' => DB::raw('processed_rows + 1'),
                    $counter => DB::raw($counter.' + 1'),
                ]);
            });
        } catch (RowNotImported $e) {
            $reason = $e->getMessage();
        } catch (Throwable $e) {
            report($e);
            $reason = __('Could not save: :message', ['message' => $this->plainError($e, $headings, $columns)]);
        }

        if ($reason === null) {
            return;
        }

        DB::transaction(function () use ($import, $own, $number, $headings, $cells, $reason) {
            $import->rejects()->create([
                'row_number' => $number,
                'reason' => Str::limit($reason, 495),
                'cells' => array_map(fn ($cell) => Sheet::text($cell), array_pad($cells, count($headings), null)),
            ]);

            $own()->update([
                'next_row' => $number + 1,
                'processed_rows' => DB::raw('processed_rows + 1'),
                'rejected_count' => DB::raw('rejected_count + 1'),
            ]);
        });
    }

    /**
     * The row's line on the change list: each export column whose cell is not
     * what it was. A new person's "before" is all blank, so every filled cell
     * is listed. An update that changed nothing is kept too, with no changes,
     * so the list agrees with the import's Updated count.
     */
    private function keepChanges(Model $import, int $number, string $outcome): void
    {
        $register = $this->changeRegister();
        $record = $this->rowRecord;

        if ($register === null || $record === null) {
            return;
        }

        $record = $record->fresh() ?? $record;
        $changes = [];

        foreach ($this->snapshot($record) as $column => $cell) {
            $old = self::cellText($this->rowBefore[$column] ?? null);
            $new = self::cellText($cell);

            if ($old !== $new) {
                $changes[] = ['column' => $column, 'old' => $old, 'new' => $new];
            }
        }

        SheetImportChange::create([
            'school_id' => $import->school_id,
            'register' => $register,
            'import_id' => $import->getKey(),
            'row_number' => $number,
            'record_id' => $record->getKey(),
            'who' => Str::limit((string) $this->whoOf($record), 190, ''),
            'outcome' => $outcome,
            'changes' => $changes,
        ]);
    }

    /** A cell as the change list shows it: blank is null, 12.50 is "12.5". */
    private static function cellText(mixed $cell): ?string
    {
        if (is_float($cell) || is_int($cell)) {
            $cell = rtrim(rtrim(number_format((float) $cell, 2, '.', ''), '0'), '.');
        }

        $cell = trim((string) $cell);

        return $cell === '' ? null : $cell;
    }

    /**
     * The "Not imported" workbook, and the import marked done (owner,
     * 2026-11-13): the rows set aside, under the school's own headings in
     * their own order, as they were typed - and a last "Why not imported"
     * column ("Row 12: ...; ..."). Its sheet has the import's own sheet name;
     * fix the rows there and upload the file again - the reason column is
     * not an export column, so the import ignores it.
     *
     * @param  list<string>  $headings
     */
    private function finish(Model $import, array $headings): void
    {
        $rejectsPath = null;

        if ($import->rejects()->exists()) {
            $rejectsPath = $this->folder().'/not-imported-'.Str::ulid()->toString().'.xlsx';
            $temp = (string) tempnam(sys_get_temp_dir(), 'imp');

            NotImported::write($temp, $this->sheetName(), $headings, $this->rejectedRows($import, count($headings)));

            $stream = fopen($temp, 'rb');
            Storage::disk($import->disk)->put($rejectsPath, $stream);
            is_resource($stream) && fclose($stream);
            @unlink($temp);
        }

        $import->update([
            'status' => 'DONE',
            'rejects_path' => $rejectsPath,
            'finished_at' => now(),
        ]);
    }

    /**
     * The rows set aside, in sheet order, for NotImported::write(): the
     * cells as typed and the reason with the row's line on the sheet.
     *
     * @return \Generator<int, array{0: list<mixed>, 1: string}>
     */
    protected function rejectedRows(Model $import, int $width): \Generator
    {
        $width = max($width, 1);

        foreach ($import->rejects()->orderBy('row_number')->lazyById(200) as $reject) {
            yield [
                array_slice(array_pad((array) $reject->cells, $width, null), 0, $width),
                NotImported::reason((int) $reject->row_number + 1, (string) $reject->reason),
            ];
        }
    }

    private function localPath(Model $import): string
    {
        $disk = Storage::disk($import->disk);

        if (! $disk->exists($import->path)) {
            throw new DomainRefusal(__('The uploaded file is no longer on the server. Upload it again.'));
        }

        return $disk->path($import->path);
    }

    /**
     * What went wrong saving a row, without the SQL around it. A value too
     * long for its column is the usual one, and says which column.
     *
     * @param  list<string>  $headings
     * @param  array<int, string>  $columns
     */
    private function plainError(Throwable $e, array $headings, array $columns): string
    {
        if ($e instanceof QueryException) {
            $message = (string) ($e->errorInfo[2] ?? $e->getPrevious()?->getMessage() ?? $e->getMessage());

            if (preg_match("/Data too long for column '(\w+)'/", $message, $m)) {
                foreach ($columns as $position => $label) {
                    $target = $this->columnFor($label);

                    if ($target !== null && (str_ends_with($target, '.'.$m[1]) || $target === $m[1])) {
                        return __(':column is too long.', ['column' => $headings[$position] ?? __($label)]);
                    }
                }

                return __(':column is too long.', ['column' => $m[1]]);
            }

            return Str::limit($message, 200);
        }

        return Str::limit($e->getMessage(), 200);
    }
}

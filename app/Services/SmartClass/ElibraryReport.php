<?php

namespace App\Services\SmartClass;

use App\Models\SmartClass\Document;
use App\Models\SmartClass\DocumentOpen;
use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Subject;
use App\Support\Imports\Sheet;
use App\Support\SmartClass\MainNames;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Reports -> E-library report (docs/design/smart-class-elibrary-plan.md 9.5,
 * Q8): how often each PDF was opened between two dates, by how many
 * different people, and who they were.
 *
 * Read from sc_document_opens alone (one row per open; the file route does
 * not write the same person twice within 30 minutes). Everything is counted
 * inside the smart class database; the names of people are read from the
 * main database afterwards (MainNames), never joined. The class is the
 * E-library's own class (sc_classes, plan 3.3) - its subject's.
 *
 * A PDF removed since still shows with its opens - the report is about what
 * happened in the dates asked.
 */
class ElibraryReport
{
    public const KINDS = ['class', 'general'];

    public function __construct(private readonly MainNames $names) {}

    /**
     * One row per PDF opened in the range, most opened first.
     *
     * @param  array{from: string, to: string, kind?: ?string, class_id?: ?int, subject_id?: ?int}  $filters
     * @return LengthAwarePaginator<int, DocumentOpen>
     */
    public function rows(array $filters, int $perPage = 25, string $pageName = 'page'): LengthAwarePaginator
    {
        return $this->perDocument($filters)->paginate($perPage, ['*'], $pageName);
    }

    /**
     * The workbook: every row the filters select (not only a page), then
     * the totals and the filters it was made with.
     *
     * @param  array{from: string, to: string, kind?: ?string, class_id?: ?int, subject_id?: ?int}  $filters
     */
    public function download(array $filters, string $fileName): StreamedResponse
    {
        return response()->streamDownload(
            fn () => $this->writeWorkbook('php://output', $filters),
            $fileName,
            ['Content-Type' => Sheet::MIME],
        );
    }

    /** @param  array{from: string, to: string, kind?: ?string, class_id?: ?int, subject_id?: ?int}  $filters */
    public function writeWorkbook(string $target, array $filters): void
    {
        $rows = $this->perDocument($filters)->get();
        $docs = $this->describe($rows->pluck('document_id'));
        $totals = $this->totals($filters);

        $lines = $rows->map(function (DocumentOpen $row) use ($docs) {
            $doc = $docs[(int) $row->document_id] ?? null;

            return self::plainRow([
                $doc['title'] ?? __('PDF :id', ['id' => $row->document_id]),
                ($doc['place'] ?? '') !== '' ? $doc['place'] : null,
                $doc['subject'] ?? null,
                ($doc['class'] ?? '') !== '' ? $doc['class'] : __('General'),
                (int) $row->opens,
                (int) $row->readers,
                $row->last_opened_at ? Carbon::parse($row->last_opened_at)->format('d/m/Y H:i') : null,
                ($doc['removed'] ?? false) ? __('Yes') : __('No'),
            ]);
        })->all();

        // The total of different people is not the sum of the column: one
        // person opening two PDFs is one person.
        $lines[] = [__('Total'), null, null, null, $totals['opens'], $totals['readers'], null, null];

        Sheet::writeBook($target, [
            ['name' => __('PDFs'), 'headings' => [
                __('PDF'), __('Chapter and topic'), __('Book'), __('Class'), __('Times opened'),
                __('People who opened'), __('Last opened'), __('Removed'),
            ], 'rows' => $lines, 'widths' => [1 => 36, 2 => 32, 3 => 24]],
            ['name' => __('Summary'), 'headings' => [__('What'), __('Figure')], 'rows' => array_map(self::plainRow(...), [
                [__('From'), Carbon::parse($filters['from'])->format('d/m/Y')],
                [__('To'), Carbon::parse($filters['to'])->format('d/m/Y')],
                ...array_map(fn (array $line) => [$line[0], $line[1]], $this->describeFilters($filters)),
                [__('PDFs opened'), $totals['documents']],
                [__('Times opened'), $totals['opens']],
                [__('People who opened'), $totals['readers']],
            ]), 'widths' => [1 => 24, 2 => 40]],
        ], letterhead: true);
    }

    /**
     * The filters picked, in words, for the workbook.
     *
     * @param  array{from: string, to: string, kind?: ?string, class_id?: ?int, subject_id?: ?int}  $filters
     * @return list<array{0: string, 1: string}>
     */
    private function describeFilters(array $filters): array
    {
        $kind = in_array($filters['kind'] ?? null, self::KINDS, true) ? $filters['kind'] : null;
        $lines = [[__('Kind of book'), match ($kind) {
            'class' => __('Class books'),
            'general' => __('General books'),
            default => __('Both kinds'),
        }]];

        if ($kind === 'class' && ($filters['class_id'] ?? null)) {
            $lines[] = [__('Class'), (string) ElibraryClass::withTrashed()->whereKey($filters['class_id'])->value('name')];
        }

        if ($filters['subject_id'] ?? null) {
            $lines[] = [__('Book'), (string) Subject::withTrashed()->whereKey($filters['subject_id'])->value('name')];
        }

        return $lines;
    }

    /**
     * A text cell that starts with = + - @ or a tab is written with an
     * apostrophe in front, so Excel never reads a typed title as a formula.
     *
     * @param  list<string|int|float|null>  $row
     * @return list<string|int|float|null>
     */
    private static function plainRow(array $row): array
    {
        return array_map(
            fn ($value) => is_string($value) && preg_match('/^[=+\-@	]/', $value) === 1 ? "'".$value : $value,
            $row,
        );
    }

    /**
     * One row per PDF opened, most opened first - the screen's page and the
     * workbook's every row alike.
     *
     * @param  array{from: string, to: string, kind?: ?string, class_id?: ?int, subject_id?: ?int}  $filters
     * @return Builder<DocumentOpen>
     */
    private function perDocument(array $filters): Builder
    {
        return $this->opens($filters)
            ->selectRaw('document_id, COUNT(*) AS opens, COUNT(DISTINCT user_id) AS readers, MAX(opened_at) AS last_opened_at')
            ->groupBy('document_id')
            ->orderByDesc('opens')
            ->orderBy('document_id');
    }

    /**
     * The totals over every row, not only the page shown.
     *
     * @param  array{from: string, to: string, kind?: ?string, class_id?: ?int, subject_id?: ?int}  $filters
     * @return array{documents: int, opens: int, readers: int}
     */
    public function totals(array $filters): array
    {
        $row = $this->opens($filters)
            ->selectRaw('COUNT(DISTINCT document_id) AS documents, COUNT(*) AS opens, COUNT(DISTINCT user_id) AS readers')
            ->toBase()
            ->first();

        return [
            'documents' => (int) ($row->documents ?? 0),
            'opens' => (int) ($row->opens ?? 0),
            'readers' => (int) ($row->readers ?? 0),
        ];
    }

    /**
     * The PDFs behind a page of rows, with subject, chapter and topic - one
     * query, removed ones included.
     *
     * @param  iterable<int>  $documentIds
     * @return array<int, array{title: string, subject: string, class: string, place: string, removed: bool}>
     */
    public function describe(iterable $documentIds): array
    {
        $ids = collect($documentIds)->map(fn ($id) => (int) $id)->unique()->values()->all();

        if ($ids === []) {
            return [];
        }

        $docs = Document::withTrashed()
            ->with([
                'subject' => fn ($q) => $q->withTrashed(),
                'chapter' => fn ($q) => $q->withTrashed(),
                'topic' => fn ($q) => $q->withTrashed(),
            ])
            ->whereKey($ids)
            ->get();

        $classes = ElibraryClass::withTrashed()
            ->whereKey($docs->map(fn (Document $d) => $d->subject?->sc_class_id)->filter()->unique()->values()->all())
            ->pluck('name', 'id');
        $out = [];

        foreach ($docs as $doc) {
            $place = collect([
                $doc->chapter?->label(),
                $doc->topic?->name,
            ])->filter()->implode(' · ');
            $classId = $doc->subject?->sc_class_id;

            $out[$doc->id] = [
                'title' => $doc->title,
                'subject' => (string) $doc->subject?->name,
                'class' => $classId !== null ? (string) ($classes[$classId] ?? '') : '',
                'place' => $place,
                'removed' => $doc->trashed(),
            ];
        }

        return $out;
    }

    /**
     * The Class filter's choices: the E-library classes, switched off ones
     * too (their PDFs may have been opened before); removed ones left out.
     *
     * @return array<int, string>
     */
    public function classOptions(): array
    {
        return ElibraryClass::query()->ordered()->pluck('name', 'id')->all();
    }

    /**
     * The Subject filter's choices: of the kind picked ('' both), and of the
     * class picked; removed ones left out.
     *
     * @return array<int, string>
     */
    public function subjectOptions(string $kind, ?int $classId): array
    {
        return Subject::query()
            ->when($kind === 'class', fn (Builder $q) => $classId ? $q->forClass($classId) : $q->classSubjects())
            ->when($kind === 'general', fn (Builder $q) => $q->general())
            ->ordered()
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * Who opened one PDF in the range: each person once, with how many
     * times and when last, most first.
     *
     * @param  array{from: string, to: string}  $range
     * @return LengthAwarePaginator<int, DocumentOpen>
     */
    public function readers(int $documentId, array $range, int $perPage = 25, string $pageName = 'readersPage'): LengthAwarePaginator
    {
        $page = DocumentOpen::query()
            ->where('document_id', $documentId)
            ->whereBetween('opened_at', $this->between($range))
            ->selectRaw('user_id, COUNT(*) AS opens, MAX(opened_at) AS last_opened_at, SUM(via = \'app\') AS on_app')
            ->groupBy('user_id')
            ->orderByDesc('opens')
            ->orderByDesc('last_opened_at')
            ->paginate($perPage, ['*'], $pageName);

        // Names from the main database, the page's people at once.
        $this->names->users(collect($page->items())->pluck('user_id')->all());

        return $page;
    }

    /**
     * The opens in the range whose PDF matches the filters. The PDF filters
     * are a sub-query in the same (smart class) database.
     *
     * @param  array{from: string, to: string, kind?: ?string, class_id?: ?int, subject_id?: ?int}  $filters
     * @return Builder<DocumentOpen>
     */
    private function opens(array $filters): Builder
    {
        $kind = in_array($filters['kind'] ?? null, self::KINDS, true) ? $filters['kind'] : null;
        $classId = $kind === 'class' ? ($filters['class_id'] ?? null) : null;
        $subjectId = $filters['subject_id'] ?? null;

        $query = DocumentOpen::query()->whereBetween('opened_at', $this->between($filters));

        if ($kind !== null || $classId || $subjectId) {
            $documents = Document::withTrashed()
                ->select('sc_documents.id')
                ->when($kind !== null, fn (Builder $q) => $q->whereIn('sc_documents.subject_id',
                    Subject::withTrashed()->select('id')->when(
                        $kind === 'class',
                        fn (Builder $s) => $s->whereNotNull('sc_class_id'),
                        fn (Builder $s) => $s->whereNull('sc_class_id'),
                    )))
                ->when($subjectId, fn (Builder $q) => $q->where('sc_documents.subject_id', $subjectId))
                ->when($classId, fn (Builder $q) => $q->whereIn('sc_documents.subject_id',
                    Subject::withTrashed()->select('id')->where('sc_class_id', $classId)));

            $query->whereIn('document_id', $documents);
        }

        return $query;
    }

    /**
     * @param  array{from: string, to: string}  $range
     * @return array{0: Carbon, 1: Carbon}
     */
    private function between(array $range): array
    {
        return [
            Carbon::parse($range['from'])->startOfDay(),
            Carbon::parse($range['to'])->endOfDay(),
        ];
    }
}

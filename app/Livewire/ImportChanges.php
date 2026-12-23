<?php

namespace App\Livewire;

use App\Models\SheetImportChange;
use App\Models\Staff;
use App\Models\StaffImport;
use App\Models\Student;
use App\Models\StudentImport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * "Changes made by imports": for Students -> Import and Staff -> Import,
 * whose record each imported row added or changed, and every column that
 * changed (before and after). Read-only and thin (ADR-002) - the lines are
 * written by SheetImporter; this page only filters and shows them.
 *
 * A register shows only to somebody who may open it (students.view,
 * staff.view); somebody with neither gets a 403.
 */
class ImportChanges extends Component
{
    use WithPagination;

    /** What the Show filter can pick. */
    public const SHOWS = ['changes', 'updated', 'added', 'all'];

    #[Url]
    public string $register = SheetImportChange::STUDENTS;

    /** One import's lines, or '' for every import of the register. */
    #[Url]
    public string $import = '';

    /** The person's name or code, as kept on the line (`who`). */
    #[Url]
    public string $search = '';

    /**
     * changes: added or changed (an update that changed nothing is left out);
     * updated: changed only; added: added only; all: every saved row.
     */
    #[Url]
    public string $show = 'changes';

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);
        abort_if($this->registers() === [], 403);

        $this->settle();
    }

    public function updated(string $property): void
    {
        if ($property === 'register') {
            // Another register's imports have other ids.
            $this->import = '';
        }

        if (in_array($property, ['register', 'import', 'search', 'show'], true)) {
            $this->settle();
            $this->resetPage();
        }
    }

    public function switchTo(string $register): void
    {
        $this->register = $register;
        $this->updated('register');
    }

    public function clearFilters(): void
    {
        $this->reset('import', 'search', 'show');
        $this->resetPage();
    }

    public function hasFilters(): bool
    {
        return $this->import !== '' || trim($this->search) !== '' || $this->show !== 'changes';
    }

    /**
     * The registers this person may read, in tab order.
     *
     * @return list<string>
     */
    public function registers(): array
    {
        return array_values(array_filter([
            Gate::allows('students.view') ? SheetImportChange::STUDENTS : null,
            Gate::allows('staff.view') ? SheetImportChange::STAFF : null,
        ]));
    }

    /** Keeps every filter on a value this person may use. */
    private function settle(): void
    {
        $registers = $this->registers();

        if (! in_array($this->register, $registers, true)) {
            $this->register = $registers[0];
            $this->import = '';
        }

        if (! in_array($this->show, self::SHOWS, true)) {
            $this->show = 'changes';
        }

        if ($this->import !== '' && ! ctype_digit($this->import)) {
            $this->import = '';
        }
    }

    /** @return Builder<SheetImportChange> */
    private function lines(): Builder
    {
        $query = SheetImportChange::query()->where('register', $this->register);

        if ($this->import !== '') {
            $query->where('import_id', (int) $this->import);
        }

        $term = trim($this->search);
        if ($term !== '') {
            $query->where('who', 'like', '%'.addcslashes($term, '%_\\').'%');
        }

        match ($this->show) {
            'added' => $query->where('outcome', 'created'),
            'updated' => $query->where('outcome', 'updated')->whereJsonLength('changes', '>', 0),
            'all' => null,
            default => $query->where(fn (Builder $q) => $q->where('outcome', 'created')
                ->orWhereJsonLength('changes', '>', 0)),
        };

        return $query->orderByDesc('import_id')->orderBy('row_number')->orderBy('id');
    }

    /**
     * The register's imports for the Import dropdown, newest first:
     * "file · who · date".
     *
     * @return array<int, string>
     */
    private function importOptions(): array
    {
        $model = $this->register === SheetImportChange::STAFF ? StaffImport::class : StudentImport::class;

        return $model::query()
            ->with('user:id,name')
            ->latest('id')
            ->limit(200)
            ->get()
            ->mapWithKeys(fn ($import) => [
                $import->id => implode(' · ', [
                    $import->original_name,
                    $import->user?->name ?? __('Someone'),
                    $import->created_at?->timezone('Asia/Kolkata')->format('d/m/Y H:i'),
                ]),
            ])
            ->all();
    }

    /**
     * The students or staff behind this page's lines, by id - those still on
     * the register (a removed one has no page to open).
     *
     * @param  Collection<int, SheetImportChange>  $lines
     * @return Collection<int, Student|Staff>
     */
    private function records(Collection $lines): Collection
    {
        $ids = $lines->pluck('record_id')->filter()->unique()->values();

        if ($ids->isEmpty()) {
            return collect();
        }

        $model = $this->register === SheetImportChange::STAFF ? Staff::class : Student::class;

        return $model::query()->whereIn('id', $ids)->get()->keyBy('id');
    }

    /**
     * Whether the lines come from an import made before changes were tracked
     * (SheetImporter::rebuildChanges()), whose "before" values say Not
     * recorded: the picked import has such a line, or - with every import
     * shown - this page does.
     *
     * @param  Collection<int, SheetImportChange>  $lines
     */
    private function untracked(Collection $lines): bool
    {
        if ($this->import !== '') {
            return SheetImportChange::query()
                ->where('register', $this->register)
                ->where('import_id', (int) $this->import)
                ->whereJsonContains('changes', ['not_recorded' => true])
                ->exists();
        }

        return $lines->contains(fn (SheetImportChange $line) => collect(is_array($line->changes) ? $line->changes : [])
            ->contains(fn ($change) => ! empty($change['not_recorded'])));
    }

    /**
     * The "Show me how" walk-through. Each balloon names a real thing on the
     * page (`data-guide`); the tabs only when there are two to pick from.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(bool $hasLines): array
    {
        return array_values(array_filter([
            ['target' => '[data-guide="filters"]', 'title' => __('Pick what to see'), 'body' => __('Choose one import, or all of them. Type a name or code to find one person. Show picks added people, changed people, or every row.')],
            count($this->registers()) > 1 ? ['target' => '[data-guide="registers"]', 'title' => __('Students or staff'), 'body' => __('Switch between the student imports and the staff imports.')] : null,
            $hasLines
                ? ['target' => '[data-guide="lines"]', 'title' => __('What each row did'), 'body' => __('Each line is one row of the sheet: the person, Added or Updated, and the row number in the sheet. The small table shows each value before and after. A dash means it was empty.')]
                : ['target' => '[data-guide="lines"]', 'title' => __('Nothing to show yet'), 'body' => __('Changes show here after a sheet is imported. Try Everything under Show if you expect a row.')],
            ['target' => '[data-guide="back"]', 'title' => __('Back to the import page'), 'body' => __('Goes back to the page where sheets are uploaded.')],
        ]));
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        // Every request, not only on a change: a tampered register never reads.
        $this->settle();

        $lines = $this->lines()->paginate(25);
        $records = $this->records(collect($lines->items()));

        return view('livewire.import-changes', [
            'lines' => $lines,
            'records' => $records,
            'registers' => $this->registers(),
            'imports' => $this->importOptions(),
            'guide' => $this->guideSteps($lines->total() > 0),
            'untracked' => $this->untracked(collect($lines->items())),
        ]);
    }
}

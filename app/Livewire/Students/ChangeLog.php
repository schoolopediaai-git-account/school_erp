<?php

namespace App\Livewire\Students;

use App\Services\StudentChangeLogService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Context\SchoolContext;
use App\Support\Lists\PageSizes;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Students -> Student change log (owner, 2026-12-08): which student record
 * changed, who changed it, when, and on which screen - the student form,
 * Quick edit, Bulk edit, Parents, Incomplete data and imports alike.
 *
 * Read-only: the rows are the activity log's, which refuse update and
 * delete. Holds the filters (all in the URL) and the open row; the query
 * and every name come from StudentChangeLogService.
 */
class ChangeLog extends Component
{
    use WithPagination;

    public const ABILITY = 'students.change-log';

    private const PAGE_SIZES = [25, 50, 100];

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $from = '';

    #[Url(except: '')]
    public string $to = '';

    #[Url(except: null)]
    public ?int $class = null;

    #[Url(except: null)]
    public ?int $section = null;

    /** student · class · parents · documents; empty is all. */
    #[Url(except: '')]
    public string $record = '';

    #[Url(except: null)]
    public ?int $user = null;

    /** bulk · edit · quick · parents · incomplete · import · other; empty is all. */
    #[Url(except: '')]
    public string $screen = '';

    #[Url(except: 25)]
    public int $perPage = 25;

    /** The row whose field-by-field changes are open. */
    public ?int $openId = null;

    public function mount(): void
    {
        abort_unless(Gate::allows(self::ABILITY), 403);

        $this->perPage = in_array($this->perPage, self::PAGE_SIZES, true) ? $this->perPage : 25;
    }

    public function updated(string $property): void
    {
        if ($property === 'perPage' && ! in_array($this->perPage, self::PAGE_SIZES, true)) {
            $this->perPage = 25;
        }

        if (in_array($property, ['search', 'from', 'to', 'class', 'section', 'record', 'user', 'screen', 'perPage'], true)) {
            $this->resetPage();
            $this->openId = null;
        }
    }

    /** A new class always starts with no section picked. */
    public function updatedClass(): void
    {
        $this->section = null;
    }

    public function toggle(int $id): void
    {
        $this->openId = $this->openId === $id ? null : $id;
    }

    public function hasFilters(): bool
    {
        return $this->search !== '' || $this->from !== '' || $this->to !== '' || $this->class !== null
            || $this->section !== null || $this->record !== '' || $this->user !== null || $this->screen !== '';
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'from', 'to', 'class', 'section', 'record', 'user', 'screen', 'openId']);
        $this->resetPage();
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $service = app(StudentChangeLogService::class);
        $options = app(ClassSectionOptions::class);
        $viewer = auth()->user();
        // The session picked in the top bar, like every list (owner, 2026-12-06).
        $sessionId = app(SchoolContext::class)->sessionId();

        $rows = $service->query([
            'session' => $sessionId,
            'from' => $this->from,
            'to' => $this->to,
            'class' => $this->class,
            'section' => $this->section,
            'record' => $this->record,
            'user' => $this->user,
            'screen' => $this->screen,
            'search' => $this->search,
        ], $viewer)->paginate($this->perPage);

        return view('livewire.students.change-log', [
            'rows' => $rows,
            'students' => $service->studentsFor($rows->items(), $sessionId, $viewer),
            'service' => $service,
            'classes' => $options->classes($viewer),
            'sections' => $options->sections($this->class, $viewer),
            'records' => $service->records(),
            'screens' => $service->screens(),
            'people' => $service->people($sessionId)->all(),
            'pageSizes' => PageSizes::labels(self::PAGE_SIZES),
        ]);
    }
}

<?php

namespace App\Livewire\Fees;

use App\Models\SchoolClass;
use App\Models\Section;
use App\Services\FeeReportService;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Who owes what, and for how long (M08-12).
 *
 * Two readings of one list. **Dues** is everybody with a balance, including
 * instalments not yet due - the figure the office quotes. **Defaulters** is
 * only money that is genuinely late, bucketed by age.
 *
 * The aging buckets are the part the legacy system could not produce at all:
 * its defaulter screen gave a total per student and no sense of how old the
 * money was, which is the only question a principal actually asks. "Four lakh
 * outstanding" and "four lakh outstanding, three of it past ninety days" are
 * different schools.
 *
 * A row opens to show the bill lines behind it, so a clerk never has to leave
 * the list to answer "which quarter".
 */
class FeeDues extends Component
{
    #[Url]
    public string $view = 'dues';

    #[Url]
    public string $search = '';

    #[Url]
    public ?int $class = null;

    #[Url]
    public ?int $section = null;

    #[Url]
    public string $bucket = '';

    #[Url]
    public string $min = '';

    /** The student whose bill lines are open. */
    public ?int $openId = null;

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['view', 'search', 'class', 'section', 'bucket', 'min'], true)) {
            $this->openId = null;
        }

        // A section belongs to a class here; changing the class drops it.
        if ($property === 'class') {
            $this->section = null;
        }
    }

    public function toggle(int $studentId): void
    {
        $this->openId = $this->openId === $studentId ? null : $studentId;
    }

    public function showBucket(string $bucket): void
    {
        $this->view = 'defaulters';
        $this->bucket = $this->bucket === $bucket ? '' : $bucket;
        $this->openId = null;
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'class', 'section', 'bucket', 'min']);
        $this->openId = null;
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $reports = app(FeeReportService::class);

        $filters = [
            'class' => $this->class,
            'section' => $this->section,
            'bucket' => $this->bucket ?: null,
            'search' => $this->search ?: null,
            'min' => $this->min !== '' ? (float) $this->min : null,
        ];

        $rows = $this->view === 'defaulters'
            ? $reports->defaulters($filters)
            : $reports->dues($filters);

        return view('livewire.fees.fee-dues', [
            'rows' => $rows,
            'totals' => $reports->totals($rows),
            // Aging is always read from everything overdue, not from the
            // filtered list - otherwise clicking a bucket would empty the very
            // summary that was used to choose it.
            'aging' => $reports->aging($reports->defaulters([
                'class' => $this->class,
                'section' => $this->section,
                'search' => $this->search ?: null,
            ])),
            'lines' => $this->openId ? $reports->linesFor($this->openId) : collect(),
            'classes' => SchoolClass::ordered()->get(),
            'sections' => $this->class
                ? SchoolClass::find($this->class)?->sections()->orderBy('name')->get() ?? collect()
                : Section::orderBy('name')->get(),
        ]);
    }
}

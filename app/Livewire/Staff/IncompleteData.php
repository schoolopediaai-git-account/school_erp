<?php

namespace App\Livewire\Staff;

use App\Services\StaffIncompleteDataService;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Staff\MissingStaffFields;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Staff -> Incomplete data: one table, a row per detail and a column per
 * designation, each cell the number of staff on the roll with that
 * designation who lack it. Every number opens those people (MissingData),
 * where the gaps are filled in. The staff twin of Students -> Incomplete
 * data.
 *
 * Thin (ADR-002): the counting is StaffIncompleteDataService's, the list of
 * details MissingStaffFields'.
 */
class IncompleteData extends Component
{
    /** A designation code; none for every designation. */
    #[Url]
    public string $designation = '';

    /** 'yes' teaching, 'no' non-teaching, '' both. */
    #[Url]
    public string $teaching = '';

    public function mount(): void
    {
        abort_unless(Gate::allows('staff.incomplete'), 403);

        self::keepFiltersValid($this->designation, $this->teaching);
    }

    public function clearFilters(): void
    {
        $this->reset(['designation', 'teaching']);
    }

    /** A designation or teaching value typed into the URL that means nothing is dropped. */
    public static function keepFiltersValid(string &$designation, string &$teaching): void
    {
        if ($designation !== '' && ! array_key_exists($designation, app(LookupCatalogue::class)->options('designation'))) {
            $designation = '';
        }

        if (! in_array($teaching, ['', 'yes', 'no'], true)) {
            $teaching = '';
        }
    }

    /** @return array<string, string> */
    public static function teachingOptions(): array
    {
        return ['yes' => __('Teaching'), 'no' => __('Non-teaching')];
    }

    #[Layout('components.layouts.app')]
    public function render(StaffIncompleteDataService $incomplete)
    {
        $catalogue = app(LookupCatalogue::class);
        $designationId = $catalogue->id('designation', $this->designation ?: null);
        $counts = $incomplete->counts($designationId, $this->teaching);
        $onRoll = $incomplete->rollCounts($designationId, $this->teaching);

        // The columns: every designation with somebody on the roll, in the
        // school's order - an empty one is a column of noughts that only
        // pushes the Total off the screen. Anybody with no designation at
        // all is a column of their own at the end.
        $columns = [];

        foreach ($catalogue->options('designation') as $code => $label) {
            $id = $catalogue->id('designation', $code);

            if ($id && ($onRoll[$id] ?? 0) > 0) {
                $columns[$id] = ['code' => $code, 'label' => $label];
            }
        }

        // A designation since retired from the list still has its people.
        foreach (array_diff_key(array_filter($onRoll), $columns, [0 => true]) as $id => $n) {
            $columns[$id] = ['code' => (string) $catalogue->code($id), 'label' => (string) $catalogue->label($id)];
        }

        if (($onRoll[0] ?? 0) > 0) {
            $columns[0] = ['code' => '', 'label' => __('No designation')];
        }

        return view('livewire.staff.incomplete-data', [
            'designations' => $catalogue->options('designation'),
            'teachingOptions' => self::teachingOptions(),
            'columns' => $columns,
            'fields' => MissingStaffFields::options(),
            'counts' => $counts,
            'onRoll' => $onRoll,
            'guide' => $this->guideSteps(),
        ]);
    }

    /**
     * The "Show me how" walk-through. The table and its numbers are not on
     * screen while nobody is on the roll; those balloons are then skipped.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        return [
            [
                'title' => __('Details still missing'),
                'body' => __('This page counts the staff whose record lacks a detail, like a mobile number or a PAN. Use it to find gaps and fill them.'),
            ],
            [
                'target' => '[data-guide="filters"]',
                'title' => __('Pick a designation'),
                'body' => __('Choose a Designation, or Teaching or Non-teaching, to count only those staff. Clear shows everybody again.'),
            ],
            [
                'target' => '[data-guide="table"]',
                'title' => __('Read the table'),
                'body' => __('Each row is one detail and each column is a designation. On roll shows how many staff it has; Complete means no one is missing that detail.'),
            ],
            [
                'target' => '[data-guide="count"]',
                'title' => __('Fill in the gaps'),
                'body' => __('Click a number to see those staff. Type the missing detail there and save it.'),
            ],
            [
                'target' => '[data-guide="staff"]',
                'title' => __('Back to the list'),
                'body' => __('Staff directory takes you back to the full staff list.'),
            ],
        ];
    }
}

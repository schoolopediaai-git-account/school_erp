<?php

namespace App\Livewire\Staff;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Lookup;
use App\Models\Staff;
use App\Services\StaffIncompleteDataService;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Staff\MissingStaffFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/**
 * Staff incomplete data, one detail at a time: the staff who lack it, each
 * with an input for that detail and nothing else. A cell saves the moment it
 * changes - one person, one detail, no Save button - and the row turns
 * green. The staff twin of Students\MissingData.
 *
 * A filled row stays where it is until the page is opened again ($kept), so
 * nothing moves under the clerk while they work down the list.
 *
 * Thin (ADR-002): the rules are the staff form's (MissingStaffFields::rules,
 * from StaffRequest), the writing StaffService's through
 * StaffIncompleteDataService.
 */
class MissingData extends Component
{
    use InteractsWithToasts, WithFileUploads, WithPagination;

    /** The columns a heading can sort the list by (sorted()). */
    private const SORTS = ['name', 'code', 'designation'];

    #[Url]
    public string $field = 'mobile';

    /** A designation code; none for every designation. */
    #[Url]
    public string $designation = '';

    /** 'yes' teaching, 'no' non-teaching, '' both. */
    #[Url]
    public string $teaching = '';

    #[Url]
    public string $search = '';

    #[Url]
    public string $sort = 'name';

    #[Url]
    public string $dir = 'asc';

    /**
     * What is typed in each row: staff id => part => value.
     *
     * @var array<int|string, array<string, ?string>>
     */
    public array $values = [];

    /** @var array<int|string, mixed> photographs chosen, by staff id */
    public array $photos = [];

    /** @var list<int> staff filled on this visit: they stay on the list */
    public array $kept = [];

    public function mount(): void
    {
        abort_unless(Gate::allows('staff.incomplete'), 403);

        if (! MissingStaffFields::exists($this->field)) {
            $this->field = MissingStaffFields::keys()[0];
        }

        IncompleteData::keepFiltersValid($this->designation, $this->teaching);
    }

    public function updated(string $property): void
    {
        // Another detail, designation or search is another list: start it
        // again, with nothing typed and nothing kept from the one before.
        if (in_array($property, ['field', 'designation', 'teaching', 'search'], true)) {
            if ($property === 'field' && ! MissingStaffFields::exists($this->field)) {
                $this->field = MissingStaffFields::keys()[0];
            }

            $this->reset(['values', 'photos', 'kept']);
            $this->resetErrorBag();
            $this->resetPage();
        }
    }

    /**
     * A cell changed: save that one part of that one person. Text saves on
     * blur, a list or a date as it is picked.
     */
    public function updatedValues(mixed $value, string $key): void
    {
        // Called from here, not from the browser, so #[Can] on save() is
        // not consulted: the same check, by hand.
        if ($this->denies('staff.incomplete:edit')) {
            return;
        }

        [$staffId, $part] = array_pad(explode('.', $key, 2), 2, 'value');
        $this->save((int) $staffId, $part);
    }

    /** A photograph chosen in a row: stored straight away. */
    public function updatedPhotos(mixed $file, string $key): void
    {
        $staffId = (int) $key;
        $errorKey = "photos.{$staffId}";

        if ($this->denies('staff.incomplete:edit') || $this->readOnly()) {
            unset($this->photos[$staffId]);

            return;
        }

        // Somebody on this list, or nobody: never a person outside it.
        $staff = $this->person($staffId);
        $this->resetErrorBag($errorKey);

        $valid = Validator::make(['photo' => $file], ['photo' => ['required', 'image', 'max:4096']], [
            'photo.image' => __('The photograph must be a picture file: JPG, PNG or WebP.'),
            'photo.max' => __('The photograph must be under 4 MB.'),
        ]);

        if ($valid->fails()) {
            $this->addError($errorKey, $valid->errors()->first('photo'));

            return;
        }

        try {
            app(StaffIncompleteDataService::class)->attachPhoto($staff, $file, auth()->id());
        } catch (DomainRefusal $e) {
            $this->addError($errorKey, $e->getMessage());

            return;
        }

        unset($this->photos[$staffId]);
        $this->keep($staffId);
        $this->toast(__('Photograph saved for :name.', ['name' => $staff->fullName()]));
    }

    #[Can('staff.incomplete:edit')]
    public function save(int $staffId, string $part = 'value'): void
    {
        $spec = MissingStaffFields::get($this->field);
        $errorKey = "values.{$staffId}.{$part}";

        if (! isset($spec['parts'][$part]) || $this->readOnly()) {
            return;
        }

        // Somebody on this list, or nobody: never a person outside it.
        $staff = $this->person($staffId);
        $this->resetErrorBag($errorKey);
        $value = trim((string) ($this->values[$staffId][$part] ?? ''));

        // PAN and IFSC are capitals; typed small, they are still the same.
        if (in_array($spec['parts'][$part]['column'], ['pan', 'bank_ifsc'], true)) {
            $value = mb_strtoupper($value);
        }

        $valid = Validator::make(
            ['v' => $value],
            ['v' => MissingStaffFields::rules($this->field, $part, $staff->id)],
            MissingStaffFields::messages($this->field, $part, 'v'),
            ['v' => mb_strtolower(match ($part) {
                'pin' => __('PIN code'),
                'account' => __('Account number'),
                'ifsc' => __('IFSC'),
                default => $spec['label'],
            })],
        );

        if ($valid->fails()) {
            $this->addError($errorKey, $valid->errors()->first('v'));

            return;
        }

        try {
            app(StaffIncompleteDataService::class)->fill($staff, $this->field, $part, $value, auth()->id());
        } catch (DomainRefusal $e) {
            $this->addError($errorKey, $e->getMessage());

            return;
        }

        // Aadhaar, PAN and the bank account are not left on the page once
        // they are stored (DPDP, 8.9): the row shows them masked from here on.
        if (in_array($spec['parts'][$part]['column'], MissingStaffFields::SECRET_COLUMNS, true)) {
            unset($this->values[$staffId][$part]);
        }

        $this->keep($staffId);
        $this->toast(__(':detail saved for :name.', ['detail' => $spec['label'], 'name' => $staff->fullName()]));
    }

    /**
     * A heading clicked: sort by it, or turn the direction round when it is
     * already the one in use.
     */
    public function sortOn(string $column): void
    {
        if (! in_array($column, self::SORTS, true)) {
            return;
        }

        $this->dir = $this->sort === $column && $this->dir === 'asc' ? 'desc' : 'asc';
        $this->sort = $column;
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['designation', 'teaching', 'search', 'values', 'photos', 'kept']);
        $this->resetPage();
    }

    /** Read-only without Edit; a salary also needs Payroll's Set salaries. */
    public function readOnly(): bool
    {
        return ! Gate::allows('staff.incomplete:edit')
            || ($this->field === 'salary' && ! Gate::allows('payroll.structure'));
    }

    private function keep(int $staffId): void
    {
        if (! in_array($staffId, $this->kept, true)) {
            $this->kept[] = $staffId;
        }
    }

    /** One person of this list - never one outside it. */
    private function person(int $id): Staff
    {
        return $this->query()->where('staff.id', $id)->firstOrFail();
    }

    /** @return Builder<Staff> */
    private function query(): Builder
    {
        return app(StaffIncompleteDataService::class)->missing(
            $this->field,
            app(LookupCatalogue::class)->id('designation', $this->designation ?: null),
            $this->teaching,
            $this->search,
            $this->kept,
        );
    }

    /**
     * The list in the order the headings ask for: designations in the
     * school's order of the list, not A to Z; the name breaks every tie.
     *
     * @return Builder<Staff>
     */
    private function sorted(): Builder
    {
        $query = $this->query();
        $dir = $this->dir === 'desc' ? 'desc' : 'asc';

        match (in_array($this->sort, self::SORTS, true) ? $this->sort : 'name') {
            'code' => $query->orderBy('staff.employee_code', $dir),
            'designation' => $query->orderBy(Lookup::query()->select('sort_order')->whereColumn('lookups.id', 'staff.designation_id')->limit(1), $dir),
            default => null,
        };

        $nameDir = $this->sort === 'name' ? $dir : 'asc';

        return $query->orderBy('staff.first_name', $nameDir)
            ->orderBy('staff.last_name', $nameDir)
            ->orderBy('staff.id');
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $spec = MissingStaffFields::get($this->field);
        $people = $this->sorted()->paginate(50);

        // What each row's inputs start with: what the record already holds
        // (half an address, say), never over what the clerk has typed. A
        // secret is never put back in a box: the IFSC is, the account is not.
        foreach ($people as $person) {
            if ($spec['editor'] === 'photo') {
                continue;
            }

            foreach (MissingStaffFields::current($person, $this->field) as $part => $value) {
                if (in_array($spec['parts'][$part]['column'], MissingStaffFields::SECRET_COLUMNS, true)) {
                    continue;
                }

                if (! array_key_exists($part, $this->values[$person->id] ?? [])) {
                    $this->values[$person->id][$part] = $value;
                }
            }
        }

        return view('livewire.staff.missing-data', [
            'spec' => $spec,
            'people' => $people,
            'fields' => MissingStaffFields::options(),
            'designations' => app(LookupCatalogue::class)->options('designation'),
            'teachingOptions' => IncompleteData::teachingOptions(),
            'options' => isset($spec['lookup']) ? app(LookupCatalogue::class)->options($spec['lookup']) : [],
            'readOnly' => $this->readOnly(),
            'guide' => $this->guideSteps(),
        ]);
    }

    /**
     * The walk-through balloons. Each names a real thing on the page
     * (`data-guide`); one that is not on screen is skipped.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        return [
            ['target' => '[data-guide="detail"]', 'title' => __('Pick a detail'), 'body' => __('Choose the detail you want to fill, like Mobile. The list shows only the staff who do not have it yet.')],
            ['target' => '[data-guide="filters"]', 'title' => __('Designation'), 'body' => __('Pick a designation, or Teaching or Non-teaching, to work on a few people at a time. Clear puts the filters back.')],
            ['target' => '[data-guide="search"]', 'title' => __('Find a person'), 'body' => __('Type a name or an employee code to find one person.')],
            $this->readOnly()
                ? ['target' => '[data-guide="missing-table"]', 'title' => __('Read only'), 'body' => __('You can read this list but not fill it in. That needs Edit on Staff incomplete data.')]
                : ['target' => '[data-guide="missing-table"]', 'title' => __('Fill it in'), 'body' => __('Type or pick the detail in the last column. It saves by itself when you move to the next one - there is no Save button. A saved row turns green and stays until you open the page again.')],
            ['target' => '[data-guide="nothing-missing"]', 'title' => __('Nothing missing'), 'body' => __('Everyone on this list has this detail. Pick another detail, or go back to all details.')],
            ['target' => '[data-guide="sort"]', 'title' => __('Sort the list'), 'body' => __('Tap a heading like Name or Designation to sort by it. Tap it again to turn the order round.')],
            ['target' => '[data-guide="all-details"]', 'title' => __('All details'), 'body' => __('Goes back to the page that counts every missing detail.')],
        ];
    }
}

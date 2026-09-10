<?php

namespace App\Livewire\Settings;

use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Lookup;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Lookups\LookupUsage;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The master behind every controlled list in the app (ADR-017, M01-18).
 *
 * Designation, department and employment type are the three a school actually
 * edits - every school has its own idea of what a coordinator covers and which
 * departments exist. They are not three screens, because they are not three
 * kinds of thing: one table, one screen, a type picker.
 *
 * Two tiers, and they behave differently on purpose:
 *
 *   - **National** rows ship with the application and are shared. They can be
 *     deactivated so the school stops being offered them, but not renamed -
 *     "OBC" meaning something else in one school is how a UDISE+ return goes
 *     wrong.
 *   - **School** rows belong to this school and are fully editable, unless
 *     something already holds the value.
 */
class LookupMaster extends Component
{
    use InteractsWithToasts;

    /** Which list is being managed. In the URL, so a link opens the same one. */
    #[Url]
    public string $type = 'designation';

    /** @var array<string, mixed> */
    public array $form = [];

    public ?int $editing = null;

    /**
     * Whether the add/edit panel is open. Server state, not an Alpine flag:
     * editing opens it, saving closes it, and a test can assert on it.
     */
    public bool $showForm = false;

    public ?int $confirmingDelete = null;

    /**
     * The lists, grouped the way somebody looks for them.
     *
     * @return array<string, array<string, string>>
     */
    public static function groups(): array
    {
        return [
            'Staff' => [
                'designation' => 'Designations',
                'department' => 'Departments',
                'employment_type' => 'Employment types',
                'qualification' => 'Qualifications',
            ],
            'People' => [
                'gender' => 'Genders',
                'category' => 'Categories',
                'religion' => 'Religions',
                'mother_tongue' => 'Mother tongues',
                'nationality' => 'Nationalities',
                'blood_group' => 'Blood groups',
                'marital_status' => 'Marital statuses',
                'relationship' => 'Relationships',
            ],
        ];
    }

    /** @return array<string, string> */
    public static function types(): array
    {
        return collect(self::groups())->collapse()->all();
    }

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);

        if (! array_key_exists($this->type, self::types())) {
            $this->type = 'designation';
        }

        $this->resetForm();
    }

    public function updatedType(): void
    {
        $this->resetForm();
        $this->confirmingDelete = null;
    }

    public function resetForm(): void
    {
        $this->editing = null;
        $this->showForm = false;
        $this->form = ['code' => '', 'name' => '', 'is_active' => true];
        $this->resetValidation();
    }

    public function startAdding(): void
    {
        $this->resetForm();
        $this->showForm = true;
    }

    public function edit(int $id): void
    {
        $lookup = Lookup::findOrFail($id);

        $this->editing = $lookup->id;
        $this->showForm = true;
        $this->form = $lookup->only(['code', 'name', 'is_active']);
        $this->resetValidation();
    }

    public function save(): void
    {
        $schoolId = app(SchoolContext::class)->schoolId();
        $lookup = $this->editing ? Lookup::findOrFail($this->editing) : null;

        // A national row is shared with every school. Renaming it here would
        // change what the word means for all of them.
        if ($lookup && $lookup->isNational()) {
            $this->toast(__('":name" ships with the application. You can deactivate it, but not rename it.', ['name' => $lookup->name]), 'error');
            $this->resetForm();

            return;
        }

        $this->validate([
            'form.name' => ['required', 'string', 'max:120'],
            'form.code' => [
                'required', 'string', 'max:20', 'regex:/^[A-Z][A-Z0-9_]*$/',
                // Unique against what this school can see, national rows
                // included - two PRINCIPAL codes in one list means the
                // catalogue resolves whichever it happens to read first.
                Rule::unique('lookups', 'code')
                    ->where(fn ($q) => $q->where('type', $this->type)
                        ->whereIn('school_id', array_unique([0, $schoolId ?? 0])))
                    ->ignore($lookup?->id),
            ],
            'form.is_active' => ['boolean'],
        ], [
            'form.code.regex' => __('A code is uppercase letters, digits and underscores — like LAB_ASSISTANT.'),
            'form.code.unique' => __('This list already has that code.'),
        ], [
            'form.name' => 'name',
            'form.code' => 'code',
        ]);

        if ($lookup) {
            $lookup->update($this->form);
            $this->toast(__(':name saved.', ['name' => $lookup->name]));
        } else {
            $lookup = Lookup::create($this->form + [
                // Never 0 from here: 0 is the national tier's own value.
                'school_id' => $schoolId ?? 0,
                'type' => $this->type,
                'sort_order' => (Lookup::where('type', $this->type)->max('sort_order') ?? 0) + 10,
            ]);

            $this->toast(__(':name added to :list.', ['name' => $lookup->name, 'list' => self::types()[$this->type]]));
        }

        // The catalogue is read once per request; without this the list below
        // still shows what it looked like before the save.
        app(LookupCatalogue::class)->forget();

        $this->resetForm();
    }

    /** Switch a value off or on, which is what happens instead of deleting. */
    public function toggleActive(int $id): void
    {
        $lookup = Lookup::findOrFail($id);

        $lookup->update(['is_active' => ! $lookup->is_active]);

        app(LookupCatalogue::class)->forget();

        $this->toast($lookup->is_active
            ? __(':name is offered again.', ['name' => $lookup->name])
            : __(':name is inactive. Records that already hold it keep it; new ones are not offered it.', ['name' => $lookup->name]));
    }

    public function delete(): void
    {
        $lookup = Lookup::findOrFail($this->confirmingDelete);

        if ($lookup->isNational()) {
            $this->confirmingDelete = null;
            $this->toast(__('":name" ships with the application and cannot be removed. Deactivate it instead.', ['name' => $lookup->name]), 'error');

            return;
        }

        $inUse = LookupUsage::count($lookup);

        if ($inUse > 0) {
            $this->confirmingDelete = null;
            // Deleting it would leave those records pointing at nothing, and a
            // report would quietly stop counting them.
            $this->toast(trans_choice(
                '{1}:name is held by 1 record. Deactivate it instead — it stays readable and stops being offered.|[2,*]:name is held by :count records. Deactivate it instead — it stays readable and stops being offered.',
                $inUse,
                ['name' => $lookup->name, 'count' => $inUse],
            ), 'error');

            return;
        }

        $name = $lookup->name;
        $lookup->delete();

        app(LookupCatalogue::class)->forget();

        $this->confirmingDelete = null;
        $this->toast(__(':name removed.', ['name' => $name]));
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $schoolId = app(SchoolContext::class)->schoolId();

        $values = Lookup::query()
            ->visibleTo($schoolId)
            ->where('type', $this->type)
            ->get();

        return view('livewire.settings.lookup-master', [
            'values' => $values,
            'counts' => LookupUsage::countsFor($this->type),
            'groups' => self::groups(),
            'types' => self::types(),
            'label' => self::types()[$this->type],
            'confirming' => $this->confirmingDelete ? Lookup::find($this->confirmingDelete) : null,
        ]);
    }
}

<?php

namespace App\Livewire\Library;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Library\Library;
use App\Models\SchoolClass;
use App\Models\Staff;
use App\Services\Library\LibrarySetupService;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Library setup (LIBRARY_PLAN.md §2, §3; L-06): the school's libraries, the
 * classes each serves, their librarians and their lending rules.
 *
 * The form is a drawer over the list. A class another library already has
 * is shown, greyed, with that library's name - and LibrarySetupService
 * refuses it again if it is sent anyway. A school with one library is never
 * asked about "Primary" or "Senior": the first library is offered every
 * class, and is simply "the library".
 */
class LibrarySetup extends Component
{
    use InteractsWithToasts;

    /** @var array<string, mixed> */
    public array $form = [];

    /** @var list<int|string> */
    public array $classIds = [];

    /** @var list<int|string> */
    public array $staffIds = [];

    public ?int $editingId = null;

    public bool $showForm = false;

    public ?int $confirmingRemove = null;

    public function mount(): void
    {
        abort_unless(Gate::allows('library.setup'), 403);

        $this->resetForm();
    }

    public function resetForm(): void
    {
        $this->editingId = null;
        $this->showForm = false;
        $this->form = $this->blankForm();
        $this->classIds = [];
        $this->staffIds = [];
        $this->resetValidation();
    }

    public function startAdding(LibrarySetupService $setup): void
    {
        if ($this->denies('library.setup:add')) {
            return;
        }

        $this->resetForm();

        // The first library is usually the only one: give it a plain name
        // and every class, and the school changes nothing.
        if (! Library::query()->exists()) {
            $this->form['name'] = __('Library');
            $this->form['code'] = 'L';
        }

        $this->classIds = $setup->unassignedClasses()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->showForm = true;
    }

    public function edit(int $id): void
    {
        $library = Library::query()->with(['classes', 'librarians'])->findOrFail($id);

        $this->editingId = $library->id;
        $this->form = [
            ...$this->blankForm(),
            ...$library->only(['name', 'code', 'loan_days', 'max_books_student', 'max_books_staff', 'due_alert_days', 'auto_membership', 'staff_allowed', 'block_when_overdue', 'max_renewals', 'fine_enabled', 'is_active']),
            'fine_per_day' => $library->fine_per_day === '0.00' ? '' : $library->fine_per_day,
            'fine_max' => $library->fine_max ?? '',
        ];
        $this->classIds = $library->classes->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->staffIds = $library->librarians->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->resetValidation();
        $this->showForm = true;
    }

    /** Tick every class no other library has. */
    public function tickFreeClasses(LibrarySetupService $setup): void
    {
        $owners = $setup->classOwners();
        $free = SchoolClass::query()->where('is_active', true)->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => ! isset($owners[$id]) || $owners[$id]->id === $this->editingId)
            ->all();

        $this->classIds = array_values(array_unique([...array_map('intval', $this->classIds), ...$free]));
    }

    public function save(LibrarySetupService $setup): void
    {
        if ($this->denies($this->editingId ? 'library.setup:edit' : 'library.setup:add')) {
            return;
        }

        $rules = [];
        $library = $this->editingId ? Library::query()->findOrFail($this->editingId) : null;

        foreach (LibrarySetupService::rules($library) as $field => $rule) {
            $rules['form.'.$field] = array_map(
                fn ($r) => is_string($r) ? str_replace('required_if_accepted:', 'required_if_accepted:form.', $r) : $r,
                $rule,
            );
        }

        $this->validate(
            $rules,
            collect(LibrarySetupService::messages())->mapWithKeys(fn ($m, $k) => ['form.'.$k => $m])->all(),
            collect(LibrarySetupService::attributes())->mapWithKeys(fn ($a, $k) => ['form.'.$k => $a])->all(),
        );

        try {
            $saved = $setup->save($library, $this->form, $this->classIds, $this->staffIds);
        } catch (DomainRefusal $refusal) {
            $this->addError($refusal->field === 'classIds' ? 'classIds' : 'form.'.($refusal->field ?? 'name'), $refusal->getMessage());
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->resetForm();
        $this->toast(__(':name saved.', ['name' => $saved->name]));
    }

    #[Can('library.setup:delete')]
    public function remove(LibrarySetupService $setup): void
    {
        $library = Library::query()->find($this->confirmingRemove);
        $this->confirmingRemove = null;

        if ($library === null) {
            return;
        }

        try {
            $setup->remove($library);
            $this->toast(__(':name removed.', ['name' => $library->name]));
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());
        }
    }

    #[Layout('components.layouts.app')]
    public function render(LibrarySetupService $setup)
    {
        $libraries = Library::query()
            ->with(['classes' => fn ($q) => $q->ordered(), 'librarians'])
            ->withCount('books')
            ->ordered()
            ->get();

        return view('livewire.library.library-setup', [
            'libraries' => $libraries,
            'unassigned' => $libraries->isEmpty() ? collect() : $setup->unassignedClasses(),
            'classes' => $this->showForm ? SchoolClass::query()->where('is_active', true)->ordered()->get() : collect(),
            'owners' => $this->showForm ? $setup->classOwners() : [],
            'staff' => $this->showForm
                ? Staff::query()->active()->orderBy('first_name')->orderBy('last_name')->get()
                    // Somebody already a librarian here stays listed even if they have left.
                    ->merge(Staff::query()->whereKey($this->staffIds)->get())->unique('id')
                : collect(),
        ]);
    }

    /** @return array<string, mixed> */
    private function blankForm(): array
    {
        return [
            'name' => '',
            'code' => '',
            ...Library::RULE_DEFAULTS,
            'fine_per_day' => '',
            'fine_max' => '',
            'is_active' => true,
        ];
    }
}

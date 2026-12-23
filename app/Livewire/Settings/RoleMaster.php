<?php

namespace App\Livewire\Settings;

use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Role;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Role master (ADR-004).
 *
 * Roles are not a `lookups` vocabulary: code branches on them, so a school
 * adding "Lab technician" gets a role that behaves like a plain staff account
 * until somebody writes a policy for it - and that is honest, whereas letting
 * them invent "Super admin 2" would not be.
 *
 * System roles are read-only in name and code and cannot be deleted. Removing
 * "Super admin" would lock a school out of its own installation.
 */
class RoleMaster extends Component
{
    use InteractsWithToasts;

    /** @var array<string, mixed> */
    public array $form = [];

    public ?int $editing = null;

    /**
     * Whether the add/edit panel is open. Server state, not an Alpine flag:
     * editing opens it, saving closes it, and a test can assert on it.
     */
    public bool $showForm = false;

    public ?int $confirmingDelete = null;

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);

        $this->resetForm();
    }

    public function resetForm(): void
    {
        $this->editing = null;
        $this->showForm = false;
        $this->form = ['code' => '', 'name' => '', 'scope' => 'staff', 'description' => ''];
        $this->resetValidation();
    }

    public function startAdding(): void
    {
        $this->resetForm();
        $this->showForm = true;
    }

    public function edit(int $id): void
    {
        $role = Role::findOrFail($id);

        $this->editing = $role->id;
        $this->showForm = true;
        $this->form = $role->only(['code', 'name', 'scope', 'description']);
        $this->resetValidation();
    }

    public function save(): void
    {
        if ($this->denies($this->editing ? 'settings.roles:edit' : 'settings.roles:add')) {
            return;
        }

        $role = $this->editing ? Role::findOrFail($this->editing) : null;

        $this->validate([
            'form.code' => [
                'required', 'string', 'max:40', 'regex:/^[a-z][a-z0-9_]*$/',
                Rule::unique('roles', 'code')->ignore($role?->id)->whereNull('deleted_at'),
            ],
            'form.name' => ['required', 'string', 'max:80'],
            'form.scope' => ['required', Rule::in(Role::SCOPES)],
            'form.description' => ['nullable', 'string', 'max:200'],
        ], [
            'form.code.regex' => __('A code is lowercase letters, digits and underscores — like lab_technician.'),
        ], [
            'form.code' => __('code'),
            'form.name' => __('name'),
            'form.scope' => __('scope'),
        ]);

        if ($role?->is_system) {
            // The code is what the code branches on, and the scope decides who
            // may be given it. Renaming is fine; redefining is not.
            $this->form['code'] = $role->code;
            $this->form['scope'] = $role->scope;
        }

        if ($role) {
            $role->update($this->form);
            $this->toast(__('Role :name saved.', ['name' => $role->name]));
        } else {
            $role = Role::create($this->form + [
                'is_system' => false,
                'sort_order' => (Role::max('sort_order') ?? 0) + 10,
            ]);

            $this->toast(__('Role :name added.', ['name' => $role->name]));
        }

        $this->resetForm();
    }

    #[Can('settings.roles:delete')]
    public function delete(): void
    {
        $role = Role::findOrFail($this->confirmingDelete);

        if ($role->is_system) {
            $this->confirmingDelete = null;
            $this->toast(__('":name" ships with the application and cannot be removed.', ['name' => $role->name]), 'error');

            return;
        }

        $inUse = $role->users()->count() + $role->staff()->count();

        if ($inUse > 0) {
            $this->confirmingDelete = null;
            // Deleting it would leave those people with no role at all, which
            // is a silent loss of access rather than an error anyone can read.
            $this->toast(trans_choice(
                '{1}:name is held by 1 person. Move them to another role first.|[2,*]:name is held by :count people. Move them to another role first.',
                $inUse,
                ['name' => $role->name, 'count' => $inUse],
            ), 'error');

            return;
        }

        $name = $role->name;
        $role->delete();

        $this->confirmingDelete = null;
        $this->toast(__('Role :name removed.', ['name' => $name]));
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $roles = Role::query()
            ->ordered()
            ->withCount(['users', 'staff'])
            ->get();

        return view('livewire.settings.role-master', [
            'roles' => $roles,
            'scopes' => [
                'system' => __('System'),
                'staff' => __('Staff'),
                'student' => __('Student'),
                'parent' => __('Parent / guardian'),
            ],
            'confirming' => $this->confirmingDelete ? Role::find($this->confirmingDelete) : null,
            'mine' => auth()->user()?->role,
            'peopleWithoutRole' => User::query()->whereNull('role_id')->count()
                + Staff::query()->whereNull('role_id')->count(),
        ]);
    }
}

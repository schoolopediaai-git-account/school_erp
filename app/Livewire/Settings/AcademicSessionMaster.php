<?php

namespace App\Livewire\Settings;

use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\AcademicSession;
use App\Services\AcademicStructureService;
use App\Support\Context\SchoolContext;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;
use RuntimeException;

/**
 * Academic sessions: add a new one, edit a previous one, and set the school
 * default.
 *
 * The default is what a user sees until they choose otherwise. Changing it does
 * not drag along anyone who has already switched - that is the point of the
 * per-user selection, and this screen says so rather than leaving it to be
 * discovered.
 */
class AcademicSessionMaster extends Component
{
    use InteractsWithToasts;

    /** @var array<string, mixed> */
    public array $form = [];

    public ?int $editing = null;

    public ?int $confirmingDelete = null;

    public ?int $confirmingDefault = null;

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);

        $this->resetForm();
    }

    public function resetForm(): void
    {
        $this->editing = null;
        $this->form = [
            'name' => '',
            'code' => '',
            'starts_on' => '',
            'ends_on' => '',
            'note' => '',
            'is_current' => false,
            'is_locked' => false,
        ];
        $this->resetValidation();
    }

    public function edit(int $id): void
    {
        $session = AcademicSession::findOrFail($id);

        $this->editing = $session->id;
        $this->form = [
            'name' => $session->name,
            'code' => $session->code,
            'starts_on' => $session->starts_on?->toDateString(),
            'ends_on' => $session->ends_on?->toDateString(),
            'note' => $session->note,
            'is_current' => $session->is_current,
            'is_locked' => $session->is_locked,
        ];
        $this->resetValidation();
    }

    public function save(AcademicStructureService $structure): void
    {
        if ($this->denies($this->editing ? 'settings.sessions:edit' : 'settings.sessions:add')) {
            return;
        }

        // A removed session does not hold its name against a new one.
        $unique = Rule::unique('academic_sessions', 'name')->ignore($this->editing)->whereNull('deleted_at');

        $this->validate([
            'form.name' => ['required', 'string', 'max:20', $unique],
            'form.code' => ['nullable', 'string', 'max:20'],
            'form.starts_on' => ['required', 'date'],
            // A session that ends before it starts is a typo, and every report
            // built on the range would quietly return nothing.
            'form.ends_on' => ['required', 'date', 'after:form.starts_on'],
            'form.note' => ['nullable', 'string', 'max:500'],
        ], [
            'form.ends_on.after' => __('The session must end after it starts.'),
        ], [
            'form.name' => __('session name'),
            'form.starts_on' => __('start date'),
            'form.ends_on' => __('end date'),
        ]);

        $session = $structure->saveSession(
            $this->form,
            $this->editing ? AcademicSession::findOrFail($this->editing) : null,
        );

        $this->resetForm();
        $this->toast(__('Session :name saved.', ['name' => $session->name]));
    }

    #[Can('settings.sessions:edit')]
    public function makeDefault(AcademicStructureService $structure): void
    {
        $session = AcademicSession::findOrFail($this->confirmingDefault);
        $structure->makeDefault($session);

        $this->confirmingDefault = null;
        $this->toast(__(':name is now the school default. Users who picked their own session keep it.', ['name' => $session->name]));
    }

    #[Can('settings.sessions:delete')]
    public function delete(AcademicStructureService $structure): void
    {
        try {
            $session = AcademicSession::findOrFail($this->confirmingDelete);
            $structure->deleteSession($session);
            $this->toast(__('Session :name removed.', ['name' => $session->name]));
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());
        }

        $this->confirmingDelete = null;
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        return view('livewire.settings.academic-session-master', [
            'sessions' => AcademicSession::query()
                ->withCount('enrollments')
                ->orderByDesc('starts_on')
                ->get(),
            'mySession' => app(SchoolContext::class)->session(),
            'confirmDelete' => $this->confirmingDelete ? AcademicSession::find($this->confirmingDelete) : null,
            'confirmDefault' => $this->confirmingDefault ? AcademicSession::find($this->confirmingDefault) : null,
        ]);
    }
}

<?php

namespace App\Livewire\Timetable;

use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Room;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Services\TimetableSetupService;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Component;
use RuntimeException;

/**
 * The school's rooms: classrooms, labs, the library and the grounds. A
 * subject that needs a lab or the ground asks for the kind, and the
 * timetable finds one free. Each section's own room is set on the
 * timetable setup screen.
 */
class RoomList extends Component
{
    use InteractsWithToasts;

    /** @var array{name: string, kind: string, capacity: string} */
    public array $form = ['name' => '', 'kind' => '', 'capacity' => ''];

    public ?int $editingId = null;

    public ?int $confirmingDelete = null;

    public string $kind = '';

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);

        $this->form['kind'] = $this->classroomKind();
    }

    /** The school's classroom kind - what a new room starts as. */
    private function classroomKind(): string
    {
        return app(LookupCatalogue::class)->firstMappedTo('room_kind', 'CLASSROOM') ?? '';
    }

    public function edit(int $id): void
    {
        $room = Room::findOrFail($id);
        $this->editingId = $room->id;
        $this->form = ['name' => $room->name, 'kind' => $room->kind, 'capacity' => (string) ($room->capacity ?? '')];
        $this->resetErrorBag();
    }

    public function cancel(): void
    {
        $this->editingId = null;
        $this->form = ['name' => '', 'kind' => $this->form['kind'] ?: $this->classroomKind(), 'capacity' => ''];
        $this->resetErrorBag();
    }

    public function save(TimetableSetupService $setup): void
    {
        if ($this->denies($this->editingId ? 'settings.rooms:edit' : 'settings.rooms:add')) {
            return;
        }

        $this->validate([
            'form.name' => ['required', 'string', 'max:40'],
            'form.capacity' => ['nullable', 'integer', 'min:1', 'max:2000'],
        ], [], ['form.name' => __('name'), 'form.capacity' => __('seats')]);

        try {
            $room = $setup->saveRoom($this->form, $this->editingId ? Room::find($this->editingId) : null);
        } catch (RuntimeException $e) {
            $this->addError('form.name', $e->getMessage());

            return;
        }

        $this->toast($this->editingId ? __(':name saved.', ['name' => $room->name]) : __(':name added.', ['name' => $room->name]));
        $this->cancel();
    }

    #[Can('settings.rooms:delete')]
    public function delete(TimetableSetupService $setup): void
    {
        $room = Room::findOrFail($this->confirmingDelete);
        $this->confirmingDelete = null;

        try {
            $setup->deleteRoom($room);
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        if ($this->editingId === $room->id) {
            $this->cancel();
        }

        $this->toast(__(':name removed.', ['name' => $room->name]));
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $rooms = Room::query()->ordered()->get();

        // Which section calls each room home, for the list.
        $homes = DB::table('school_class_section')->whereNotNull('room_id')
            ->where('academic_session_id', SchoolClass::sectionSessionId())
            ->get(['room_id', 'school_class_id', 'section_id']);
        $classes = SchoolClass::query()->whereIn('id', $homes->pluck('school_class_id'))->pluck('code', 'id');
        $sections = Section::query()->whereIn('id', $homes->pluck('section_id'))->pluck('name', 'id');
        $homeOf = $homes->mapWithKeys(fn ($h) => [$h->room_id => ($classes[$h->school_class_id] ?? '?').' / '.($sections[$h->section_id] ?? '?')]);

        $counts = $rooms->countBy('kind');

        return view('livewire.timetable.rooms', [
            'rooms' => $this->kind ? $rooms->where('kind', $this->kind)->values() : $rooms,
            'counts' => $counts,
            'total' => $rooms->count(),
            'kinds' => Room::kinds(),
            'homeOf' => $homeOf,
            'confirmDelete' => $this->confirmingDelete ? Room::find($this->confirmingDelete) : null,
        ]);
    }
}

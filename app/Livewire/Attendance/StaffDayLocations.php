<?php

namespace App\Livewire\Attendance;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Staff;
use App\Models\StaffAttendance;
use App\Services\StaffLocationReportService;
use App\Services\StaffLocationSettingService;
use Illuminate\Support\Carbon;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The drawer on the staff register with one person's in / out list for the
 * day (staff-location-attendance-contract.md §5). A component of its own so
 * opening it never re-renders the register under the marks being typed.
 *
 * Whoever may edit the register (attendance.staff.mark:edit) writes the
 * optional note against an out; it changes nothing in the attendance.
 */
class StaffDayLocations extends Component
{
    use InteractsWithToasts;

    public ?int $staffId = null;

    public string $date = '';

    /** @var array<int|string, string> event id => note being typed */
    public array $notes = [];

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);
        $this->authorize('attendance.staff.mark');
    }

    #[On('show-staff-day-locations')]
    public function open(int $staffId, string $date): void
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || Staff::query()->whereKey($staffId)->doesntExist()) {
            return;
        }

        $this->staffId = $staffId;
        $this->date = $date;
        $this->resetErrorBag();
        $this->notes = app(StaffLocationReportService::class)->dayEvents($staffId, $date)
            ->mapWithKeys(fn ($e) => [$e->id => (string) $e->note])
            ->all();
    }

    public function close(): void
    {
        $this->reset(['staffId', 'date', 'notes']);
    }

    #[Can('attendance.staff.mark:edit')]
    public function saveNote(int $eventId, StaffLocationSettingService $service): void
    {
        $this->resetErrorBag('notes.'.$eventId);

        try {
            $event = $service->saveNote($eventId, $this->notes[$eventId] ?? '', auth()->id());
        } catch (DomainRefusal $refusal) {
            $this->addError('notes.'.$eventId, $refusal->getMessage());

            return;
        }

        $this->notes[$eventId] = (string) $event->note;
        $this->toast($event->note === null ? __('Note removed.') : __('Note saved.'));
    }

    public function render(StaffLocationReportService $report)
    {
        $staff = $this->staffId ? Staff::query()->find($this->staffId) : null;

        return view('livewire.attendance.staff-day-locations', [
            'staff' => $staff,
            'day' => $this->date !== '' ? Carbon::parse($this->date) : null,
            'events' => $staff ? $report->dayEvents($staff->id, $this->date) : collect(),
            'mark' => $staff ? StaffAttendance::query()->where('staff_id', $staff->id)->whereDate('date', $this->date)->first() : null,
        ]);
    }
}

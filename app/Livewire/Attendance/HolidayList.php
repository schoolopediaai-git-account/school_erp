<?php

namespace App\Livewire\Attendance;

use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Holiday;
use App\Services\AttendanceService;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Component;
use RuntimeException;

/**
 * Days the school is shut on top of Sundays. Add one day or a range (the
 * Diwali break), remove one. Nobody is marked on a holiday and it is not a
 * working day in any percentage.
 */
class HolidayList extends Component
{
    use InteractsWithToasts;

    /** @var array{from: string, to: string, name: string} */
    public array $form = ['from' => '', 'to' => '', 'name' => ''];

    public ?int $confirmingDelete = null;

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);
    }

    public function add(AttendanceService $attendance): void
    {
        $this->validate([
            'form.from' => ['required', 'date'],
            'form.to' => ['nullable', 'date', 'after_or_equal:form.from'],
            'form.name' => ['required', 'string', 'max:80'],
        ], [
            'form.to.after_or_equal' => __('The last day cannot be before the first.'),
        ], [
            'form.from' => 'date',
            'form.to' => 'last day',
            'form.name' => 'name',
        ]);

        try {
            $added = $attendance->declareHoliday(
                Carbon::parse($this->form['from']),
                $this->form['to'] ? Carbon::parse($this->form['to']) : null,
                $this->form['name'],
            );
        } catch (RuntimeException $e) {
            $this->addError('form.from', $e->getMessage());

            return;
        }

        $this->form = ['from' => '', 'to' => '', 'name' => ''];
        $this->resetValidation();
        $this->toast(trans_choice('{0}Those days were already holidays.|{1}1 holiday added.|[2,*]:count holidays added.', $added, ['count' => $added]));
    }

    public function delete(): void
    {
        $holiday = Holiday::findOrFail($this->confirmingDelete);
        $holiday->delete();

        $this->confirmingDelete = null;
        $this->toast(__(':date is a working day again.', ['date' => $holiday->date->format('d/m/Y')]));
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $session = app(SchoolContext::class)->session();

        $holidays = Holiday::query()
            ->when($session, fn ($q) => $q->whereBetween('date', [$session->starts_on, $session->ends_on]))
            ->orderBy('date')
            ->get();

        return view('livewire.attendance.holidays', [
            'upcoming' => $holidays->filter(fn (Holiday $h) => $h->date->gte(today()))->values(),
            'past' => $holidays->filter(fn (Holiday $h) => $h->date->lt(today()))->reverse()->values(),
            'session' => $session,
            'confirmDelete' => $this->confirmingDelete ? Holiday::find($this->confirmingDelete) : null,
        ]);
    }
}

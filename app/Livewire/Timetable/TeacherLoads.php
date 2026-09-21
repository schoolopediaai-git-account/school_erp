<?php

namespace App\Livewire\Timetable;

use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Staff;
use App\Models\Subject;
use App\Services\TimetableSetupService;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Every teacher's week as it has been assigned: periods against their limit,
 * the sections and subjects that make it up, and the section they are class
 * teacher of. Tap a teacher to set their limits, what they can teach and
 * the periods they are never free for.
 *
 * The list is where an over-loaded teacher or an idle one is spotted before
 * the generator is asked for a timetable it cannot make.
 */
class TeacherLoads extends Component
{
    use InteractsWithToasts;

    #[Url(as: 'teacher')]
    public ?int $openId = null;

    /** @var array{max_per_day: int|string, max_per_week: int|string, max_in_a_row: int|string, unavailable: list<string>, subjects: list<string>} */
    public array $limits = ['max_per_day' => 7, 'max_per_week' => 32, 'max_in_a_row' => 4, 'unavailable' => [], 'subjects' => []];

    public function mount(TimetableSetupService $setup): void
    {
        abort_unless(auth()->check(), 403);

        if ($this->openId) {
            $this->open($this->openId, $setup);
        }
    }

    public function open(int $id, TimetableSetupService $setup): void
    {
        $staff = Staff::with(['canTeach', 'limit'])->find($id);

        if ($staff === null) {
            $this->openId = null;

            return;
        }

        $this->openId = $staff->id;
        $this->limits = $setup->limitsFor($staff) + ['subjects' => []];
        $this->limits['subjects'] = $staff->canTeach->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->resetErrorBag();
    }

    public function close(): void
    {
        $this->openId = null;
    }

    /** Never free, or free again, for one period of the week. */
    public function toggleSlot(string $slot): void
    {
        if (! preg_match('/^[1-7]-\d{1,2}$/', $slot)) {
            return;
        }

        $current = $this->limits['unavailable'] ?? [];
        $this->limits['unavailable'] = in_array($slot, $current, true)
            ? array_values(array_diff($current, [$slot]))
            : [...$current, $slot];
    }

    /** A whole day off (a part-timer), or back on. */
    public function toggleDay(int $weekday, int $periods): void
    {
        $day = array_map(fn ($p) => "{$weekday}-{$p}", range(1, max(1, $periods)));
        $current = $this->limits['unavailable'] ?? [];
        $allOff = array_diff($day, $current) === [];

        $this->limits['unavailable'] = $allOff
            ? array_values(array_diff($current, $day))
            : array_values(array_unique([...$current, ...$day]));
    }

    public function save(TimetableSetupService $setup): void
    {
        $this->validate([
            'limits.max_per_day' => ['required', 'integer', 'min:1', 'max:12'],
            'limits.max_per_week' => ['required', 'integer', 'min:1', 'max:60'],
            'limits.max_in_a_row' => ['required', 'integer', 'min:1', 'max:12'],
        ], [], [
            'limits.max_per_day' => 'periods a day',
            'limits.max_per_week' => 'periods a week',
            'limits.max_in_a_row' => 'periods in a row',
        ]);

        $staff = Staff::findOrFail($this->openId);
        $setup->setLimits($staff, $this->limits);
        $setup->setCapabilities($staff, array_map('intval', $this->limits['subjects'] ?? []));

        $this->open($staff->id, $setup);
        $this->toast(__(':name saved.', ['name' => $staff->fullName()]));
    }

    #[Layout('components.layouts.app')]
    public function render(TimetableSetupService $setup)
    {
        $loads = $setup->teacherLoads();
        $open = $this->openId ? $loads->first(fn ($r) => $r['staff']->id === $this->openId) : null;
        $bell = $setup->defaultSchedule();

        return view('livewire.timetable.teacher-loads', [
            'loads' => $loads->sortBy([fn ($a, $b) => $b['over'] <=> $a['over'], fn ($a, $b) => $b['periods'] <=> $a['periods']])->values(),
            'open' => $open,
            'subjects' => Subject::query()->active()->shownIn('timetable')->ordered()->get(),
            'bell' => $bell,
            'weekdays' => collect($bell?->workingDays() ?? range(1, 6))->mapWithKeys(fn ($d) => [$d => [
                'name' => Carbon::now()->startOfWeek()->addDays($d - 1)->translatedFormat('D'),
                'periods' => $bell?->periodsOn($d) ?? 8,
            ]])->all(),
            'maxPeriods' => $bell?->periodCount() ?? 8,
            'totals' => [
                'teachers' => $loads->count(),
                'periods' => $loads->sum('periods'),
                'capacity' => $loads->sum(fn ($r) => $r['limits']['max_per_week']),
                'over' => $loads->where('over', true)->count(),
                'idle' => $loads->where('periods', 0)->count(),
            ],
        ]);
    }
}

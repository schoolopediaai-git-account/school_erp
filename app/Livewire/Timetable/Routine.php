<?php

namespace App\Livewire\Timetable;

use App\Livewire\Concerns\PicksClassSection;
use App\Models\BellSlot;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Timetable;
use App\Services\TimetableService;
use App\Services\TimetableSetupService;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The routine as people read it: one section's week, or one teacher's.
 *
 * It shows the routine running today unless another version is asked for -
 * a draft being reviewed, or last term's, which stays readable for good
 * (ADR-011). The grid scrolls sideways on a phone only if it must: the day
 * list comes first there, one day at a time.
 */
class Routine extends Component
{
    use PicksClassSection;

    public const VIEWS = ['class', 'teacher'];

    #[Url(as: 'show')]
    public string $mode = 'class';

    /** A section as "<class>-<section>", or a staff id when showing a teacher. */
    #[Url(as: 'for')]
    public string $for = '';

    #[Url(as: 'v')]
    public ?int $timetableId = null;

    /** Which day a phone is showing. */
    #[Url(as: 'day')]
    public ?int $day = null;

    public function mount(TimetableService $service, TimetableSetupService $setup): void
    {
        abort_unless(auth()->check(), 403);

        $this->mode = in_array($this->mode, self::VIEWS, true) ? $this->mode : 'class';
        $this->day ??= today()->dayOfWeekIso;

        if ($this->for === '') {
            $this->for = $this->mode === 'teacher'
                ? (string) ($setup->teachingStaff()->first()?->id ?? '')
                : (string) array_key_first($this->sectionOptions());
        }
    }

    public function setMode(string $mode, TimetableSetupService $setup): void
    {
        $this->mode = in_array($mode, self::VIEWS, true) ? $mode : 'class';
        $this->for = $this->mode === 'teacher'
            ? (string) ($setup->teachingStaff()->first()?->id ?? '')
            : (string) array_key_first($this->sectionOptions());
    }

    /**
     * What the two class-section dropdowns offer. The teacher view picks a
     * person, not a class, and has no business here.
     *
     * @return array<string, string>
     */
    public function classSectionOptions(string $property): array
    {
        return $property === 'for' && $this->mode !== 'teacher' ? $this->sectionOptions() : [];
    }

    /** @return array<string, string> */
    public function sectionOptions(): array
    {
        $options = [];

        foreach (SchoolClass::query()->where('is_active', true)->ordered()->get() as $class) {
            $sections = $class->sections()->wherePivot('is_active', true)->get();

            if ($sections->isEmpty()) {
                $options[$class->id.'-0'] = $class->name;

                continue;
            }

            foreach ($sections as $section) {
                $options[$class->id.'-'.$section->id] = $class->name.' · '.$section->name;
            }
        }

        return $options;
    }

    #[Layout('components.layouts.app')]
    public function render(TimetableService $service, TimetableSetupService $setup)
    {
        $timetable = $this->timetableId
            ? Timetable::find($this->timetableId)
            : ($service->current() ?? $service->draft());

        $class = null;
        $section = null;
        $staff = null;
        $grid = [];
        $rows = collect();
        $days = [];

        if ($timetable && $this->mode === 'teacher' && $this->for !== '') {
            $staff = Staff::with('canTeach')->find((int) $this->for);
            $grid = $staff ? $service->teacherGrid($timetable, $staff) : [];
            $schedule = $setup->defaultSchedule();
        } elseif ($timetable && $this->for !== '') {
            [$classId, $sectionId] = array_map('intval', explode('-', $this->for.'-0'));
            $class = SchoolClass::find($classId);
            $section = $sectionId ? Section::find($sectionId) : null;
            $grid = $class ? $service->sectionGrid($timetable, $class, $section) : [];
            $schedule = $class ? $setup->scheduleFor($class) : $setup->defaultSchedule();
        } else {
            $schedule = $setup->defaultSchedule();
        }

        if ($schedule) {
            $rows = $schedule->slots->whereIn('kind', [BellSlot::PERIOD, BellSlot::BREAK])->values();
            $days = collect(range(1, 7))
                ->filter(fn ($d) => $schedule->periodsOn($d) > 0)
                ->mapWithKeys(fn ($d) => [$d => [
                    'name' => Carbon::now()->startOfWeek()->addDays($d - 1)->translatedFormat('D'),
                    'long' => Carbon::now()->startOfWeek()->addDays($d - 1)->translatedFormat('l'),
                    'periods' => $schedule->periodsOn($d),
                ]])
                ->all();
        }

        if ($days !== [] && ! isset($days[$this->day])) {
            $this->day = (int) array_key_first($days);
        }

        return view('livewire.timetable.routine', [
            'timetable' => $timetable,
            'current' => $service->current(),
            'versions' => $service->versions(),
            'class' => $class,
            'section' => $section,
            'staff' => $staff,
            'grid' => $grid,
            'rows' => $rows,
            'days' => $days,
            'sections' => $this->sectionOptions(),
            'teachers' => $setup->teachingStaff()->mapWithKeys(fn (Staff $s) => [$s->id => $s->fullName()])->all(),
        ]);
    }
}

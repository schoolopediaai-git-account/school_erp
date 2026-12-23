<?php

namespace App\Livewire\Timetable;

use App\Livewire\Attributes\Can;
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

    /**
     * all | over | room | idle - which teachers the list shows. Filtering
     * happens in the browser; the value lives here so it rides in the URL,
     * and the figures at the top can open the list already narrowed.
     */
    #[Url(as: 'show', except: 'all')]
    public string $show = 'all';

    /** @var array{max_per_day: int|string, max_per_week: int|string, max_in_a_row: int|string, unavailable: list<string>, subjects: list<string>} */
    public array $limits = ['max_per_day' => 7, 'max_per_week' => 32, 'max_in_a_row' => 4, 'unavailable' => [], 'subjects' => []];

    public function mount(TimetableSetupService $setup): void
    {
        abort_unless(auth()->check(), 403);

        $this->show = in_array($this->show, ['all', 'over', 'room', 'idle'], true) ? $this->show : 'all';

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

    #[Can('timetable.teachers:edit')]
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
            'guide' => $this->guideSteps(),
            'teacherGuide' => $open ? $this->teacherGuideSteps() : [],
        ]);
    }

    /**
     * The page's walk-through. Each balloon names a real thing on the page
     * (`data-guide`).
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        return [
            ['target' => '[data-guide="tl-stats"]', 'title' => __('Load in numbers'), 'body' => __('Teachers, the periods given out, who is over their limit and who has none. Tap a box to see those teachers.')],
            ['target' => '[data-guide="tl-find"]', 'title' => __('Find'), 'body' => __('Type a teacher\'s name or a subject to find them.')],
            ['target' => '[data-guide="tl-show"]', 'title' => __('Show'), 'body' => __('All, Over, Has room or No periods narrows the cards below.')],
            ['target' => '[data-guide="tl-list"]', 'title' => __('Each teacher'), 'body' => __('A card shows the periods a week against their limit. A red edge means over the limit. Tap a card to open the teacher.')],
            ['target' => '[data-guide="tl-setup"]', 'title' => __('Timetable setup'), 'body' => __('Subjects and periods are given to teachers there.')],
        ];
    }

    /**
     * The walk-through inside one teacher's drawer. Save is skipped for
     * somebody without Edit.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function teacherGuideSteps(): array
    {
        return [
            ['title' => __('One teacher'), 'body' => __('Here you set this teacher\'s limits, the periods they are never free, and the subjects they can teach.')],
            ['target' => '[data-guide="tl-limits"]', 'title' => __('Limits'), 'body' => __('The most periods they take in a day, in a week, and one after another. The timetable never goes over these.')],
            ['target' => '[data-guide="tl-never-free"]', 'title' => __('Never free'), 'body' => __('Tap a period they cannot teach: it turns red with a cross. Tap a day\'s name to block the whole day. Tap again to free it.')],
            ['target' => '[data-guide="tl-can-teach"]', 'title' => __('Can teach'), 'body' => __('Tick every subject this teacher can teach.')],
            ['target' => '[data-guide="tl-this-session"]', 'title' => __('This session'), 'body' => __('The sections and subjects they have now, with periods a week. These are changed on Timetable setup.')],
            ['target' => '[data-guide="tl-save"]', 'title' => __('Save'), 'body' => __('Keeps the changes. Nothing is saved until you press it.')],
            ['target' => '[data-guide="tl-close"]', 'title' => __('Close'), 'body' => __('Closes the panel. Changes you did not save are lost.')],
        ];
    }
}

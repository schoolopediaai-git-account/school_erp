<?php

namespace App\Livewire\Timetable;

use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\BellSchedule;
use App\Models\BellSlot;
use App\Models\SchoolClass;
use App\Services\TimetableSetupService;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * The school's bell: assembly, periods and breaks with their times, and how
 * many periods each weekday runs. One timing for the main school, usually a
 * shorter one for the pre-primary wing; every class follows the default
 * unless it is put on another.
 *
 * The whole timing is edited on screen and saved in one go - its rows are
 * numbered as a set (period 1, 2, 3...), and half a bell saved is a routine
 * pointing at the wrong times.
 */
class BellTimings extends Component
{
    use InteractsWithToasts;

    /** Minutes a new row gets, by kind. */
    private const LENGTHS = [BellSlot::PERIOD => 40, BellSlot::BREAK => 15, BellSlot::ASSEMBLY => 20];

    #[Url(as: 'timing')]
    public ?int $scheduleId = null;

    /** @var array{name: string, days: array<int, int>, slots: list<array{kind: string, label: ?string, starts_at: string, ends_at: string}>, classes: list<int>} */
    public array $form = ['name' => '', 'days' => [], 'slots' => [], 'classes' => []];

    public bool $confirmingDelete = false;

    public function mount(TimetableSetupService $setup): void
    {
        abort_unless(auth()->check(), 403);

        $this->scheduleId ??= $setup->defaultSchedule()?->id;
        $this->load($setup);
    }

    public function select(int $id, TimetableSetupService $setup): void
    {
        $this->scheduleId = $id;
        $this->confirmingDelete = false;
        $this->resetErrorBag();
        $this->load($setup);
    }

    /** A new timing starts as a copy of the default: most differ in a few rows. */
    public function startNew(TimetableSetupService $setup): void
    {
        $this->scheduleId = null;
        $this->load($setup);
        $this->form['name'] = '';
        $this->form['classes'] = [];
    }

    private function load(TimetableSetupService $setup): void
    {
        $schedule = $this->scheduleId ? BellSchedule::with('slots')->find($this->scheduleId) : null;
        $source = $schedule ?? $setup->defaultSchedule();

        if ($source === null) {
            $this->form = $this->template();

            return;
        }

        $this->scheduleId = $schedule?->id;
        $this->form = [
            'name' => $source->name,
            'days' => collect(range(1, 7))->mapWithKeys(fn ($d) => [$d => $source->periodsOn($d)])->all(),
            'slots' => $source->slots->map(fn (BellSlot $s) => [
                'kind' => $s->kind,
                'label' => $s->label,
                'starts_at' => TimetableSetupService::hm($s->starts_at),
                'ends_at' => TimetableSetupService::hm($s->ends_at),
            ])->all(),
            // Strings: a checkbox's value is one, and a list of ints never matches it.
            'classes' => $schedule ? $schedule->classes()->pluck('id')->map(fn ($id) => (string) $id)->all() : [],
        ];
    }

    /** A usual school day, for the very first timing. */
    private function template(): array
    {
        $slots = [['kind' => BellSlot::ASSEMBLY, 'label' => null, 'starts_at' => '07:50', 'ends_at' => '08:10']];
        $start = Carbon::createFromTime(8, 10);

        foreach (range(1, 8) as $n) {
            if ($n === 5) {
                $slots[] = ['kind' => BellSlot::BREAK, 'label' => __('Lunch'), 'starts_at' => $start->format('H:i'), 'ends_at' => $start->addMinutes(30)->format('H:i')];
            }

            $slots[] = ['kind' => BellSlot::PERIOD, 'label' => null, 'starts_at' => $start->format('H:i'), 'ends_at' => $start->addMinutes(40)->format('H:i')];
        }

        return ['name' => __('Main school'), 'days' => [1 => 8, 2 => 8, 3 => 8, 4 => 8, 5 => 8, 6 => 5, 7 => 0], 'slots' => $slots, 'classes' => []];
    }

    /** A row at the end of the day, starting when the last one ends. */
    public function addRow(string $kind): void
    {
        $kind = in_array($kind, BellSlot::KINDS, true) ? $kind : BellSlot::PERIOD;
        $last = collect($this->form['slots'])->pluck('ends_at')->filter()->sort()->last() ?? '08:00';
        $start = Carbon::createFromFormat('H:i', $last);

        $this->form['slots'][] = [
            'kind' => $kind,
            'label' => null,
            'starts_at' => $start->format('H:i'),
            'ends_at' => $start->copy()->addMinutes(self::LENGTHS[$kind])->min(Carbon::createFromTime(23, 59))->format('H:i'),
        ];
    }

    public function removeRow(int $index): void
    {
        unset($this->form['slots'][$index]);
        $this->form['slots'] = array_values($this->form['slots']);
    }

    /** Periods on a weekday, one up or down; 0 shuts the day. */
    public function stepDay(int $weekday, int $by): void
    {
        $periods = collect($this->form['slots'])->where('kind', BellSlot::PERIOD)->count();
        $this->form['days'][$weekday] = max(0, min($periods, (int) ($this->form['days'][$weekday] ?? 0) + $by));
    }

    public function save(TimetableSetupService $setup): void
    {
        if ($this->denies($this->scheduleId ? 'settings.bell-timings:edit' : 'settings.bell-timings:add')) {
            return;
        }

        $schedule = $this->scheduleId ? BellSchedule::find($this->scheduleId) : null;

        try {
            $saved = $setup->saveSchedule($this->form, $schedule);
        } catch (RuntimeException $e) {
            $this->addError('form', $e->getMessage());
            $this->toastError($e->getMessage());

            return;
        }

        $this->resetErrorBag();
        $this->scheduleId = $saved->id;
        $this->load($setup);
        $this->toast(__(':name saved.', ['name' => $saved->name]));
    }

    #[Can('settings.bell-timings:edit')]
    public function makeDefault(TimetableSetupService $setup): void
    {
        $schedule = BellSchedule::findOrFail($this->scheduleId);
        $setup->makeDefault($schedule);
        $this->load($setup);
        $this->toast(__(':name is now the school default.', ['name' => $schedule->name]));
    }

    #[Can('settings.bell-timings:delete')]
    public function delete(TimetableSetupService $setup): void
    {
        $schedule = BellSchedule::findOrFail($this->scheduleId);

        try {
            $setup->deleteSchedule($schedule);
        } catch (RuntimeException $e) {
            $this->confirmingDelete = false;
            $this->toastError($e->getMessage());

            return;
        }

        $this->confirmingDelete = false;
        $this->scheduleId = $setup->defaultSchedule()?->id;
        $this->load($setup);
        $this->toast(__(':name removed. Its classes follow the default timing now.', ['name' => $schedule->name]));
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $schedules = BellSchedule::query()->withCount('classes')->orderByDesc('is_default')->orderBy('name')->get();
        $current = $this->scheduleId ? $schedules->firstWhere('id', $this->scheduleId) : null;

        // The day as it stands on screen, numbered the way it will save.
        $rows = collect($this->form['slots'])->sortBy('starts_at')->all();
        $period = 0;
        $numbers = [];
        foreach ($rows as $i => $row) {
            $numbers[$i] = ($row['kind'] ?? '') === BellSlot::PERIOD ? ++$period : null;
        }

        $minutes = fn (array $row) => ($row['starts_at'] ?? '') && ($row['ends_at'] ?? '') && preg_match('/^\d\d:\d\d$/', $row['starts_at']) && preg_match('/^\d\d:\d\d$/', $row['ends_at'])
            ? (int) Carbon::createFromFormat('H:i', $row['starts_at'])->diffInMinutes(Carbon::createFromFormat('H:i', $row['ends_at']), false)
            : null;

        $default = $schedules->firstWhere('is_default', true);

        return view('livewire.timetable.bell-timings', [
            'schedules' => $schedules,
            'current' => $current,
            'numbers' => $numbers,
            'periodCount' => $period,
            'weekPeriods' => array_sum(array_map(fn ($d) => min((int) ($this->form['days'][$d] ?? 0), $period), range(1, 7))),
            'minutes' => $minutes,
            'kinds' => BellSlot::kinds(),
            'weekdays' => collect(range(1, 7))->mapWithKeys(fn ($d) => [$d => Carbon::now()->startOfWeek()->addDays($d - 1)->translatedFormat('l')])->all(),
            'classes' => SchoolClass::query()->where('is_active', true)->ordered()->get(),
            'followingDefault' => SchoolClass::query()->where('is_active', true)->whereNull('bell_schedule_id')->count(),
            'default' => $default,
        ]);
    }
}

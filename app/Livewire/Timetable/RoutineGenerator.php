<?php

namespace App\Livewire\Timetable;

use App\Livewire\Concerns\InteractsWithToasts;
use App\Services\TimetableGenerator;
use App\Services\TimetableService;
use App\Services\TimetableSetupService;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Component;
use RuntimeException;

/**
 * Build the routine: check the school is ready, generate a draft, read what
 * did not fit, then publish it from a date.
 *
 * The run goes a chunk at a time with the screen asking for the next one, so
 * a school of forty sections never sits on a long request, and the office
 * watches it fill up.
 */
class RoutineGenerator extends Component
{
    use InteractsWithToasts;

    public bool $running = false;

    public float $progress = 0;

    public ?string $doing = null;

    public string $effectiveFrom = '';

    public bool $confirmingDiscard = false;

    public bool $showUnplaced = false;

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);

        $session = app(SchoolContext::class)->session();
        $start = $session && $session->starts_on->isFuture() ? $session->starts_on : today();
        $this->effectiveFrom = $start->toDateString();
    }

    public function start(TimetableGenerator $generator): void
    {
        $readiness = $generator->readiness();

        if (! $readiness['ready']) {
            $this->toastError(__('Fix what is in the way first.'));

            return;
        }

        $generator->startDraft();
        $this->running = true;
        $this->progress = 0;
        $this->doing = null;
    }

    /** One chunk. The screen calls this until the run is done. */
    public function tick(TimetableGenerator $generator, TimetableService $service): void
    {
        $draft = $service->draft();

        if ($draft === null) {
            $this->running = false;

            return;
        }

        $step = $generator->step($draft);
        $this->progress = $step['progress'];
        $this->doing = $step['doing'];

        if ($step['done']) {
            $this->running = false;
            $this->toast(trans_choice(
                '{0}Nothing could be placed.|{1}Done: 1 period placed.|[2,*]Done: :count periods placed.',
                $step['placed'],
                ['count' => number_format($step['placed'])],
            ));
        }
    }

    public function publish(TimetableService $service): void
    {
        $draft = $service->draft();

        if ($draft === null) {
            return;
        }

        $this->validate(
            ['effectiveFrom' => ['required', 'date']],
            [],
            ['effectiveFrom' => 'date'],
        );

        try {
            $published = $service->publish($draft, Carbon::parse($this->effectiveFrom), auth()->id());
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toast(__('The routine runs from :date.', ['date' => $published->effective_from->format('d/m/Y')]));
    }

    public function discard(TimetableService $service): void
    {
        $draft = $service->draft();
        $this->confirmingDiscard = false;

        if ($draft === null) {
            return;
        }

        $service->discard($draft);
        $this->toast(__('Draft thrown away.'));
    }

    #[Layout('components.layouts.app')]
    public function render(TimetableGenerator $generator, TimetableService $service, TimetableSetupService $setup)
    {
        $draft = $service->draft();
        $current = $service->current();

        return view('livewire.timetable.generator', [
            'readiness' => $this->running ? ['ready' => true, 'blockers' => [], 'warnings' => [], 'sections' => 0, 'periods' => 0] : $generator->readiness(),
            'draft' => $draft,
            'current' => $current,
            'upcoming' => $service->upcoming(),
            'versions' => $service->versions(),
            'sections' => $draft ? $service->sectionSummary($draft, $setup) : collect(),
            'clashes' => $draft && ! $this->running ? $generator->clashes($draft) : null,
        ]);
    }
}

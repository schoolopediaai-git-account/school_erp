<?php

namespace App\Livewire\Timetable;

use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Services\TimetableGenerator;
use App\Services\TimetableService;
use App\Services\TimetableSetupService;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * Make the timetable: check the school is ready, make a new (draft)
 * timetable, check what did not fit, then start using it from a date.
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

    /** In the URL, so the "Draft" figure can open on what was left over. */
    #[Url(as: 'left', except: false)]
    public bool $showUnplaced = false;

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);

        $session = app(SchoolContext::class)->session();
        $start = $session && $session->starts_on->isFuture() ? $session->starts_on : today();
        $this->effectiveFrom = $start->toDateString();
    }

    #[Can('timetable.setup:edit')]
    public function start(TimetableGenerator $generator): void
    {
        $readiness = $generator->readiness();

        if (! $readiness['ready']) {
            $this->toastError(__('Fix the problems first.'));

            return;
        }

        $generator->startDraft();
        $this->running = true;
        $this->progress = 0;
        $this->doing = null;
    }

    /** One chunk. The screen calls this until the run is done. */
    #[Can('timetable.setup:edit')]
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
                '{0}No period could be set.|{1}Done: 1 period set.|[2,*]Done: :count periods set.',
                $step['placed'],
                ['count' => number_format($step['placed'])],
            ));
        }
    }

    #[Can('timetable.setup:edit')]
    public function publish(TimetableService $service): void
    {
        $draft = $service->draft();

        if ($draft === null) {
            return;
        }

        $this->validate(
            ['effectiveFrom' => ['required', 'date']],
            [],
            ['effectiveFrom' => __('start date')],
        );

        try {
            $published = $service->publish($draft, Carbon::parse($this->effectiveFrom), auth()->id());
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toast(__('The timetable starts on :date.', ['date' => $published->effective_from->format('d/m/Y')]));
    }

    #[Can('timetable.setup:edit')]
    public function discard(TimetableService $service): void
    {
        $draft = $service->draft();
        $this->confirmingDiscard = false;

        if ($draft === null) {
            return;
        }

        $service->discard($draft);
        $this->toast(__('New timetable deleted.'));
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
            'guideId' => match (true) {
                $this->running => 'timetable-generate-running',
                $draft !== null => 'timetable-generate-draft',
                default => 'timetable-generate',
            },
            'guide' => $this->guideSteps($draft !== null),
            'discardGuide' => $this->discardGuideSteps(),
        ]);
    }

    /**
     * The walk-through for the state the page is in: before a run, while
     * one runs, and with a new timetable to check. Each balloon names a real
     * thing on the page (`data-guide`); one that is not on screen - the
     * buttons without Edit, "could not fit" when everything fitted - is
     * skipped.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(bool $hasDraft): array
    {
        if ($this->running) {
            return [
                ['target' => '[data-guide="tt-running"]', 'title' => __('Making the timetable'), 'body' => __('The system is setting the periods, a few at a time. Keep this page open until it reaches 100%.')],
                ['target' => '[data-guide="tt-steps"]', 'title' => __('Three steps'), 'body' => __('You are on step 1. When it is done, you check it, then start using it.')],
                ['title' => __('What comes next'), 'body' => __('When it is done, the new timetable shows here. Nobody else sees it yet.')],
            ];
        }

        if ($hasDraft) {
            return [
                ['target' => '[data-guide="tt-draft"]', 'title' => __('Your new timetable'), 'body' => __('How many periods were set, and how many could not fit. Teachers and students do not see it yet.')],
                ['target' => '[data-guide="tt-clashes"]', 'title' => __('Clash check'), 'body' => __('Green means no teacher, room or class is booked twice. If it is red, press Make again.')],
                ['target' => '[data-guide="tt-unplaced"]', 'title' => __('Could not fit'), 'body' => __('Periods that did not fit. Press Show to see which ones and why. Fix the cause on Timetable setup, then press Make again.')],
                ['target' => '[data-guide="tt-sections"]', 'title' => __('Each class'), 'body' => __('One box for each class: periods set out of the week. Orange means it still has free periods.')],
                ['target' => '[data-guide="tt-see-routine"]', 'title' => __('Open and check'), 'body' => __('Opens the new timetable, class by class, so you can look it over.')],
                ['target' => '[data-guide="tt-generate-again"]', 'title' => __('Make again'), 'body' => __('Makes a fresh timetable in place of this one.')],
                ['target' => '[data-guide="tt-runs-from"]', 'title' => __('Start date'), 'body' => __('Pick the day the new timetable starts.')],
                ['target' => '[data-guide="tt-publish"]', 'title' => __('Start using it'), 'body' => __('From the start date, teachers and students see this timetable.')],
                ['target' => '[data-guide="tt-discard"]', 'title' => __('Delete'), 'body' => __('Deletes the new timetable after you say yes. The timetable in use now is not changed.')],
            ];
        }

        return [
            ['target' => '[data-guide="tt-steps"]', 'title' => __('Three steps'), 'body' => __('Make it, check it, start using it. The coloured box shows where you are.')],
            ['target' => '[data-guide="tt-readiness"]', 'title' => __('Ready or not'), 'body' => __('Green means you can go ahead. Red lists the problems, like a subject with no teacher. Fix them on Timetable setup first.')],
            ['target' => '[data-guide="tt-generate"]', 'title' => __('Make the timetable'), 'body' => __('Makes a new timetable. Nobody sees it until you start using it.')],
            ['target' => '[data-guide="tt-versions"]', 'title' => __('All timetables'), 'body' => __('Every timetable made so far, with its start date. Open shows one.')],
            ['target' => '[data-guide="tt-setup"]', 'title' => __('Timetable setup'), 'body' => __('Opens the page where bells, rooms, subjects and teachers are set.')],
        ];
    }

    /**
     * The "Delete this new timetable?" dialog's own walk-through.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function discardGuideSteps(): array
    {
        return [
            ['title' => __('Delete this new timetable?'), 'body' => __('The new timetable is deleted for good. The timetable in use now is not changed.')],
            ['title' => __('Delete'), 'body' => __('The red button deletes it now. You can make a new one any time.')],
            ['title' => __('Cancel'), 'body' => __('Closes this box and keeps the new timetable.')],
        ];
    }
}

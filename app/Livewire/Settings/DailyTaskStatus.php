<?php

namespace App\Livewire\Settings;

use App\Http\Controllers\QueueTickController;
use App\Models\ScheduledRun;
use App\Support\Schedule\DailyTasks;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * Settings -> Licence, "Daily tasks": when each of the server's daily tasks
 * last ran and whether it worked (docs/design/web-scheduler-plan.md §5, W1).
 *
 * Read-only. There is no cron on the live host, so a task runs on the first
 * page anybody opens after its time; this is where an admin sees that the
 * night's fee run did happen, or why it failed (the full error is in
 * laravel.log). On the Licence page's ability, settings.school - whoever looks
 * after the school's own details.
 */
class DailyTaskStatus extends Component
{
    public function mount(): void
    {
        $this->authorize('settings.school');
    }

    public function render(DailyTasks $tasks): View
    {
        $list = $tasks->all();
        $names = array_map(fn ($task) => $task->name, $list);

        // The latest run of each task, in one query.
        $latest = ScheduledRun::query()
            ->whereIn('id', ScheduledRun::query()->selectRaw('MAX(id)')->whereIn('name', $names)->groupBy('name'))
            ->get()
            ->keyBy('name');

        $rows = array_map(fn ($task) => [
            'task' => $task,
            'run' => $latest->get($task->name),
        ], $list);

        return view('livewire.settings.daily-task-status', [
            'rows' => $rows,
            // The cron link (owner, 2026-11-18): an online cron service opens it every minute.
            'tickUrl' => QueueTickController::url(),
        ]);
    }

    /**
     * The run's state as a word and a tone; the word always goes with the
     * colour.
     *
     * @return array{label: string, tone: string}
     */
    public static function state(?ScheduledRun $run): array
    {
        return match (true) {
            $run === null => ['label' => __('Not run yet'), 'tone' => 'muted'],
            $run->status === ScheduledRun::DONE => ['label' => __('Done'), 'tone' => 'success'],
            $run->status === ScheduledRun::FAILED => ['label' => __('Failed'), 'tone' => 'error'],
            $run->started_at !== null => ['label' => __('Running'), 'tone' => 'warning'],
            default => ['label' => __('Waiting'), 'tone' => 'warning'],
        };
    }
}

<?php

namespace App\Livewire\Settings;

use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\ScheduledRun;
use App\Services\ActivityLogger;
use App\Services\AutoBackupService;
use Livewire\Component;
use Throwable;

/**
 * The Auto backup card on Settings -> School details (owner, 2026-12-22):
 * switch, time and days to keep; the saved backups with Download and Delete;
 * and "Backup now", which the browser works step by step (nextStep) so no
 * request outlives the host's 30-second limit.
 *
 * Super admin only: the files hold every record of the school, password
 * hashes and salaries included. It replaced the Database backup card, which
 * downloaded the same SQL in the browser (owner, 2026-12-22).
 */
class AutoBackup extends Component
{
    use InteractsWithToasts;

    public bool $enabled = false;

    public string $time = '23:00';

    public int|string $keepDays = 7;

    /** Backup now: where it got to; null when none is running. */
    public ?array $cursor = null;

    public ?string $confirmingDelete = null;

    public function mount(AutoBackupService $backups): void
    {
        $this->onlySuperAdmin();

        $settings = $backups->settings();
        $this->enabled = $settings['enabled'];
        $this->time = $settings['time'];
        $this->keepDays = $settings['keep_days'];
    }

    public function save(AutoBackupService $backups, ActivityLogger $activity): void
    {
        $this->onlySuperAdmin();

        $this->validate([
            'time' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'keepDays' => ['required', 'integer', 'min:1', 'max:'.AutoBackupService::MAX_KEEP_DAYS],
        ], [], [
            'time' => __('Backup time'),
            'keepDays' => __('Keep backups for'),
        ]);

        $backups->saveSettings($this->enabled, $this->time, (int) $this->keepDays);
        $activity->log('database.auto-backup', $this->enabled
            ? "Auto backup on: every day at {$this->time}, kept {$this->keepDays} days"
            : 'Auto backup off');

        $this->toast($this->enabled
            ? __('Auto backup saved. It runs every day at :time.', ['time' => $this->time])
            : __('Auto backup is off.'));
    }

    public function backupNow(AutoBackupService $backups, ActivityLogger $activity): void
    {
        $this->onlySuperAdmin();

        if ($this->cursor !== null || $backups->running()) {
            $this->toastError(__('A backup is being made right now. Wait for it to finish.'));

            return;
        }

        $this->cursor = $backups->start();
        $activity->log('database.auto-backup', 'Started a backup on the server');
        $this->dispatch('auto-backup-next');
    }

    /** One step of Backup now. True while the browser should call again. */
    public function nextStep(AutoBackupService $backups, ActivityLogger $activity): bool
    {
        $this->onlySuperAdmin();

        if ($this->cursor === null) {
            return false;
        }

        try {
            $this->cursor = $backups->step($this->cursor);
        } catch (Throwable $e) {
            report($e);
            $backups->abandon($this->cursor);
            $this->cursor = null;
            $this->toastError(__('The backup stopped: :reason', ['reason' => $e->getMessage()]));

            return false;
        }

        if (! $this->cursor['done']) {
            return true;
        }

        $file = $this->cursor['file'];
        $this->cursor = null;
        $activity->log('database.auto-backup', "Saved backup {$file} on the server");
        $this->toast(__('Backup saved: :file', ['file' => $file]));

        return false;
    }

    public function askDelete(string $name, AutoBackupService $backups): void
    {
        $this->onlySuperAdmin();
        $this->confirmingDelete = $backups->exists($name) ? $name : null;
    }

    public function delete(AutoBackupService $backups, ActivityLogger $activity): void
    {
        $this->onlySuperAdmin();

        $name = $this->confirmingDelete;
        $this->confirmingDelete = null;

        if ($name === null || ! $backups->exists($name)) {
            return;
        }

        $backups->delete($name);
        $activity->log('database.auto-backup', "Deleted backup {$name} from the server");
        $this->toast(__('Backup deleted.'));
    }

    private function onlySuperAdmin(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
    }

    public function render(AutoBackupService $backups)
    {
        return view('livewire.settings.auto-backup', [
            'backups' => $backups->backups(),
            'lastRun' => ScheduledRun::query()->where('name', 'database:backup')->latest('ran_on')->first(),
            'progress' => $this->cursor === null ? null : $backups->progress($this->cursor),
        ]);
    }
}

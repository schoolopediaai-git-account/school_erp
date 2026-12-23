<?php

use App\Livewire\Settings\AutoBackup;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Services\AutoBackupService;
use App\Support\Context\SchoolContext;
use App\Support\Schedule\DailyTasks;
use App\Support\Schedule\DailyTaskStep;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 | Settings -> School details -> Auto backup (owner, 2026-12-22): every day at
 | the set time all the databases are saved as a .zip on this server, old ones
 | deleted after the days to keep; super admin alone sets it, downloads and
 | deletes the files.
 */

beforeEach(function () {
    Storage::fake('local');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    $this->super = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->principal = User::factory()->create(['role_id' => Role::where('code', 'principal')->value('id')]);
});

/** Backup now, step after step, as the browser does it. */
function backupNowToTheEnd(): string
{
    $page = Livewire::test(AutoBackup::class)->call('backupNow');
    $steps = 0;

    do {
        $page->call('nextStep');
        $more = $page->get('cursor') !== null;
        expect(++$steps)->toBeLessThan(500);
    } while ($more);

    $backups = app(AutoBackupService::class)->backups();
    expect($backups)->toHaveCount(1);

    return $backups[0]['name'];
}

/** @return array<string, string> file name => contents */
function zipContents(string $name): array
{
    $zip = new ZipArchive;
    expect($zip->open(Storage::disk('local')->path('backups/'.$name)))->toBeTrue();

    $files = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $files[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
    }
    $zip->close();

    return $files;
}

it('shows the card to super admin only', function () {
    $this->actingAs($this->super)->get(route('settings.school'))->assertOk()->assertSee('Auto backup')->assertSee('Backup now');
    $this->actingAs($this->principal)->get(route('settings.school'))->assertOk()->assertDontSee('Backup now');

    $this->actingAs($this->principal);
    Livewire::test(AutoBackup::class)->assertForbidden();
});

it('saves the switch, time and days to keep, and checks them', function () {
    $this->actingAs($this->super);

    Livewire::test(AutoBackup::class)
        ->assertSet('enabled', false)->assertSet('time', '23:00')->assertSet('keepDays', 7)
        ->set('time', '25:00')->set('keepDays', 0)->call('save')
        ->assertHasErrors(['time', 'keepDays'])
        ->set('enabled', true)->set('time', '22:30')->set('keepDays', 10)->call('save')
        ->assertHasNoErrors();

    expect(app(AutoBackupService::class)->settings())->toBe(['enabled' => true, 'time' => '22:30', 'keep_days' => 10]);
    Livewire::test(AutoBackup::class)->assertSet('enabled', true)->assertSet('time', '22:30')->assertSet('keepDays', 10);
});

it('makes a complete backup with Backup now, and lists it', function () {
    $this->actingAs($this->super);

    $name = backupNowToTheEnd();

    expect($name)->toMatch(AutoBackupService::FILE_PATTERN);
    $files = zipContents($name);
    // Tests keep every module in the one test database: one .sql.
    expect($files)->toHaveCount(1);
    $sql = array_values($files)[0];
    expect($sql)->toContain('-- School ERP database backup')
        ->toContain('CREATE TABLE `schools`')
        ->toContain('Test School')
        ->toEndWith("-- Backup complete\n");

    // No working folder is left behind.
    expect(collect(Storage::disk('local')->directories('backups'))->filter(fn ($d) => str_contains($d, '.part-')))->toBeEmpty();

    Livewire::test(AutoBackup::class)->assertSee($name)->assertSee('Download');
});

it('lets super admin alone download a backup, by its listed name only', function () {
    $this->actingAs($this->super);
    $name = backupNowToTheEnd();

    $this->get(route('settings.school.auto-backup.download', $name))->assertOk()->assertDownload($name);
    $this->get('/settings/school/auto-backups/backup-2020-01-01-000000.zip')->assertNotFound();
    $this->get('/settings/school/auto-backups/..%2Fsettings.json')->assertNotFound();

    $this->actingAs($this->principal)->get(route('settings.school.auto-backup.download', $name))->assertForbidden();
});

it('deletes a backup after asking', function () {
    $this->actingAs($this->super);
    $name = backupNowToTheEnd();

    Livewire::test(AutoBackup::class)
        ->call('askDelete', $name)->assertSet('confirmingDelete', $name)->assertSee('Delete this backup?')
        ->call('delete')->assertSet('confirmingDelete', null);

    expect(app(AutoBackupService::class)->backups())->toBe([]);
});

it('deletes backups older than the days to keep, never the newest', function () {
    $service = app(AutoBackupService::class);
    $service->saveSettings(true, '23:00', 7);
    $disk = Storage::disk('local');

    $old = 'backup-'.now()->subDays(10)->format('Y-m-d-His').'.zip';
    $older = 'backup-'.now()->subDays(20)->format('Y-m-d-His').'.zip';
    $recent = 'backup-'.now()->subDays(2)->format('Y-m-d-His').'.zip';
    foreach ([$old, $older, $recent] as $file) {
        $disk->put('backups/'.$file, 'zip');
    }

    expect($service->prune())->toBe(2)
        ->and(array_column($service->backups(), 'name'))->toBe([$recent]);

    // Only old ones left: the newest stays, whatever its age.
    $disk->delete('backups/'.$recent);
    $disk->put('backups/'.$older, 'zip');
    $disk->put('backups/'.$old, 'zip');
    expect($service->prune())->toBe(1)
        ->and(array_column($service->backups(), 'name'))->toBe([$old]);
});

it('is a daily task at its time only while switched on, and saves the backup in steps', function () {
    $service = app(AutoBackupService::class);

    expect(collect(app(DailyTasks::class)->all())->pluck('name'))->not->toContain('database:backup');

    $service->saveSettings(true, '21:15', 7);
    $task = app(DailyTasks::class)->find('database:backup');
    expect($task)->not->toBeNull()->and($task->time)->toBe('21:15');

    $cursor = null;
    $steps = 0;
    do {
        $result = ($task->run)($cursor);
        $cursor = $result instanceof DailyTaskStep ? $result->cursor : null;
        expect(++$steps)->toBeLessThan(500);
    } while ($result instanceof DailyTaskStep);

    expect($result)->toStartWith('Saved backup-')
        ->and($service->backups())->toHaveCount(1);
});

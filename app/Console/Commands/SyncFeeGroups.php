<?php

namespace App\Console\Commands;

use App\Models\AcademicSession;
use App\Services\FeeGroupService;
use App\Support\Activity\ActivityContext;
use App\Support\Context\SchoolContext;
use Illuminate\Console\Command;

/**
 * Every student who has a fee group, in line with the group as it is now
 * (owner, 2026-11-18: "fees chart ka fees head add or delete se assigned
 * student ke fees structure automatic update hona chahiye" -
 * FeeGroupService::syncAllGroups): a head of the group they lack is billed,
 * a head taken out of it comes off those who paid nothing on it.
 *
 * A change on Fee setup already reaches the group's students at once; this
 * catches up the heads changed before that, and runs every night as a check
 * (DailyTasks). Safe to run again: a second run changes nothing.
 */
class SyncFeeGroups extends Command
{
    protected $signature = 'fees:sync-groups
        {--session= : An academic session id, otherwise the school default}
        {--dry : Say what would change and change nothing}';

    protected $description = 'Bring every student with a fee group in line with the group: heads added are billed, heads taken out come off the unpaid';

    public function handle(FeeGroupService $groups, SchoolContext $context): int
    {
        $session = $this->option('session')
            ? AcademicSession::find($this->option('session'))
            : $context->session() ?? AcademicSession::where('is_current', true)->first();

        if ($session === null) {
            $this->components->error('No academic session to bring in line.');

            return self::FAILURE;
        }

        if ($session->isClosed()) {
            $this->components->info("{$session->name} is closed: no fees change.");

            return self::SUCCESS;
        }

        $context->useSession($session);
        app(ActivityContext::class)->on('fees:sync-groups');

        $dry = (bool) $this->option('dry');
        $done = $groups->syncAllGroups($session, ! $dry);

        $line = sprintf(
            '%s%d student(s) given a fee added to their group, %d fee line(s) taken off for a fee taken out of the group, %d kept because money was taken on it, in %d group(s).',
            $dry ? 'Would change: ' : '',
            $done['added'],
            $done['removed'],
            $done['kept'],
            $done['groups'],
        );

        $done['added'] + $done['removed'] === 0
            ? $this->components->info($dry ? 'Nothing would change: every student is in line with their fee group.' : 'Every student is in line with their fee group.')
            : $this->components->info($line);

        foreach (array_slice($done['refused'], 0, 20) as $refused) {
            $this->components->warn("{$refused['student']}: {$refused['reason']}");
        }

        return self::SUCCESS;
    }
}

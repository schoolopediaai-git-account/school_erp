<?php

namespace Insidedigit\ErpLicence\Console;

use Illuminate\Console\Command;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\LicenseState;

/**
 * What the licence says right now for APP_URL's web address, from the
 * installed licence file and the licence server's last saved answer - no
 * call out. Shows the install id and the host, never the
 * sealed key: that is `license:code`'s, on purpose.
 */
class LicenseStatus extends Command
{
    protected $signature = 'license:status';

    protected $description = 'Show the licence state for APP_URL’s web address from the installed, signature-checked licence file';

    public function handle(License $license): int
    {
        $license->useConsole();
        $state = $license->current();

        self::print($this, $license, $state);

        return $state->isAllowed() ? self::SUCCESS : self::FAILURE;
    }

    /** Shared with license:check and license:install. */
    public static function print(Command $command, License $license, LicenseState $state): void
    {
        $limit = $state->studentLimit;

        $command->table(['', ''], [
            ['Allowed', $state->isAllowed() ? 'yes' : 'NO'],
            ['Reason', $state->reason ?? '-'],
            ['School', $state->school ?? '-'],
            ['Host (APP_URL)', $license->host()],
            ['Install id', $license->installId()],
            ['Licence id', $state->licenceId ?? '-'],
            ['Issued', $state->issuedAt?->toIso8601String() ?? '-'],
            ['Licence server', $license->serverUrl() ?? '- (none set)'],
            ['Valid until', $state->validUntil?->toDateString() ?? '-'],
            ['Days left', $state->daysLeft() ?? '-'],
            ['Warning', $state->isWarning() ? 'yes' : 'no'],
            ['Students', $license->activeStudents().($limit === null ? ' (no limit)' : ' / '.$limit)],
            ['Modules off', implode(', ', $state->disabledModules()) ?: '-'],
            ['Last answer', $license->lastAnswerStatus() ?? '-'],
            ['Last confirmed', $license->lastVerifiedAt()?->toIso8601String() ?? '-'],
            ['Last error', $license->lastError() ?? '-'],
            ['Message', $state->message ?? '-'],
        ]);
    }
}

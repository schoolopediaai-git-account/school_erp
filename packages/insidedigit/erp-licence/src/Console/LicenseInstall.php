<?php

namespace Insidedigit\ErpLicence\Console;

use Illuminate\Console\Command;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\LicenseFileRefusal;
use Throwable;

/**
 * Install a licence file from the command line, for APP_URL's web address -
 * the same checks as the upload on /licence (License::install).
 */
class LicenseInstall extends Command
{
    protected $signature = 'license:install {path : The licence file (.lic)}';

    protected $description = 'Install a licence file for APP_URL’s web address, with the same checks as the upload on /licence';

    public function handle(License $license): int
    {
        $license->useConsole();
        $path = (string) $this->argument('path');

        if (! is_file($path) || ! is_readable($path)) {
            $this->error("No readable file at {$path}.");

            return self::FAILURE;
        }

        if (filesize($path) > License::MAX_FILE_BYTES) {
            $this->error('This file is too large to be a licence file. Use the .lic file you received from Schoolopedia.');

            return self::FAILURE;
        }

        try {
            $payload = $license->install((string) file_get_contents($path));
        } catch (LicenseFileRefusal $refusal) {
            $this->error($refusal->getMessage());

            return self::FAILURE;
        }

        $school = is_string($payload['school'] ?? null) ? $payload['school'] : 'this school';

        $this->info(sprintf(
            'Licence activated for %s until %s.',
            $school,
            date('d/m/Y', (int) strtotime((string) $payload['valid_until'])),
        ));

        // A brand-new install: the file names the school's first administrator.
        try {
            $firstAdmin = $license->bootstrapFirstAdmin($payload);
        } catch (Throwable $e) {
            report($e);
            $this->error('The licence is active, but the school’s first administrator could not be created: '.$e->getMessage().' Run this command again.');

            return self::FAILURE;
        }

        if ($firstAdmin) {
            $this->info(sprintf('First administrator created for %s. Sign in with the login details Schoolopedia sent you.', $school));
        }

        LicenseStatus::print($this, $license, $license->current());

        return self::SUCCESS;
    }
}

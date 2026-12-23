<?php

namespace App\Support\Deploy;

/**
 * Throws away the compiled Blade views once after an update (owner,
 * 2026-11-16).
 *
 * Laravel recompiles a view only when its .blade.php file is newer than the
 * compiled copy in storage/framework/views. An update package keeps the
 * files' own dates, and unzipping it on the server keeps them too - so a view
 * compiled on the server earlier that day looks newer than the file that
 * replaced it, and the old screen keeps showing (Patan, 1.27.1). The live
 * hosts are FTP-only: nobody can run `php artisan view:clear` there.
 *
 * So on each web request the app compares the `VERSION` file with the version
 * it last cleared for (storage/framework/views-version). When they differ, it
 * deletes the compiled views - Laravel makes them again on the next page
 * open - and writes the new version down. Two small file reads a request;
 * the deletion happens once per update. Nothing else is touched: no data, no
 * uploads, no licence.
 */
class FreshViewsAfterUpdate
{
    public static function check(string $versionFile, string $compiledDir, string $markerFile): bool
    {
        $version = is_file($versionFile) ? trim((string) @file_get_contents($versionFile)) : '';

        if ($version === '') {
            return false;
        }

        $seen = is_file($markerFile) ? trim((string) @file_get_contents($markerFile)) : null;

        if ($seen === $version) {
            return false;
        }

        if (is_dir($compiledDir)) {
            foreach (glob(rtrim($compiledDir, '/\\').DIRECTORY_SEPARATOR.'*.php') ?: [] as $compiled) {
                @unlink($compiled);
            }
        }

        @file_put_contents($markerFile, $version, LOCK_EX);

        return true;
    }
}

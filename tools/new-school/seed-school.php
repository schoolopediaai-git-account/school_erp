<?php

/**
 * Puts the one school and its current session into a database that has only
 * the first few migrations on it. Run by make-new-school.ps1 between the two
 * migrate passes, so every later migration that lays defaults down "for each
 * school" (grade scales, admission document rules, boards, fee heads,
 * permission grants) finds this school and fills it in.
 *
 * No login: the first administrator is made when the school uploads its
 * licence file, with the login email and password the License Admin shows on
 * the client (FirstAdminInstaller - only while there are no users).
 *
 * Usage: php tools/new-school/seed-school.php "<school name>"
 * DB_DATABASE must already point at the scratch database.
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

[$script, $schoolName] = array_pad($argv, 2, null);

if (! $schoolName) {
    fwrite(STDERR, "Usage: php seed-school.php \"<school name>\"\n");
    exit(1);
}

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (DB::table('schools')->exists() || DB::table('users')->exists()) {
    fwrite(STDERR, 'Database '.DB::getDatabaseName()." already has a school or a user - refusing.\n");
    exit(1);
}

$now = now();

$schoolId = DB::table('schools')->insertGetId([
    'name' => $schoolName,
    'board_code' => 'CBSE',
    'created_at' => $now,
    'updated_at' => $now,
]);

// Sessions run April to March.
$startYear = (int) $now->format('n') >= 4 ? (int) $now->format('Y') : (int) $now->format('Y') - 1;

DB::table('academic_sessions')->insert([
    'school_id' => $schoolId,
    'name' => $startYear.'-'.substr((string) ($startYear + 1), -2),
    'starts_on' => "{$startYear}-04-01",
    'ends_on' => ($startYear + 1).'-03-31',
    'is_current' => true,
    'created_at' => $now,
    'updated_at' => $now,
]);

echo "School #{$schoolId} \"{$schoolName}\", session {$startYear}-".($startYear + 1).", no login (the licence file makes it)\n";

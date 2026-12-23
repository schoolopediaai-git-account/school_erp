<?php

/**
 * Runs the Infix import steps (tools/infix-import/README.md).
 *
 *   php tools/infix-import/run.php --src=sophia_src --db=sophia_db [--only=10_core,20_fees] [--from=30_attendance]
 *
 * --src  the database the Infix dump was loaded into (read only, plus zz_map_* tables)
 * --db   the target, built by make-target-db.ps1; never the dev database from .env
 *
 * Steps are tools/infix-import/steps/NN_name.php, run in name order. Each
 * returns function (Tools\InfixImport\Importer $im): void and empties the
 * tables it fills first, so any step can be run again on its own.
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tools\InfixImport\Importer;

$options = getopt('', ['src:', 'db:', 'only:', 'from:']);
$src = $options['src'] ?? null;
$db = $options['db'] ?? null;

if (! $src || ! $db || ! preg_match('/^[a-z0-9_]+$/', $src.$db)) {
    fwrite(STDERR, "Usage: php tools/infix-import/run.php --src=<infix dump db> --db=<target db> [--only=a,b] [--from=step]\n");
    exit(1);
}

$root = dirname(__DIR__, 2);
$dotenv = @file_get_contents($root.'/.env') ?: '';

if (preg_match('/^DB_DATABASE=(.*)$/m', $dotenv, $m) && trim($m[1], " \"\r") === $db) {
    fwrite(STDERR, "--db={$db} is the dev database in .env - refusing.\n");
    exit(1);
}

// Process variables win over .env, so the app talks to the target databases.
foreach ([
    'DB_DATABASE' => $db,
    'CHAT_DB_DATABASE' => "{$db}_chat",
    'SMARTCLASS_DB_DATABASE' => "{$db}_smartclass",
    'GALLERY_DB_DATABASE' => "{$db}_gallery",
    'QUEUE_CONNECTION' => 'sync',
] as $key => $value) {
    putenv("{$key}={$value}");
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
}

require $root.'/vendor/autoload.php';
require __DIR__.'/lib/Importer.php';

$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (DB::connection()->getDatabaseName() !== $db) {
    fwrite(STDERR, 'Connected to '.DB::connection()->getDatabaseName()." instead of {$db} - stopping.\n");
    exit(1);
}

if (! DB::selectOne('SELECT 1 AS ok FROM information_schema.schemata WHERE schema_name = ?', [$src])) {
    fwrite(STDERR, "Source database {$src} not found.\n");
    exit(1);
}

$schoolId = (int) DB::table('schools')->value('id');

if ($schoolId === 0) {
    fwrite(STDERR, "{$db} has no school row - build it with make-target-db.ps1 first.\n");
    exit(1);
}

DB::statement('SET FOREIGN_KEY_CHECKS = 0');
DB::statement('SET SESSION sql_mode = REPLACE(@@sql_mode, "STRICT_TRANS_TABLES", "")');
DB::disableQueryLog();
ini_set('memory_limit', '2G');

$im = new Importer($src, $db, $schoolId, function (string $line) {
    echo '['.date('H:i:s').'] '.$line.PHP_EOL;
});

$steps = glob(__DIR__.'/steps/*.php');
sort($steps);

$only = isset($options['only']) ? explode(',', $options['only']) : null;
$from = $options['from'] ?? null;
$started = $from === null;

foreach ($steps as $file) {
    $name = basename($file, '.php');

    if ($from !== null && $name === $from) {
        $started = true;
    }

    if (! $started || ($only !== null && ! in_array($name, $only, true))) {
        continue;
    }

    $im->log("== {$name}");
    $t = microtime(true);
    $step = require $file;
    $step($im);
    $im->log(sprintf('== %s done in %.1fs', $name, microtime(true) - $t));
}

DB::statement('SET FOREIGN_KEY_CHECKS = 1');
$im->log('All done.');

<?php

namespace App\Console\Commands;

use App\Support\Demo\DemoRecorder;
use App\Support\Demo\DemoSqlWriter;
use Database\Seeders\Demo\DemoStoreSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Puts the dummy store data in this database (Database\Seeders\Demo\
 * DemoStoreSeeder) and, with --sql, writes the same rows out as SQL for the
 * live site plus the SQL that takes them out again (DemoSqlWriter;
 * docs/guides/demo-store-data.md).
 *
 *   php artisan demo:store          seed only
 *   php artisan demo:store --sql    seed, then write both SQL files
 */
class DemoStoreData extends Command
{
    protected $signature = 'demo:store
        {--sql : Also write the upload and removal SQL files}
        {--upload=database/updates/demo-store-data-2026-12-13.sql : Where the upload SQL goes}
        {--remove=database/updates/demo-store-data-remove-2026-12-13.sql : Where the removal SQL goes}';

    protected $description = 'Add the DEMO store data (and optionally write it out as SQL for the live site)';

    public function handle(): int
    {
        $this->line('Database: '.DB::connection()->getDatabaseName());

        $recorder = new DemoRecorder;
        app()->instance(DemoRecorder::class, $recorder);

        if ($this->option('sql')) {
            $recorder->start();
        }

        $seeder = new DemoStoreSeeder;
        $seeder->setCommand($this);
        $seeder->setContainer(app());
        $seeder->__invoke();

        $recorder->stop();

        if (! $seeder->ran) {
            return self::SUCCESS;
        }

        if ($this->option('sql')) {
            $writer = app(DemoSqlWriter::class);
            $summary = $writer->write($recorder, $seeder->actorIds, base_path((string) $this->option('upload')), base_path((string) $this->option('remove')));

            $this->line('');
            $this->line('Rows written out, by table:');
            foreach ($summary as $table => $count) {
                $this->line(sprintf('  %-28s %d', $table, $count));
            }
            $this->info('Upload SQL:  '.$this->option('upload'));
            $this->info('Removal SQL: '.$this->option('remove'));
        }

        return self::SUCCESS;
    }
}

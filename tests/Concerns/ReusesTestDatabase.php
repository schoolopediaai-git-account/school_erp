<?php

namespace Tests\Concerns;

use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * RefreshDatabase, but the test database is kept between runs (owner,
 * 2026-10-15: one test database, school_erp_test, named in .env as
 * DB_TEST_DATABASE).
 *
 * Laravel drops every table and replays all ~280 migrations at the start of
 * each run (migrate:fresh). Here the first test of a run only applies the
 * migrations the test database does not have yet, so a new migration reaches
 * it on the next run and nothing is rebuilt otherwise. Each test still runs
 * inside a transaction that is rolled back, so its rows never stay behind.
 *
 * A test whose DDL commits that transaction (ActivityLogTest drops a table,
 * TallyGroupsTest runs the live update SQL) makes Laravel ask for the
 * database again before the next test; that one call still rebuilds it
 * (migrate:fresh), because its committed rows and dropped tables would
 * otherwise stay.
 *
 * TEST_DB_FRESH=1 rebuilds it at the start too, e.g. after a run stopped
 * half way through such a test.
 */
trait ReusesTestDatabase
{
    use RefreshDatabase;

    protected function migrateDatabases()
    {
        $fresh = TestDatabaseState::$ready || filter_var(env('TEST_DB_FRESH', false), FILTER_VALIDATE_BOOL);
        TestDatabaseState::$ready = true;

        if ($fresh) {
            $this->artisan('migrate:fresh', $this->migrateFreshUsing());

            return;
        }

        $this->artisan('migrate', ['--force' => true]);
    }

    /**
     * Staff chat's `chat` connection, Smart class's `smartclass` one and
     * Gallery's `gallery` one point at this same test database
     * (config/database.php), but each is a
     * connection of its own - so each gets its own transaction, rolled back
     * with the main one, or rows a test wrote there would stay behind.
     *
     * @return list<string|null>
     */
    protected function connectionsToTransact()
    {
        return [null, 'chat', 'smartclass', 'gallery'];
    }
}

<?php

namespace Tests\Concerns;

/**
 * Process-wide flag for ReusesTestDatabase. A static property declared in a
 * trait belongs to each class using it, i.e. to every Pest test file, so the
 * flag lives here to be shared by the whole run.
 */
final class TestDatabaseState
{
    /** Whether this PHP process has set the test database up once already. */
    public static bool $ready = false;
}

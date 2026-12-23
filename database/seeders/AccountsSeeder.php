<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;

/**
 * The demo school's chart of accounts (M10-14), with a named demo bank
 * account. The same command a real install can run.
 */
class AccountsSeeder extends Seeder
{
    public function run(): void
    {
        Artisan::call('accounts:install', ['--demo' => true]);
    }
}

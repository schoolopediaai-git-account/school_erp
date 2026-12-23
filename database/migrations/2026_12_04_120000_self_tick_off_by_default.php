<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Background work" (Settings -> School details) is off by default (owner,
 * 2026-12-04): on a local `php artisan serve`, which answers one request at a
 * time, the ERP's own cron kept the server busy with daily tasks and every
 * page waited 20 seconds and more. Off, an import still keeps itself going
 * until it ends (App\Support\Queue\SelfTick) - nothing to start or stop by
 * hand. Every school is switched off once; a school may turn it on again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('schools', 'self_tick')) {
            return;
        }

        DB::statement('ALTER TABLE `schools` MODIFY `self_tick` TINYINT(1) NOT NULL DEFAULT 0');
        DB::table('schools')->update(['self_tick' => false]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('schools', 'self_tick')) {
            DB::statement('ALTER TABLE `schools` MODIFY `self_tick` TINYINT(1) NOT NULL DEFAULT 1');
        }
    }
};

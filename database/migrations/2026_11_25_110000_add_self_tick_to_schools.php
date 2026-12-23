<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The ERP's own cron, on or off from one place - Settings -> School details
 * (owner, 2026-11-25: "school setup main ek jagaha se on/off ka rakhna").
 * On: the site opens its own cron link while there is queued work
 * (App\Support\Queue\SelfTick), so a big import goes on with every browser
 * closed. Off: only the import page and an outside cron service move it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('schools', 'self_tick')) {
            return;
        }

        Schema::table('schools', function (Blueprint $table) {
            $table->boolean('self_tick')->default(true)->after('cashier_scope');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('schools', 'self_tick')) {
            Schema::table('schools', function (Blueprint $table) {
                $table->dropColumn('self_tick');
            });
        }
    }
};

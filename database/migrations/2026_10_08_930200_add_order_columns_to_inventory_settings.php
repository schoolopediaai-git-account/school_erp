<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Orders to shops (M19-09) in inventory settings:
 *
 *   order_prefix          the number of an order: ORD/2026-27/0001
 *   order_approval_limit  an order worth more than this waits to be passed
 *                         by someone with inventory.approve (default 10,000)
 *
 * Resumable: each column only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('inventory_settings', 'order_prefix')) {
            Schema::table('inventory_settings', fn (Blueprint $table) => $table->string('order_prefix', 10)->default('ORD')->after('handover_prefix'));
        }

        if (! Schema::hasColumn('inventory_settings', 'order_approval_limit')) {
            Schema::table('inventory_settings', fn (Blueprint $table) => $table->decimal('order_approval_limit', 12, 2)->default(10000)->after('writeoff_approval_limit'));
        }
    }

    public function down(): void
    {
        Schema::table('inventory_settings', fn (Blueprint $table) => $table->dropColumn(['order_prefix', 'order_approval_limit']));
    }
};

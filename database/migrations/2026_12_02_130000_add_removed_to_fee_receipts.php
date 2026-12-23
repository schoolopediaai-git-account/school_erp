<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deleting a fee entry (owner, 2026-12-02): the receipt is cancelled and then
 * kept out of sight - the row, its number and who deleted it stay.
 *
 * An admin or principal role already edited on Settings -> Permissions does
 * not follow the defaults, so it is given "Delete a fee entry" here.
 */
return new class extends Migration
{
    private const ABILITY = 'fees.entry.delete';

    public function up(): void
    {
        if (! Schema::hasColumn('fee_receipts', 'removed_at')) {
            Schema::table('fee_receipts', function (Blueprint $table) {
                $table->timestamp('removed_at')->nullable();
                $table->unsignedBigInteger('removed_by')->nullable();
                $table->string('remove_reason', 200)->nullable();
                $table->index('removed_at', 'idx_fee_receipts_removed');
            });
        }

        $roles = DB::table('roles')->whereNull('deleted_at')->whereNotNull('abilities_configured_at')
            ->whereIn('code', ['admin', 'principal'])->pluck('id');

        foreach ($roles as $roleId) {
            DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => self::ABILITY, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', self::ABILITY)->delete();
        DB::table('user_abilities')->where('ability', self::ABILITY)->delete();

        Schema::table('fee_receipts', function (Blueprint $table) {
            $table->dropIndex('idx_fee_receipts_removed');
            $table->dropColumn(['removed_at', 'removed_by', 'remove_reason']);
        });
    }
};

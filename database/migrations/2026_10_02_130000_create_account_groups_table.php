<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The chart of accounts' tree (M10-02). Five fixed roots - asset, liability,
 * income, expense, fund - and groups under them. Every group carries its
 * root's nature, so a report never has to walk the tree to know which side a
 * ledger belongs on.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('account_groups')) {
            Schema::create('account_groups', function (Blueprint $table) {
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('parent_id')->nullable()->constrained('account_groups');
                $table->string('name', 80);
                // asset · liability · income · expense · fund
                $table->string('nature', 10);
                // The installer's own name for a group it made ('fee_income').
                // Null for groups the school adds.
                $table->string('system_key', 60)->nullable();
                $table->boolean('is_system')->default(false);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->unsignedTinyInteger('alive')->nullable()->default(1);
                $table->softDeletes();
                $table->timestamps();

                $table->unique(['school_id', 'system_key'], 'uq_account_group_key');
                $table->unique(['school_id', 'name', 'alive'], 'uq_account_group_name_alive');
            });
        }

        $hasCheck = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'account_groups')
            ->where('CONSTRAINT_NAME', 'chk_account_group_nature')
            ->exists();

        if (! $hasCheck) {
            DB::statement("ALTER TABLE account_groups ADD CONSTRAINT chk_account_group_nature CHECK (nature IN ('asset', 'liability', 'income', 'expense', 'fund'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('account_groups');
    }
};

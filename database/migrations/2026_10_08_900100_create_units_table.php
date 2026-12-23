<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Units an item is counted in, and how they relate (inventory-module.md §4):
 * "pcs" is a base unit; "Box" is 10 of "pcs" (base_unit_id -> pcs,
 * factor 10). One level only - a box of boxes is not a thing a school store
 * counts. Stock is always kept in the item's own (base) unit; a line typed in
 * boxes is turned into pieces before it moves stock.
 *
 * `allows_fraction`: kg and litre take 1.5; pcs does not.
 *
 * Resumable: the table is created only if missing, each CHECK only if absent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('units')) {
            Schema::create('units', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                // "Pieces", "Box of 10"
                $table->string('name', 60);
                // What a line shows after the figure: "pcs", "box".
                $table->string('code', 12);
                $table->foreignId('base_unit_id')->nullable()->constrained('units')->restrictOnDelete();
                // How many base units one of this is. 1 for a base unit.
                $table->decimal('factor', 12, 3)->default(1);
                $table->boolean('allows_fraction')->default(false);
                $table->boolean('is_active')->default(true);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->unsignedTinyInteger('alive')->nullable()->default(1);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();

                $table->unique(['school_id', 'code', 'alive'], 'uq_units_code_alive');
            });
        }

        $this->check('chk_units_factor', 'factor > 0 AND (base_unit_id IS NOT NULL OR factor = 1)');
    }

    public function down(): void
    {
        Schema::dropIfExists('units');
    }

    private function check(string $name, string $rule): void
    {
        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'units')
            ->where('CONSTRAINT_NAME', $name)
            ->exists();

        if (! $exists) {
            DB::statement("ALTER TABLE units ADD CONSTRAINT {$name} CHECK ({$rule})");
        }
    }
};

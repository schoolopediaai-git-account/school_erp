<?php

use App\Support\Lookups\NationalCatalogue;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One table for every controlled vocabulary (ADR-017).
 *
 * Religion, category, mother tongue, blood group, nationality, gender and
 * relationship were seven ad-hoc string columns with their allowed values
 * written into a FormRequest. A school that wants to add "Odia" should not need
 * a deployment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lookups', function (Blueprint $table) {
            $table->id();

            // NULL = the national catalogue every school gets. Set = this
            // school's own addition.
            $table->foreignId('school_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('type', 40);
            $table->string('code', 20);
            $table->string('name', 120);
            $table->unsignedSmallInteger('sort_order')->default(0);

            // Retired, never deleted. A student admitted under a value that the
            // school later stops offering still resolves.
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['type', 'is_active', 'sort_order'], 'idx_lookups_type_active');
        });

        // MySQL has no NULLS NOT DISTINCT, so two national rows could both sit
        // on (NULL, 'religion', 'HIN') and slip past a plain unique index. The
        // generated column gives NULL a value the index can actually compare.
        DB::statement('ALTER TABLE lookups ADD COLUMN school_scope BIGINT UNSIGNED AS (COALESCE(school_id, 0)) STORED');
        DB::statement('ALTER TABLE lookups ADD UNIQUE KEY uq_lookup (school_scope, type, code)');

        // The national tier is installed here, not by a seeder: production runs
        // migrations and skips seeders, and a school with no categories cannot
        // admit anybody.
        $now = now();

        DB::table('lookups')->insert(array_map(
            fn (array $row) => $row + ['school_id' => null, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            NationalCatalogue::rows(),
        ));
    }

    public function down(): void
    {
        Schema::dropIfExists('lookups');
    }
};

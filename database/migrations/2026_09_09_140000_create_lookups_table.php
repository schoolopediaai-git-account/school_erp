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

            // 0 = the national catalogue every school gets. Anything else is
            // that school's own addition.
            //
            // 0 rather than NULL, and no foreign key. Two reasons, and they are
            // the same reason: NULL cannot be made unique (see the index below),
            // and the generated column that used to solve that could not carry
            // a foreign key on older MariaDB - "#138 Cannot add foreign key on
            // the base column of stored column", which is what a school's
            // hosting actually runs. Scope is enforced in the application
            // anyway (ADR-012); the database was never the guard here.
            $table->unsignedBigInteger('school_id')->default(0);
            $table->string('type', 40);
            $table->string('code', 20);
            $table->string('name', 120);
            $table->unsignedSmallInteger('sort_order')->default(0);

            // Retired, never deleted. A student admitted under a value that the
            // school later stops offering still resolves.
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['type', 'is_active', 'sort_order'], 'idx_lookups_type_active');

            // MySQL has no NULLS NOT DISTINCT: two national rows could both
            // sit on (NULL, 'religion', 'HIN') and slip past a unique index.
            // With 0 standing for "national" the plain index does the job, and
            // the schema carries no generated column for a server to object to.
            $table->unique(['school_id', 'type', 'code'], 'uq_lookup');
        });

        // The national tier is installed here, not by a seeder: production runs
        // migrations and skips seeders, and a school with no categories cannot
        // admit anybody.
        $now = now();

        DB::table('lookups')->insert(array_map(
            fn (array $row) => $row + ['school_id' => 0, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            NationalCatalogue::rows(),
        ));
    }

    public function down(): void
    {
        Schema::dropIfExists('lookups');
    }
};

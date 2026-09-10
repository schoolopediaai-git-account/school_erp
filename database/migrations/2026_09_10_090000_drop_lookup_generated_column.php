<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Take the generated column back out of `lookups`.
 *
 * `school_scope BIGINT UNSIGNED AS (COALESCE(school_id, 0)) STORED` existed to
 * give the national rows a value a unique index could compare, because MySQL
 * has no NULLS NOT DISTINCT. It worked here and it does not travel: restoring a
 * dump onto an older MariaDB fails with
 *
 *     #138 - Cannot add foreign key on the base column of stored column
 *
 * because a dump writes the generated column inside CREATE TABLE and then adds
 * the foreign keys afterwards, which that version refuses. MariaDB 10.11 allows
 * it; the school's hosting runs something older, and the hosting is the thing
 * that has to work.
 *
 * So `school_id` becomes a plain column where **0 means national**, the unique
 * index goes on it directly, and the foreign key to `schools` goes away. The
 * key was never what enforced scope - that is the global scope and the scoping
 * suite (ADR-012) - and 0 cannot reference a school row anyway.
 *
 * Idempotent: a database created after this change has no `school_scope`, and
 * this migration does nothing to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('lookups', 'school_scope')) {
            return;
        }

        // The index leans on the generated column, so it goes first.
        DB::statement('ALTER TABLE lookups DROP INDEX uq_lookup');
        DB::statement('ALTER TABLE lookups DROP COLUMN school_scope');

        Schema::table('lookups', function (Blueprint $table) {
            $table->dropForeign(['school_id']);
        });

        // National rows carried NULL; they carry 0 now.
        DB::table('lookups')->whereNull('school_id')->update(['school_id' => 0]);

        DB::statement('ALTER TABLE lookups MODIFY school_id BIGINT UNSIGNED NOT NULL DEFAULT 0');

        Schema::table('lookups', function (Blueprint $table) {
            $table->unique(['school_id', 'type', 'code'], 'uq_lookup');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('lookups', 'school_scope')) {
            return;
        }

        Schema::table('lookups', function (Blueprint $table) {
            $table->dropUnique('uq_lookup');
        });

        DB::statement('ALTER TABLE lookups MODIFY school_id BIGINT UNSIGNED NULL');
        DB::table('lookups')->where('school_id', 0)->update(['school_id' => null]);

        Schema::table('lookups', function (Blueprint $table) {
            $table->foreign('school_id')->references('id')->on('schools')->cascadeOnDelete();
        });

        DB::statement('ALTER TABLE lookups ADD COLUMN school_scope BIGINT UNSIGNED AS (COALESCE(school_id, 0)) STORED');
        DB::statement('ALTER TABLE lookups ADD UNIQUE KEY uq_lookup (school_scope, type, code)');
    }
};

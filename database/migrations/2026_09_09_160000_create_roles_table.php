<?php

use App\Support\Roles\RoleCatalogue;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who someone is in the school, in one table (ADR-004).
 *
 * Deliberately not a `lookups` row: a role is not vocabulary. Code branches on
 * it - what the nav shows, what a policy allows, whose dashboard you land on -
 * and a value added from Settings that the code has never heard of would be a
 * user who can do nothing, silently. Same reasoning that keeps
 * `students.status` out of `lookups` (ADR-017).
 *
 * Staff roles, plus the two that are not staff at all: a student and a parent
 * sign in to the same application, so they are roles in the same table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 80);

            // Which population this role belongs to. The staff form only ever
            // offers `staff` roles; a parent cannot be given "Principal".
            $table->string('scope', 20)->default('staff');
            $table->string('description', 200)->nullable();

            // System roles ship with the app and cannot be deleted - removing
            // "Super admin" would lock everybody out of their own school.
            $table->boolean('is_system')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['scope', 'sort_order'], 'idx_roles_scope_order');
        });

        $now = now();

        DB::table('roles')->insert(array_map(
            fn (array $row) => $row + ['created_at' => $now, 'updated_at' => $now],
            RoleCatalogue::rows(),
        ));

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('role_id')->nullable()->after('email')->constrained('roles')->nullOnDelete();
        });

        // The account that set this school up runs it. Somebody has to be able
        // to hand out the other roles, and on a fresh install there is nobody
        // else to do it.
        $superAdmin = DB::table('roles')->where('code', 'super_admin')->value('id');

        DB::table('users')->orderBy('id')->limit(1)->update(['role_id' => $superAdmin]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['role_id']);
            $table->dropColumn('role_id');
        });

        Schema::dropIfExists('roles');
    }
};

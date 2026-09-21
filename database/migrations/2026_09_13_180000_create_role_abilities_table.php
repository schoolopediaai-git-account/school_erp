<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which pages and actions each role may use, as the school decides it
 * (Settings → Permissions, M01-09).
 *
 * **Nothing is copied in.** A role the school has never edited has no rows
 * here and follows the defaults the application ships with
 * (Support\Access\Abilities). Rows appear the first time somebody changes that
 * role, and from then on they are the whole answer for it - including the
 * answer "nothing", which is why `abilities_configured_at` exists: an empty
 * set of rows has to mean "unticked everything", not "never touched".
 *
 * That split is deliberate. A school that never opens the screen keeps getting
 * the defaults as they improve; a school that has made its own decisions
 * keeps them, untouched by the next release.
 *
 * Super admin never has rows. It always has everything, so an installation
 * can never be locked out of itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->timestamp('abilities_configured_at')->nullable()->after('sort_order');
        });

        Schema::create('role_abilities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            // The same name the sidebar entry, the route and the API token carry.
            $table->string('ability', 80);
            $table->timestamps();

            $table->unique(['role_id', 'ability'], 'uq_role_ability');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('role_abilities');

        Schema::table('roles', function (Blueprint $table) {
            $table->dropColumn('abilities_configured_at');
        });
    }
};

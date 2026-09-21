<?php

use App\Models\Subject;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Three things a subject could not say before.
 *
 * `source` - whether the board prescribes it or the school added it on its own
 * (Moral Science, GK, Abacus, Robotics: most private schools teach several).
 * A code column, not a lookup: later work branches on it - board registration
 * and board subject codes only ever apply to BOARD subjects (ADR-017).
 *
 * `modules` - which parts of the app the subject shows up in: the timetable,
 * the exam register, the report card, the library. A JSON list of codes from
 * Subject::MODULES, so a module that ships later adds a code, not a column.
 *
 * Pass marks become optional. NULL now means "this subject has no pass mark
 * of its own" - which 0 used to fake, and printed as "0% to pass". The
 * class_subject override columns were already nullable and keep their meaning:
 * blank there is "use the subject's number".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subjects', function (Blueprint $table) {
            $table->string('source', 10)->default('BOARD')->after('code');
            $table->json('modules')->nullable()->after('is_active');

            $table->unsignedSmallInteger('theory_pass')->nullable()->default(null)->change();
            $table->unsignedSmallInteger('practical_pass')->nullable()->default(null)->change();
            $table->unsignedSmallInteger('internal_pass')->nullable()->default(null)->change();
        });

        // A component the subject does not have has no pass mark either.
        foreach (Subject::COMPONENTS as $component) {
            DB::table('subjects')->where("{$component}_max", 0)->update(["{$component}_pass" => null]);
        }

        // Everything that exists today came from the board-shaped seed or was
        // typed in as one, so it shows everywhere it would have shown anyway.
        DB::table('subjects')->update(['modules' => json_encode(Subject::defaultModules('BOARD'))]);
    }

    public function down(): void
    {
        foreach (Subject::COMPONENTS as $component) {
            DB::table('subjects')->whereNull("{$component}_pass")->update(["{$component}_pass" => 0]);
        }

        Schema::table('subjects', function (Blueprint $table) {
            $table->unsignedSmallInteger('theory_pass')->nullable(false)->default(0)->change();
            $table->unsignedSmallInteger('practical_pass')->nullable(false)->default(0)->change();
            $table->unsignedSmallInteger('internal_pass')->nullable(false)->default(0)->change();

            $table->dropColumn(['source', 'modules']);
        });
    }
};

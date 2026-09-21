<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Board profiles (M01-05, ADR-019): a board's rules as data, dated.
 *
 * The board itself is already a row of the board list (lookups, type
 * `board`) that School details points at. What this adds is what that board
 * means for results, in versions that take effect from a day - because a
 * circular changes the scheme from a date, and a result made before it must
 * print the same for ever (ADR-011):
 *
 *   - `board_profile_versions`  one board's rules from `effective_from`:
 *                               best-of-N and the subjects always counted,
 *                               the compartment and attendance defaults for
 *                               a new result, the report card design. Locked
 *                               once a result has been made on it.
 *   - `school_classes.board_id` a class that follows another board than the
 *                               school - a school-own scheme for the primary
 *                               classes, say. Empty: the school's board.
 *   - `results.board_profile_version_id`  the version a result was made on,
 *                               so it can be read back and never re-decided.
 *
 * No code says "CBSE": the engine reads the rules, whatever board they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('board_profile_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('board_id')->constrained('lookups')->restrictOnDelete();
            $table->date('effective_from');
            // The circular or decision these rules follow (ADR-015).
            $table->string('reference', 200)->nullable();
            // BoardRules::normalise keeps it to rules the engine knows.
            $table->json('rules');
            $table->timestamp('locked_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['school_id', 'board_id', 'effective_from'], 'uq_board_profile_version');
        });

        Schema::table('school_classes', function (Blueprint $table) {
            $table->foreignId('board_id')->nullable()->after('sequence')->constrained('lookups')->nullOnDelete();
        });

        Schema::table('results', function (Blueprint $table) {
            $table->foreignId('board_profile_version_id')->nullable()->after('result_setup_id')
                ->constrained('board_profile_versions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('results', function (Blueprint $table) {
            $table->dropConstrainedForeignId('board_profile_version_id');
        });

        Schema::table('school_classes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('board_id');
        });

        Schema::dropIfExists('board_profile_versions');
    }
};

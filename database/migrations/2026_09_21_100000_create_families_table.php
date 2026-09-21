<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Siblings. Two children of the same parents are one family: admitting the
 * second one links it to the first instead of typing the parents and the
 * address again, and each child's record lists the other.
 *
 * The family is only the link. Parents stay on each child's own guardian rows,
 * as before - the form copies them across when the link is made - so nothing
 * that reads `guardians` had to change.
 *
 * Resumable: each step checks before it acts, so a run that stopped half way
 * can simply be run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('families')) {
            Schema::create('families', function (Blueprint $table) {
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('students', 'family_id')) {
            Schema::table('students', function (Blueprint $table) {
                $table->foreignId('family_id')->nullable()->after('school_id')
                    ->constrained('families')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('students', 'family_id')) {
            Schema::table('students', function (Blueprint $table) {
                $table->dropConstrainedForeignId('family_id');
            });
        }

        Schema::dropIfExists('families');
    }
};

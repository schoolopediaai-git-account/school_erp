<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Parents are kept once per family, not once per child.
 *
 * Three children of Subodh and Ranu Das were six guardian rows - the same two
 * people copied onto every child - so a new mobile number typed on one child
 * left the other two with the old one. A guardian now belongs to the family
 * (the Parent ID), and every child of it reads the same rows.
 *
 * Where a family had several copies of one parent, the copy on the child
 * admitted last is kept: it is the one typed or checked most recently.
 * `student_id` stays, as the child the parent was first recorded through, but
 * nothing reads a guardian by it any more.
 *
 * Resumable: every step checks before it acts.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('guardians', 'family_id')) {
            Schema::table('guardians', function (Blueprint $table) {
                $table->foreignId('family_id')->nullable()->after('school_id')
                    ->constrained('families')->cascadeOnDelete();
                $table->index(['family_id', 'relationship_id'], 'idx_guardians_family_relationship');
            });
        }

        // A parent outlives the child they were first recorded through: a
        // brother or sister still has them.
        $rule = DB::table('information_schema.REFERENTIAL_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'guardians')
            ->where('CONSTRAINT_NAME', 'guardians_student_id_foreign')
            ->value('DELETE_RULE');

        if ($rule !== 'SET NULL') {
            if ($rule !== null) {
                Schema::table('guardians', fn (Blueprint $table) => $table->dropForeign(['student_id']));
            }

            Schema::table('guardians', function (Blueprint $table) {
                $table->unsignedBigInteger('student_id')->nullable()->change();
                $table->foreign('student_id')->references('id')->on('students')->nullOnDelete();
            });
        }

        // Each guardian row to its child's family.
        DB::table('guardians')->whereNull('family_id')->whereNotNull('student_id')->orderBy('id')
            ->each(function ($guardian) {
                $familyId = DB::table('students')->where('id', $guardian->student_id)->value('family_id');

                if ($familyId) {
                    DB::table('guardians')->where('id', $guardian->id)->update(['family_id' => $familyId]);
                }
            });

        // One of each parent per family: the latest child's copy.
        $groups = DB::table('guardians')->whereNotNull('family_id')
            ->select('family_id', 'relationship_id')
            ->groupBy('family_id', 'relationship_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($groups as $group) {
            $keep = DB::table('guardians')
                ->where(['family_id' => $group->family_id, 'relationship_id' => $group->relationship_id])
                ->orderByDesc('student_id')->orderByDesc('id')
                ->value('id');

            DB::table('guardians')
                ->where(['family_id' => $group->family_id, 'relationship_id' => $group->relationship_id])
                ->where('id', '!=', $keep)
                ->delete();
        }
    }

    public function down(): void
    {
        // The copies removed cannot be told apart again; restore from a backup.
    }
};

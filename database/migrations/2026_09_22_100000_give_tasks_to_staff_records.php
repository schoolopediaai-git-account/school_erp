<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A task is handed to a member of staff, not to a login.
 *
 * Until now "Give to" listed user accounts, so a teacher on the staff
 * directory who had no login yet could not be given anything - and staff
 * logins arrive with M15, so that was nearly everybody. staff_id is now who
 * the task is for; user_id is still whose list it sits on, filled from
 * staff.user_id and kept in step by Staff when a login is linked later. Until
 * then user_id is null: the person who gave it can follow and take it back,
 * and it is waiting on the teacher's list the day they first sign in.
 *
 * Written to be re-run: every step checks whether it already happened.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('todos', 'staff_id')) {
            Schema::table('todos', function (Blueprint $table) {
                // nullOnDelete: a staff row is soft-deleted in practice; a hard
                // delete leaves the task on whichever list holds it.
                $table->foreignId('staff_id')->nullable()->after('user_id')
                    ->constrained('staff')->nullOnDelete();
            });
        }

        Schema::table('todos', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->change();
        });

        // Tasks already handed out were handed to a login; name the staff
        // record behind it where there is one.
        DB::table('todos')
            ->join('staff', 'staff.user_id', '=', 'todos.user_id')
            ->whereNotNull('todos.assigned_by')
            ->whereNull('todos.staff_id')
            ->update(['todos.staff_id' => DB::raw('staff.id')]);
    }

    public function down(): void
    {
        // A task given to somebody with no login has no list to go back to.
        DB::table('todos')->whereNull('user_id')->delete();

        Schema::table('todos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('staff_id');
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
        });
    }
};

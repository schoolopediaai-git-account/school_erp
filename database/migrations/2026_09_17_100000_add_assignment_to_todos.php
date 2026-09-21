<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tasks the principal or the admin hands to a member of staff.
 *
 * An assigned task is still a row on the assignee's own list - user_id stays
 * the person who does it - so the dashboard, the list and the "only through
 * your own relation" rule all keep working unchanged. assigned_by is who
 * handed it over; null means the person wrote it for themselves.
 *
 * Status is a word, not only completed_at, because "I have started" is news
 * the person who asked wants to see. completed_at stays the source of truth
 * for done and is kept in step by TaskService.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('todos', function (Blueprint $table) {
            // nullOnDelete: when the principal's account goes, the teacher's
            // task stays on their list, it just no longer says who asked.
            $table->foreignId('assigned_by')->nullable()->after('user_id')
                ->constrained('users')->nullOnDelete();

            // pending | in_progress | done
            $table->string('status', 16)->default('pending')->after('due_at');

            // The assignee's word on it: "done, report is on your desk".
            $table->string('status_note', 255)->nullable()->after('status');
            $table->timestamp('status_changed_at')->nullable()->after('status_note');

            // "What have I handed out, and where is it" - the assigner's list.
            $table->index(['assigned_by', 'completed_at'], 'idx_todos_assigned_by');
        });

        DB::table('todos')->whereNotNull('completed_at')->update(['status' => 'done']);

        // A role the school has already edited on Settings -> Permissions no
        // longer follows the shipped defaults, so it would never see the new
        // action. That rule protects decisions the school made; nobody could
        // have decided about an action that did not exist yet, so admin and
        // principal - the two it is meant for - are given it once, here.
        $roles = DB::table('roles')
            ->whereIn('code', ['admin', 'principal'])
            ->whereNotNull('abilities_configured_at')
            ->pluck('id');

        foreach ($roles as $roleId) {
            DB::table('role_abilities')->insertOrIgnore([
                'role_id' => $roleId,
                'ability' => 'todo.assign',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->where('ability', 'todo.assign')->delete();

        Schema::table('todos', function (Blueprint $table) {
            $table->dropIndex('idx_todos_assigned_by');
            $table->dropConstrainedForeignId('assigned_by');
            $table->dropColumn(['status', 'status_note', 'status_changed_at']);
        });
    }
};

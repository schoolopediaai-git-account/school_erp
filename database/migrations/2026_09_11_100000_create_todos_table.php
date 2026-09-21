<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A personal to-do list, one per signed-in user.
 *
 * Scoped by user_id rather than school_id (ADR-012): a to-do is not school
 * data that another staff member could be shown by mistake, it is one
 * person's own list, and users already belong to exactly one school. Every
 * read and write goes through the owner's relation, never Todo::query().
 *
 * Done is a timestamp, not a flag, so "completed today" and "undo" both come
 * for free and the list can show when something was ticked off.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('todos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 160);

            // Where it happens, or a one-line note. The dashboard shows it
            // under the title, the way a timetable shows the room.
            $table->string('note', 120)->nullable();

            // Both optional: "call the transport vendor" has no date, and a
            // staff briefing has a date and a time.
            $table->date('due_on')->nullable();
            $table->time('due_at')->nullable();

            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            // The two lists every screen asks for: my open items by date, and
            // my finished items by when they were finished.
            $table->index(['user_id', 'completed_at', 'due_on'], 'idx_todos_user_open_due');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('todos');
    }
};

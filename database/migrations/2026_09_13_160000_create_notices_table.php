<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The notice board (M23-05): what the office and the principal put up, and
 * what every member of staff sees on their dashboard.
 *
 * **One table for notices and events**, not two, because a school does not
 * keep them apart either - "School closes at 12:30 on Saturday" and
 * "Parent-teacher meeting, 5 October, 09:00, primary wing" go on the same
 * board, are written by the same person in the same minute, and are read
 * together. An event is simply a notice that carries a date: `event_on` is
 * what makes it show under *Coming up* and sort by when rather than by when
 * it was posted.
 *
 * **Two dates that are not the same thing.** `publish_on` is when the notice
 * starts showing, so next week's circular can be written today. `event_on` is
 * when the thing happens. A notice about a meeting on the 20th may well go up
 * on the 5th, and neither date can stand in for the other.
 *
 * `expires_on` is nullable and means "until taken down". Most notices should
 * carry one: a board nobody clears becomes a board nobody reads.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();

            $table->string('title', 160);
            $table->text('body')->nullable();

            // NOTICE or EVENT. An EVENT must carry event_on; a NOTICE may not.
            $table->string('kind', 12)->default('NOTICE');

            // Who it is for: ALL, TEACHING, OFFICE, HEADS.
            $table->string('audience', 16)->default('ALL');

            $table->date('event_on')->nullable();
            // "09:00" - kept as a string because a time with no date is not a
            // timestamp, and half the events in a school have no fixed hour.
            $table->string('event_time', 5)->nullable();
            $table->string('venue', 120)->nullable();

            $table->date('publish_on');
            $table->date('expires_on')->nullable();

            // Stays at the top of the board whatever its date.
            $table->boolean('is_pinned')->default(false);

            // DRAFT, PUBLISHED or ARCHIVED. A draft is visible to whoever
            // wrote it and to nobody else.
            $table->string('status', 12)->default('DRAFT');

            $table->timestamp('published_at')->nullable();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // What every dashboard asks: what is live for me, right now.
            $table->index(['school_id', 'status', 'publish_on', 'expires_on'], 'idx_notices_live');
            // What "Coming up" asks.
            $table->index(['school_id', 'event_on'], 'idx_notices_events');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notices');
    }
};

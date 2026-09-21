<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who did what, when, and on which screen (M01-21, M22-06).
 *
 * One row per action a person took: a record created, a field changed, a fee
 * collected, a receipt cancelled, a login. Append-only, like the fee ledger -
 * a log that can be edited is not a log.
 *
 * Three things are written down that a naive audit table leaves out, and each
 * of them is the difference between a row you can read a year later and a row
 * you cannot:
 *
 *   - **The person's name, copied in.** A user row can be renamed or removed.
 *     "User #14 changed a fee" is useless at an audit; "Sachin Verghese" is not.
 *   - **What the record was called at the time.** The student may since have
 *     left, the fee head may have been retired. The label is frozen here.
 *   - **The screen it happened on.** Livewire posts everything to one URL, so
 *     the route alone says nothing. The component and the method it called are
 *     resolved and stored, which is what makes "which page" answerable.
 *
 * `changes` holds only the fields that actually moved, as
 * `{field: {from, to}}`, with anything sensitive redacted before it is written.
 * `summary` is the sentence a human reads; everything else is for filtering.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('school_id')->nullable()->index();
            $table->unsignedBigInteger('academic_session_id')->nullable();

            // Nullable and not constrained: the log outlives the user row, and
            // a console command or a queued job has no user at all.
            $table->unsignedBigInteger('user_id')->nullable();
            // Copied at the time, because a name can change or disappear.
            $table->string('user_name', 120)->nullable();
            $table->string('user_role', 60)->nullable();

            // created · updated · deleted · restored, or a domain verb:
            // fee.collected, fee.waived, receipt.cancelled, auth.login.
            $table->string('action', 60);

            // What it happened to. Type is the short class name, not the FQCN -
            // a namespace move must not orphan a year of log rows.
            $table->string('subject_type', 60)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            // What that record was called when it happened.
            $table->string('subject_label', 160)->nullable();

            // The screen. `page` is the Livewire component or the route name;
            // `url` is what was in the address bar.
            $table->string('page', 120)->nullable();
            $table->string('method', 60)->nullable();
            $table->string('url', 255)->nullable();

            // The sentence a person reads in the list.
            $table->string('summary', 255);
            // {field: {from, to}} - only what moved, secrets already redacted.
            //
            // Not called `changes`: Eloquent's Model already declares a
            // protected $changes for wasChanged(), so a column of that name is
            // shadowed by it. `$this->changes` inside the model would quietly
            // return Eloquent's empty array instead of the attribute, and the
            // screen would show "no fields" for ever without erroring once.
            $table->json('changed_fields')->nullable();

            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();

            // created_at only. An append-only row is never updated, and an
            // updated_at column on it would be an invitation.
            $table->timestamp('created_at')->nullable();

            $table->index(['school_id', 'created_at'], 'idx_activity_when');
            $table->index(['school_id', 'user_id', 'created_at'], 'idx_activity_user');
            $table->index(['subject_type', 'subject_id'], 'idx_activity_subject');
            $table->index(['school_id', 'action'], 'idx_activity_action');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_logs');
    }
};

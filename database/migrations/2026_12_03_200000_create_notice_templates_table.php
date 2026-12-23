<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Communication -> Notice templates (owner, 2026-12-03): the table, a few
 * ready ones for each school, and Add and Edit for the edited roles that send
 * notices (Remove for admin and principal). Safe to run again.
 */
return new class extends Migration
{
    private const READY = [
        ['Fee reminder', "Dear Parent,\nThis is a reminder that your child's school fees are pending. Please pay them at the earliest. If you have already paid, please ignore this notice.\n\nThank you."],
        ['Parent-teacher meeting', "Dear Parent,\nA parent-teacher meeting will be held on [date] at [time]. Please come and meet the class teacher to talk about your child's progress.\n\nThank you."],
        ['School closed (holiday)', 'The school will remain closed on [date] because of [reason]. Classes will start again on [date].'],
        ['Change in school timing', 'From [date], the school will open at [time] and close at [time]. Please send your child on time.'],
        ['Exam notice', 'The [exam name] will start on [date]. The date sheet is with the class teacher. Please make sure your child comes on time with all that is needed.'],
        ['Staff meeting', 'All staff are requested to attend a meeting on [date] at [time] in [place]. Please be on time.'],
        ['Low attendance', "Dear Parent,\nYour child has been absent from school often. Please send your child regularly, and meet the class teacher if there is any problem.\n\nThank you."],
        ['School event', '[Event name] will be held on [date] at [time] in [place]. You are warmly invited.'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('notice_templates')) {
            Schema::create('notice_templates', function (Blueprint $table) {
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->string('title', 160);
                $table->text('body');
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        foreach (DB::table('schools')->pluck('id') as $school) {
            if (DB::table('notice_templates')->where('school_id', $school)->exists()) {
                continue;
            }

            foreach (self::READY as [$title, $body]) {
                DB::table('notice_templates')->insert(['school_id' => $school, 'title' => $title, 'body' => $body, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        $senders = DB::table('role_abilities')->whereIn('ability', ['notices.manage', 'fees.defaulters.notify'])->pluck('role_id');

        foreach (DB::table('roles')->whereNull('deleted_at')->whereNotNull('abilities_configured_at')->whereIn('id', $senders)->get(['id', 'code']) as $role) {
            $give = ['notices.templates', 'notices.templates:add', 'notices.templates:edit'];

            if (in_array($role->code, ['admin', 'principal'], true)) {
                $give[] = 'notices.templates:delete';
            }

            foreach ($give as $ability) {
                DB::table('role_abilities')->insertOrIgnore(['role_id' => $role->id, 'ability' => $ability, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        foreach (['role_abilities', 'user_abilities'] as $table) {
            DB::table($table)->where('ability', 'like', 'notices.templates%')->delete();
        }

        Schema::dropIfExists('notice_templates');
    }
};

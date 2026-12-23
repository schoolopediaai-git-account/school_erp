<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Each talk with an enquiring family (front-desk-module.md §4.2; M23-17).
 * Insert-only: a wrong entry is put right by writing another one, so the
 * history stays as it happened (the model refuses update and delete).
 *
 * A status change is always one of these rows (status_from -> status_to),
 * including the ones the system writes: "Make an application" and an
 * application approved or rejected. `mode_id` is the `followup_mode` lookup
 * (null for those system rows); `user_id` is the login that wrote it.
 *
 * No updated_at: the row never changes. Resumable.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('admission_enquiry_follow_ups')) {
            Schema::create('admission_enquiry_follow_ups', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('admission_enquiry_id')->constrained()->cascadeOnDelete();
                $table->date('followed_on');
                $table->foreignId('mode_id')->nullable()->constrained('lookups')->restrictOnDelete();
                $table->string('note', 1000);
                $table->string('status_from', 15)->nullable();
                $table->string('status_to', 15)->nullable();
                $table->date('next_follow_up_on')->nullable();
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                $table->timestamp('created_at')->nullable();

                $table->index(['admission_enquiry_id', 'id'], 'idx_enquiry_follow_ups_enquiry');
            });
        }

        $checks = [
            'chk_enquiry_follow_ups_from' => "status_from IS NULL OR status_from IN ('NEW','FOLLOW_UP','REGISTRATION','ADMISSION','REJECTED')",
            'chk_enquiry_follow_ups_to' => "status_to IS NULL OR status_to IN ('NEW','FOLLOW_UP','REGISTRATION','ADMISSION','REJECTED')",
        ];

        foreach ($checks as $name => $check) {
            $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
                ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
                ->where('TABLE_NAME', 'admission_enquiry_follow_ups')
                ->where('CONSTRAINT_NAME', $name)
                ->exists();

            if (! $exists) {
                DB::statement("ALTER TABLE admission_enquiry_follow_ups ADD CONSTRAINT {$name} CHECK ({$check})");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('admission_enquiry_follow_ups');
    }
};

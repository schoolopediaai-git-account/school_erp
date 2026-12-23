<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The visitor book (front-desk-module.md §5, §8; M23-29). Written only by
 * VisitorService.
 *
 * One row per visit. `visited_on` is the school's (IST) date of `in_at`, so
 * "today" and the printed register are one indexed date; `in_at` and
 * `out_at` are stored in UTC like every other time. `out_at` stays NULL
 * while the visitor is inside.
 *
 * `id_proof_last4` is all that is ever kept of an ID number - a full
 * Aadhaar is never written anywhere. The photo is a stored file on the
 * private uploads disk (photo_disk / photo_path, the guardian photo
 * pattern), served only through the visitor photo route.
 *
 * Resumable: the table is created only if missing, each CHECK only if absent.
 */
return new class extends Migration
{
    /** @var array<string, string> */
    private const CHECKS = [
        'chk_visitors_out_after_in' => 'CHECK (out_at IS NULL OR out_at >= in_at)',
        'chk_visitors_people' => 'CHECK (people_count >= 1)',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('visitors')) {
            Schema::create('visitors', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->string('name', 120);
                $table->string('mobile', 10)->nullable();
                $table->unsignedSmallInteger('people_count')->default(1);
                $table->foreignId('purpose_id')->constrained('lookups')->restrictOnDelete();
                $table->foreignId('meet_staff_id')->nullable()->constrained('staff')->nullOnDelete();
                $table->foreignId('student_id')->nullable()->constrained('students')->nullOnDelete();
                $table->string('id_proof_last4', 4)->nullable();
                $table->string('photo_disk', 30)->nullable();
                $table->string('photo_path', 255)->nullable();
                $table->date('visited_on');
                $table->dateTime('in_at');
                $table->dateTime('out_at')->nullable();
                $table->string('note', 500)->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['school_id', 'visited_on'], 'idx_visitors_day');
                $table->index(['school_id', 'mobile'], 'idx_visitors_mobile');
            });
        }

        foreach (self::CHECKS as $name => $check) {
            $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
                ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
                ->where('TABLE_NAME', 'visitors')
                ->where('CONSTRAINT_NAME', $name)
                ->exists();

            if (! $exists) {
                DB::statement("ALTER TABLE visitors ADD CONSTRAINT {$name} {$check}");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('visitors');
    }
};

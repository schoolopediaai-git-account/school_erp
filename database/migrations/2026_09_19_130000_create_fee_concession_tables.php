<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Concessions: the rule, which heads it touches, and who has been granted it
 * (M08-07, M08-25).
 *
 * A concession here is **a flat rupee amount, never a percentage** - the
 * owner's decision of 2026-09-19, recorded in `FeeRules::CONCESSION_IS_FLAT`.
 * Two concessions on the same head add up and together stop at the gross.
 *
 * The important part is what this replaces. The legacy ERP had a discount
 * master nobody used, and every concession in the school was somebody typing a
 * number into the "Less" box on the collection screen - so a concession, a
 * waiver and a typo were the same row afterwards, and nobody could say how much
 * the school had given up or to whom. Here a concession is a named rule with a
 * reason, an approval and a validity window, and granting it to a student is
 * its own record.
 *
 *   - `fee_concessions`        the rule: "Staff ward - ₹10,000 off tuition"
 *   - `fee_concession_heads`   which heads it comes off (none = all of them)
 *   - `fee_concession_grants`  this student has it, from when, approved by whom
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        // Why a concession was given. A school adds its own; these are the ones
        // every school in the country has (ADR-017).
        $reasons = [
            'SIBLING' => 'Sibling',
            'STAFF_WARD' => 'Staff ward',
            'EWS' => 'EWS / RTE',
            'MERIT' => 'Merit',
            'SPORTS' => 'Sports',
            'SINGLE_GIRL' => 'Single girl child',
            'HARDSHIP' => 'Financial hardship',
            'PRINCIPAL' => 'Principal’s discretion',
        ];

        $rows = [];
        $order = 0;

        foreach ($reasons as $code => $name) {
            $rows[] = [
                'school_id' => 0,
                'type' => 'concession_reason',
                'code' => $code,
                'name' => $name,
                'maps_to' => null,
                'sort_order' => $order += 10,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('lookups')->insertOrIgnore($rows);

        Schema::create('fee_concessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('code', 20);
            $table->string('name', 80);
            // Flat rupees. There is deliberately no `basis` column: a
            // percentage is not an option the school wants, and a column that
            // can express one is a column somebody eventually fills in.
            $table->decimal('amount', 12, 2);
            // A ceiling per student per year, when the school wants one.
            $table->decimal('cap_amount', 12, 2)->nullable();
            $table->foreignId('reason_id')->constrained('lookups');
            $table->boolean('requires_approval')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['school_id', 'code'], 'uq_fee_concessions_code');
        });

        // Which heads it comes off. No rows at all means every head.
        Schema::create('fee_concession_heads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fee_concession_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fee_head_id')->constrained()->cascadeOnDelete();

            $table->unique(['fee_concession_id', 'fee_head_id'], 'uq_fee_concession_head');
        });

        Schema::create('fee_concession_grants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fee_concession_id')->constrained();

            // A one-term concession expires by itself rather than by somebody
            // remembering to end it.
            $table->date('valid_from');
            $table->date('valid_to')->nullable();

            // PENDING · ACTIVE · REVOKED. A rule that requires approval starts
            // pending and charges nobody until somebody with the ability says so.
            $table->string('status', 10)->default('ACTIVE');
            $table->string('reason', 200)->nullable();
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['student_id', 'academic_session_id', 'fee_concession_id'],
                'uq_fee_concession_grant',
            );
            $table->index(['school_id', 'academic_session_id', 'status'], 'idx_fee_grants_live');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_concession_grants');
        Schema::dropIfExists('fee_concession_heads');
        Schema::dropIfExists('fee_concessions');

        DB::table('lookups')->where('type', 'concession_reason')->delete();
    }
};

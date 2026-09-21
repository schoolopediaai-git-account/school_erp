<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The fee price list (M08-02), designed in docs/design/fees-module.md.
 *
 * Three questions, kept in three places on purpose. The legacy ERP answered
 * all three with one row called a "fees group" and could never separate
 * tuition from transport afterwards.
 *
 *   - `fee_heads`              **what** the school charges for: Tuition,
 *                              Admission, Transport. A head says what kind of
 *                              charge it is (`kind_id` -> lookup
 *                              `fee_head_kind`), which is what M10 will post
 *                              it against.
 *   - `fee_plans`              **when** it falls due: a cycle, and how many
 *                              instalments that makes. The cycle is a column,
 *                              not a lookup - code branches on it to generate
 *                              the calendar (ADR-017's carve-out).
 *   - `fee_plan_instalments`   that calendar, for one session. Generated from
 *                              a first due date, then editable date by date.
 *   - `fee_structures`         **how much, for whom**: a named price list on
 *                              one plan.
 *   - `fee_structure_versions` the price list as it stood from a date
 *                              (ADR-011). A version is a draft until it is
 *                              published, and read-only once a demand has been
 *                              raised on it. That is what makes last year's
 *                              receipt regenerate to the same rupee (M08-18).
 *   - `fee_structure_lines`    a head's amount on that version. `instalment_seq`
 *                              null means the amount is annual and splits
 *                              across the plan's instalments.
 *   - `fee_structure_scopes`   who the version applies to: a class, a category,
 *                              both, or everybody. The most specific match wins,
 *                              which is what lets "Class I-V" and "Class I-V,
 *                              EWS" coexist without a second structure.
 *
 * No money moves here. Demands and the ledger are M08-03; nothing in this
 * migration depends on a rule the accountant has still to sign (M08-01).
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        // What a head behaves like, for accounts posting and for reports that
        // group by kind. `maps_to` carries the built-in code, so a school can
        // add "Smart class fee" and say it behaves like tuition.
        $kinds = [
            'TUITION' => 'Tuition',
            'ADMISSION' => 'Admission',
            'EXAM' => 'Examination',
            'TRANSPORT' => 'Transport',
            'HOSTEL' => 'Hostel',
            'ACTIVITY' => 'Activity',
            'OTHER' => 'Other',
        ];

        $rows = [];
        $order = 0;

        foreach ($kinds as $code => $name) {
            $rows[] = [
                'school_id' => 0,
                'type' => 'fee_head_kind',
                'code' => $code,
                'name' => $name,
                'maps_to' => $code,
                'sort_order' => $order += 10,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('lookups')->insertOrIgnore($rows);

        Schema::create('fee_heads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('code', 20);
            $table->string('name', 80);
            $table->foreignId('kind_id')->constrained('lookups');
            // Security deposits and caution money come back; tuition does not.
            $table->boolean('is_refundable')->default(false);
            // An admission fee is charged once, with the first instalment;
            // tuition is spread across all of them. A default the head carries,
            // because it is the same every year - a structure line can still
            // say otherwise for one price list.
            $table->boolean('charge_once')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['school_id', 'code'], 'uq_fee_heads_code');
        });

        Schema::create('fee_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('code', 20);
            $table->string('name', 80);
            // ONE_TIME · ANNUAL · TERMLY · QUARTERLY · MONTHLY · CUSTOM
            $table->string('cycle', 12);
            $table->unsignedTinyInteger('instalment_count');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['school_id', 'code'], 'uq_fee_plans_code');
        });

        Schema::create('fee_plan_instalments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fee_plan_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('seq');
            $table->string('name', 60);
            $table->date('due_date');
            // Days after the due date before a fine starts. The fine itself is
            // M08-07; this is only the calendar it reads.
            $table->unsignedSmallInteger('grace_days')->default(0);
            $table->timestamps();

            $table->unique(['fee_plan_id', 'academic_session_id', 'seq'], 'uq_fee_plan_instalment');
            $table->index(['school_id', 'academic_session_id', 'due_date'], 'idx_fee_instalments_due');
        });

        Schema::create('fee_structures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('code', 20);
            $table->string('name', 80);
            $table->foreignId('fee_plan_id')->constrained();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['school_id', 'code'], 'uq_fee_structures_code');
        });

        Schema::create('fee_structure_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fee_structure_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_session_id')->constrained()->cascadeOnDelete();
            $table->date('effective_from');
            // A draft charges nobody and can be thrown away. Publishing is what
            // makes a version resolvable (design 3.1, step 5).
            $table->timestamp('published_at')->nullable();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            // Set when the first demand is raised on it (M08-03). From then on
            // its lines and scopes are read-only, and an increase is a new
            // version - which is the whole of ADR-011 in one column.
            $table->timestamp('locked_at')->nullable();
            $table->string('note', 200)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['fee_structure_id', 'effective_from'], 'uq_fee_structure_version');
            $table->index(['school_id', 'academic_session_id', 'published_at'], 'idx_fee_versions_live');
        });

        Schema::create('fee_structure_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fee_structure_version_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fee_head_id')->constrained();
            // Null: the amount is for the year and splits across the plan.
            // Set: this head is charged only on that instalment - an admission
            // fee on the first, an exam fee on the third.
            $table->unsignedTinyInteger('instalment_seq')->nullable();
            $table->decimal('amount', 12, 2);
            $table->timestamps();

            $table->unique(
                ['fee_structure_version_id', 'fee_head_id', 'instalment_seq'],
                'uq_fee_structure_line',
            );
        });

        Schema::create('fee_structure_scopes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fee_structure_version_id')->constrained()->cascadeOnDelete();
            // Null on either means "any". Both null is the school's catch-all.
            $table->foreignId('school_class_id')->nullable()->constrained('school_classes')->cascadeOnDelete();
            $table->foreignId('category_id')->nullable()->constrained('lookups');
            // 3 = class and category, 2 = class, 1 = category, 0 = everybody.
            // Written here rather than computed at read time so the resolving
            // query can simply order by it.
            $table->unsignedTinyInteger('specificity')->default(0);
            $table->timestamps();

            $table->unique(
                ['fee_structure_version_id', 'school_class_id', 'category_id'],
                'uq_fee_structure_scope',
            );
            $table->index(['school_id', 'school_class_id', 'category_id'], 'idx_fee_scopes_match');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_structure_scopes');
        Schema::dropIfExists('fee_structure_lines');
        Schema::dropIfExists('fee_structure_versions');
        Schema::dropIfExists('fee_structures');
        Schema::dropIfExists('fee_plan_instalments');
        Schema::dropIfExists('fee_plans');
        Schema::dropIfExists('fee_heads');

        DB::table('lookups')->where('type', 'fee_head_kind')->delete();
    }
};

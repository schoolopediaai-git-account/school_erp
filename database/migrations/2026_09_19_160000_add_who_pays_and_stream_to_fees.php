<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Two things every private and convent school's price list needs, and the
 * first cut of the fee module could not say (M08-02).
 *
 *   - **Who a head is charged to.** An admission fee is paid by new
 *     admissions; a child who has been here since Nursery does not pay it
 *     again in Class V. Some schools charge continuing students an annual or
 *     re-admission fee instead. `fee_applies_to` is the school's own list of
 *     those (ADR-017) - it may call them "Fresh admissions" and "Old students"
 *     - and `applies_to` keeps the built-in behaviour the billing branches on.
 *
 *   - **Stream.** Class XI Science pays a lab fee Commerce does not. A school
 *     that runs one Class XI with streams on the enrolment needs a price list
 *     scoped to a stream, not a second class invented to hold one.
 *
 * Specificity is re-weighted to make room: class 4, stream 2, category 1, so
 * the most specific match still wins and the order is **class, then stream,
 * then category**. Existing rows keep meaning what they meant.
 *
 * Resumable: every step checks before it acts, because on this machine a
 * half-run migration against the dev database is a real possibility.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        $order = 0;
        $rows = [];

        foreach ([
            'ALL' => 'Every student',
            'NEW' => 'New admissions only',
            'CONTINUING' => 'Continuing students only',
        ] as $code => $name) {
            $rows[] = [
                'school_id' => 0,
                'type' => 'fee_applies_to',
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

        $ids = DB::table('lookups')->where('school_id', 0)->where('type', 'fee_applies_to')->pluck('id', 'code');

        if (! Schema::hasColumn('fee_heads', 'applies_to_id')) {
            Schema::table('fee_heads', function (Blueprint $table) {
                $table->foreignId('applies_to_id')->nullable()->after('charge_once')->constrained('lookups');
                // The behaviour, copied from the value's maps_to - what billing
                // reads, so a school renaming its value changes no rule.
                $table->string('applies_to', 12)->default('ALL')->after('applies_to_id');
            });
        }

        // Every head starts as everybody's - except an admission fee, which in
        // every school in the country is charged at admission and not again.
        $admissionKinds = DB::table('lookups')
            ->where('type', 'fee_head_kind')
            ->where('maps_to', 'ADMISSION')
            ->pluck('id');

        DB::table('fee_heads')->whereNull('applies_to_id')->whereIn('kind_id', $admissionKinds)
            ->update(['applies_to_id' => $ids['NEW'], 'applies_to' => 'NEW']);

        DB::table('fee_heads')->whereNull('applies_to_id')
            ->update(['applies_to_id' => $ids['ALL'], 'applies_to' => 'ALL']);

        if (! Schema::hasColumn('fee_structure_scopes', 'stream_id')) {
            Schema::table('fee_structure_scopes', function (Blueprint $table) {
                $table->foreignId('stream_id')->nullable()->after('school_class_id')->constrained('lookups');
            });

            // 3 class+category -> 5, 2 class -> 4; category alone and the
            // catch-all keep 1 and 0.
            DB::table('fee_structure_scopes')->where('specificity', 3)->update(['specificity' => 5]);
            DB::table('fee_structure_scopes')->where('specificity', 2)->update(['specificity' => 4]);
        }

        if (! $this->hasIndex('fee_structure_scopes', 'uq_fee_structure_scope_stream')) {
            Schema::table('fee_structure_scopes', function (Blueprint $table) {
                $table->unique(
                    ['fee_structure_version_id', 'school_class_id', 'stream_id', 'category_id'],
                    'uq_fee_structure_scope_stream',
                );
            });
        }

        if ($this->hasIndex('fee_structure_scopes', 'uq_fee_structure_scope')) {
            Schema::table('fee_structure_scopes', fn (Blueprint $table) => $table->dropUnique('uq_fee_structure_scope'));
        }
    }

    public function down(): void
    {
        if (! $this->hasIndex('fee_structure_scopes', 'uq_fee_structure_scope')) {
            Schema::table('fee_structure_scopes', function (Blueprint $table) {
                $table->unique(['fee_structure_version_id', 'school_class_id', 'category_id'], 'uq_fee_structure_scope');
            });
        }

        if ($this->hasIndex('fee_structure_scopes', 'uq_fee_structure_scope_stream')) {
            Schema::table('fee_structure_scopes', fn (Blueprint $table) => $table->dropUnique('uq_fee_structure_scope_stream'));
        }

        if (Schema::hasColumn('fee_structure_scopes', 'stream_id')) {
            DB::table('fee_structure_scopes')->where('specificity', 5)->update(['specificity' => 3]);
            DB::table('fee_structure_scopes')->where('specificity', 4)->update(['specificity' => 2]);

            Schema::table('fee_structure_scopes', fn (Blueprint $table) => $table->dropConstrainedForeignId('stream_id'));
        }

        if (Schema::hasColumn('fee_heads', 'applies_to_id')) {
            Schema::table('fee_heads', function (Blueprint $table) {
                $table->dropConstrainedForeignId('applies_to_id');
                $table->dropColumn('applies_to');
            });
        }

        DB::table('lookups')->where('school_id', 0)->where('type', 'fee_applies_to')->delete();
    }

    private function hasIndex(string $table, string $name): bool
    {
        return collect(Schema::getIndexes($table))->contains(fn (array $index) => $index['name'] === $name);
    }
};

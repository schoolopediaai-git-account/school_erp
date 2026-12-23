<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Where the child lives now, beside the permanent address (owner,
 * 2026-10-29). The columns copy the permanent ones exactly: the district is
 * an id from the district list with its name copied beside it
 * (SyncsDistrictNames), the state an id from `lookups`.
 *
 * current_same_as_permanent is true by default, and for every existing row:
 * while it is true the model copies the permanent address into current_* on
 * every save (Student::booted), so reports and ID cards can always read
 * current_*. Existing rows get the same copy here, once, so they read the
 * same way without waiting for their next save. Only the new columns are
 * written; no existing value changes.
 *
 * Resumable: each column and each foreign key is added only if missing -
 * MySQL cannot roll a half-run migration back.
 */
return new class extends Migration
{
    public function up(): void
    {
        $columns = [
            'current_same_as_permanent' => fn (Blueprint $t) => $t->boolean('current_same_as_permanent')->default(true)->after('permanent_pin'),
            'current_address' => fn (Blueprint $t) => $t->text('current_address')->nullable()->after('current_same_as_permanent'),
            'current_city' => fn (Blueprint $t) => $t->string('current_city', 80)->nullable()->after('current_address'),
            'current_district' => fn (Blueprint $t) => $t->string('current_district', 80)->nullable()->after('current_city'),
            'current_district_id' => fn (Blueprint $t) => $t->unsignedBigInteger('current_district_id')->nullable()->after('current_district'),
            'current_state_id' => fn (Blueprint $t) => $t->unsignedBigInteger('current_state_id')->nullable()->after('current_district_id'),
            'current_pin' => fn (Blueprint $t) => $t->string('current_pin', 6)->nullable()->after('current_state_id'),
        ];

        foreach ($columns as $column => $add) {
            if (! Schema::hasColumn('students', $column)) {
                Schema::table('students', fn (Blueprint $t) => $add($t));
            }
        }

        $foreign = collect(Schema::getForeignKeys('students'))->flatMap(fn (array $key) => $key['columns'])->all();

        foreach (['current_district_id' => 'districts', 'current_state_id' => 'lookups'] as $column => $table) {
            if (! in_array($column, $foreign, true)) {
                Schema::table('students', fn (Blueprint $t) => $t->foreign($column)->references('id')->on($table));
            }
        }

        // Safe to run again: it writes the same copy.
        DB::table('students')->where('current_same_as_permanent', true)->update([
            'current_address' => DB::raw('permanent_address'),
            'current_city' => DB::raw('permanent_city'),
            'current_district' => DB::raw('permanent_district'),
            'current_district_id' => DB::raw('permanent_district_id'),
            'current_state_id' => DB::raw('permanent_state_id'),
            'current_pin' => DB::raw('permanent_pin'),
        ]);
    }

    public function down(): void
    {
        $foreign = collect(Schema::getForeignKeys('students'))->flatMap(fn (array $key) => $key['columns'])->all();

        foreach (['current_district_id', 'current_state_id'] as $column) {
            if (in_array($column, $foreign, true)) {
                Schema::table('students', fn (Blueprint $t) => $t->dropForeign([$column]));
            }
        }

        foreach (['current_pin', 'current_state_id', 'current_district_id', 'current_district', 'current_city', 'current_address', 'current_same_as_permanent'] as $column) {
            if (Schema::hasColumn('students', $column)) {
                Schema::table('students', fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};

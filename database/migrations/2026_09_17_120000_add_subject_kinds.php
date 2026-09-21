<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Subject kinds become a list the school manages (Settings -> Lists).
 *
 * A subject's `category` - which part of the report card it prints in - stays
 * exactly what it was, because the report card, the grading default and the
 * pass mark all read it. What is new is the word the school uses for a
 * subject: "Language", "Additional", "Internal assessment". Each kind the
 * school adds says which part it belongs to (`lookups.maps_to`), and saving a
 * subject copies that part into `category`. The code never has to learn a
 * kind it has not heard of.
 *
 * `maps_to` is generic on purpose: the next list whose values drive behaviour
 * (a leave type that behaves like "without pay", say) uses the same column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lookups', function (Blueprint $table) {
            // For a list whose values drive behaviour: the built-in value this
            // one behaves like. Null for every other list.
            $table->string('maps_to', 40)->nullable()->after('name');
        });

        $now = now();

        // The two built-in kinds, one for each part of the report card. Shipped
        // here rather than in NationalCatalogue, whose rows are inserted before
        // this column exists.
        DB::table('lookups')->insertOrIgnore([
            ['school_id' => 0, 'type' => 'subject_kind', 'code' => 'SCHOLASTIC', 'name' => 'Scholastic', 'maps_to' => 'SCHOLASTIC', 'sort_order' => 10, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['school_id' => 0, 'type' => 'subject_kind', 'code' => 'CO_SCHOLASTIC', 'name' => 'Co-scholastic', 'maps_to' => 'CO_SCHOLASTIC', 'sort_order' => 20, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        Schema::table('subjects', function (Blueprint $table) {
            $table->foreignId('kind_id')->nullable()->after('category')->constrained('lookups');
        });

        // Every existing subject is of the built-in kind named like its part.
        foreach (['SCHOLASTIC', 'CO_SCHOLASTIC'] as $code) {
            $id = DB::table('lookups')->where(['school_id' => 0, 'type' => 'subject_kind', 'code' => $code])->value('id');

            DB::table('subjects')->where('category', $code)->whereNull('kind_id')->update(['kind_id' => $id]);
        }
    }

    public function down(): void
    {
        Schema::table('subjects', function (Blueprint $table) {
            $table->dropConstrainedForeignId('kind_id');
        });

        DB::table('lookups')->where('type', 'subject_kind')->delete();

        Schema::table('lookups', function (Blueprint $table) {
            $table->dropColumn('maps_to');
        });
    }
};

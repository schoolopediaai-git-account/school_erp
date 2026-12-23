<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who each visitor is (visitor_type list): a parent, a vendor, a guest...
 * Nullable - every visit written before the list existed has none, and the
 * register prints a dash for it.
 *
 * Resumable: the column is added only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('visitors', 'visitor_type_id')) {
            return;
        }

        Schema::table('visitors', function (Blueprint $table) {
            $table->foreignId('visitor_type_id')->nullable()->after('people_count')
                ->constrained('lookups', indexName: 'fk_visitors_visitor_type')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('visitors', 'visitor_type_id')) {
            return;
        }

        Schema::table('visitors', function (Blueprint $table) {
            $table->dropForeign('fk_visitors_visitor_type');
            $table->dropColumn('visitor_type_id');
        });
    }
};

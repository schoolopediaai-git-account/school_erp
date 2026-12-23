<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The one member of staff who checks parents' appointments, when the school
 * names one (owner, 2026-11-11). Empty: everybody holding the Appointments
 * page is told, as before.
 *
 * Resumable: the column is added only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('appointment_settings', 'handler_user_id')) {
            return;
        }

        Schema::table('appointment_settings', function (Blueprint $table) {
            $table->foreignId('handler_user_id')->nullable()->after('book_days_ahead')
                ->constrained('users', indexName: 'fk_appointment_settings_handler')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('appointment_settings', 'handler_user_id')) {
            return;
        }

        Schema::table('appointment_settings', function (Blueprint $table) {
            $table->dropForeign('fk_appointment_settings_handler');
            $table->dropColumn('handler_user_id');
        });
    }
};

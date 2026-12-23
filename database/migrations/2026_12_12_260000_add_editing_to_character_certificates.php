<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Character certificates can be changed after they are issued, keeping their
 * number (owner, 2026-12-12).
 *
 *   - `body`        the wording typed for this one certificate, with its
 *                   {tokens}, so a later change starts from it. Null on a
 *                   certificate issued before: the built-in wording is used.
 *   - `edited_at`,
 *     `edited_by`   the last change, shown in the side panel.
 *
 * Guarded so a run that stopped half way can be run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('character_certificates', function (Blueprint $table) {
            if (! Schema::hasColumn('character_certificates', 'body')) {
                $table->text('body')->nullable()->after('remarks');
            }

            if (! Schema::hasColumn('character_certificates', 'edited_at')) {
                $table->timestamp('edited_at')->nullable()->after('issued_by');
            }

            if (! Schema::hasColumn('character_certificates', 'edited_by')) {
                $table->foreignId('edited_by')->nullable()->after('edited_at')->constrained('users')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('character_certificates', function (Blueprint $table) {
            $table->dropConstrainedForeignId('edited_by');
            $table->dropColumn(['body', 'edited_at']);
        });
    }
};

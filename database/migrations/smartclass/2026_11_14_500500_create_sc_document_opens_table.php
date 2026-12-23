<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Smart class -> E-library (docs/design/smart-class-elibrary-plan.md 6.2,
 * Q8): one row per time a PDF was opened, for the E-library report. The same
 * person within 30 minutes is not written again (the program checks).
 *
 * user_id is the main database's users.id as a plain number (plan 5).
 * via is where it was opened: web or app.
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    protected $connection = 'smartclass';

    public function up(): void
    {
        $schema = Schema::connection('smartclass');

        if ($schema->hasTable('sc_document_opens')) {
            return;
        }

        $schema->create('sc_document_opens', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('document_id')->constrained('sc_documents', 'id', 'fk_sc_document_opens_document');
            $table->unsignedBigInteger('user_id');
            $table->dateTime('opened_at');
            $table->string('via', 3)->default('web');

            // The report: opens of a PDF over a date range.
            $table->index(['document_id', 'opened_at'], 'ix_sc_document_opens_document');
            // "Opened by this person in the last 30 minutes".
            $table->index(['user_id', 'document_id', 'opened_at'], 'ix_sc_document_opens_user');
            $table->index('opened_at', 'ix_sc_document_opens_opened_at');
        });

        DB::connection('smartclass')->statement("ALTER TABLE sc_document_opens ADD CONSTRAINT chk_sc_document_opens_via CHECK (via IN ('web', 'app'))");
    }

    public function down(): void
    {
        Schema::connection('smartclass')->dropIfExists('sc_document_opens');
    }
};

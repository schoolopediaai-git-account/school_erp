<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Smart class (docs/design/smart-class-elibrary-plan.md 3.3): a subject
 * belongs to one E-library class (sc_subjects.sc_class_id), so the list of
 * ERP classes a subject was ticked for goes.
 *
 * Runs after the data move (2026_11_16_500200), which read the ticks to
 * split each subject per class.
 *
 * Resumable: dropped only if there.
 */
return new class extends Migration
{
    protected $connection = 'smartclass';

    public function up(): void
    {
        Schema::connection('smartclass')->dropIfExists('sc_subject_classes');
    }

    /** The table comes back empty: the ticks became sc_class_id. */
    public function down(): void
    {
        $schema = Schema::connection('smartclass');

        if ($schema->hasTable('sc_subject_classes')) {
            return;
        }

        $schema->create('sc_subject_classes', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('subject_id')->constrained('sc_subjects', 'id', 'fk_sc_subject_classes_subject');
            $table->unsignedBigInteger('class_id');

            $table->unique(['subject_id', 'class_id'], 'uq_sc_subject_classes_pair');
            $table->index('class_id', 'ix_sc_subject_classes_class');
        });
    }
};

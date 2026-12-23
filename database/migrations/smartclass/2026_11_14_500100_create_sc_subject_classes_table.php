<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Smart class (docs/design/smart-class-elibrary-plan.md 6.1): the classes a
 * class subject is for (Maths -> I to X). General subjects never have rows
 * here.
 *
 * class_id is the main database's school_classes.id as a plain number - no
 * foreign key across the two databases (plan 5). One row per pair.
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    protected $connection = 'smartclass';

    public function up(): void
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
            // "Which subjects does class V have" - the read screen's first step.
            $table->index('class_id', 'ix_sc_subject_classes_class');
        });
    }

    public function down(): void
    {
        Schema::connection('smartclass')->dropIfExists('sc_subject_classes');
    }
};

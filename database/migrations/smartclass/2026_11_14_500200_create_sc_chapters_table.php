<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Smart class (docs/design/smart-class-elibrary-plan.md 6.1): a class
 * subject's chapters, per class - Maths class V and Maths class IX have their
 * own. Shared by E-library, Games and Quiz.
 *
 * class_id is the main database's school_classes.id and created_by its
 * users.id, as plain numbers (plan 5). That the subject is a class subject
 * and the class one of its classes is checked by the program on save.
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    protected $connection = 'smartclass';

    public function up(): void
    {
        $schema = Schema::connection('smartclass');

        if ($schema->hasTable('sc_chapters')) {
            return;
        }

        $schema->create('sc_chapters', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('subject_id')->constrained('sc_subjects', 'id', 'fk_sc_chapters_subject');
            $table->unsignedBigInteger('class_id');
            $table->string('number', 20)->nullable();
            $table->string('name', 150);
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->datetimes();
            $table->softDeletesDatetime();

            // One class's chapters of one subject, in order.
            $table->index(['subject_id', 'class_id', 'sort_order'], 'ix_sc_chapters_subject_class');
            $table->index('class_id', 'ix_sc_chapters_class');
        });
    }

    public function down(): void
    {
        Schema::connection('smartclass')->dropIfExists('sc_chapters');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Smart class (docs/design/smart-class-elibrary-plan.md 6.1): the one subject
 * list shared by E-library, Games and Quiz - apart from the Academics
 * subjects.
 *
 * is_class_subject: 1 = Class -> Subject -> Chapter -> Topic; 0 = a general
 * subject (Novel, Story book ...) with its PDFs straight under it and no
 * class anywhere (plan 3.2). A program switch, not a list.
 *
 * On the `smartclass` connection, its own database (plan 5). created_by and
 * updated_by are the main database's users.id as plain numbers - never a
 * foreign key across the two databases.
 *
 * The name is unique among the rows not removed: `alive` goes to NULL as a
 * row is soft deleted (SoftDeletesKeepingKeys), which takes it out of the
 * unique key, so "Mathematics" can be added again.
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    protected $connection = 'smartclass';

    public function up(): void
    {
        $schema = Schema::connection('smartclass');

        if ($schema->hasTable('sc_subjects')) {
            return;
        }

        $schema->create('sc_subjects', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->string('name', 100);
            $table->boolean('is_class_subject')->default(true);
            $table->string('short_name', 30)->nullable();
            $table->string('colour', 20)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->unsignedTinyInteger('alive')->nullable()->default(1);
            $table->datetimes();
            $table->softDeletesDatetime();

            $table->unique(['name', 'alive'], 'uq_sc_subjects_name_alive');
            // Each tab lists one kind, in the school's order.
            $table->index(['is_class_subject', 'is_active', 'sort_order'], 'ix_sc_subjects_kind_order');
        });
    }

    public function down(): void
    {
        Schema::connection('smartclass')->dropIfExists('sc_subjects');
    }
};

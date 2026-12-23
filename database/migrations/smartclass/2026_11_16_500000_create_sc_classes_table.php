<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Smart class (docs/design/smart-class-elibrary-plan.md 3.3): the E-library's
 * own class list, typed by hand on the Manage page. It has no link to the
 * ERP's classes anywhere - "Class V" here is just a name.
 *
 * A class subject belongs to one of these (sc_subjects.sc_class_id).
 *
 * The name is unique among the rows not removed: `alive` goes to NULL as a
 * row is soft deleted (SoftDeletesKeepingKeys), which takes it out of the
 * unique key, so "Class V" can be added again.
 *
 * On the `smartclass` connection (plan 5). created_by / updated_by are the
 * main database's users.id as plain numbers.
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    protected $connection = 'smartclass';

    public function up(): void
    {
        $schema = Schema::connection('smartclass');

        if ($schema->hasTable('sc_classes')) {
            return;
        }

        $schema->create('sc_classes', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->string('name', 100);
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->unsignedTinyInteger('alive')->nullable()->default(1);
            $table->datetimes();
            $table->softDeletesDatetime();

            $table->unique(['name', 'alive'], 'uq_sc_classes_name_alive');
            // The class dropdown: switched-on classes in the school's order.
            $table->index(['is_active', 'sort_order'], 'ix_sc_classes_order');
        });
    }

    public function down(): void
    {
        Schema::connection('smartclass')->dropIfExists('sc_classes');
    }
};

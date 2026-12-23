<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ready-made salary shapes - "TGT Teacher", "Peon" (payroll design §4.3,
 * §16.1). A template is only a default: what is paid is the staff member's
 * own effective-dated structure, so a template has no versions of its own.
 *
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('salary_templates')) {
            return;
        }

        Schema::create('salary_templates', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['school_id', 'name'], 'uq_salary_templates_name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('salary_templates');
    }
};

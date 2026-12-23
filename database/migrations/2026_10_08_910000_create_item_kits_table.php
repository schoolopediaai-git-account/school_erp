<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A kit or set - "Class 5 uniform set", "Class 3 book set" (inventory-module.md
 * §2.6, §11.2, M19-25). Choosing it on the Sell screen fills in its lines; the
 * size of each line is picked there, so a kit names items, not sizes.
 *
 * `class_id` is the class it is meant for (optional): the Sell and Handover
 * screens offer the student's class's kits first.
 *
 * `fee_head_id` links the kit to a fee head (§5.9 "Dena baaki"): when that
 * head is paid at Collect fees, the student is owed the kit. It is a column
 * here rather than a mapping table because one kit is paid through one head;
 * one head may link several kits (one per class), and the student's class
 * picks between them.
 *
 * Remove is a soft delete keeping keys (`alive`), like every master.
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('item_kits')) {
            return;
        }

        Schema::create('item_kits', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->foreignId('class_id')->nullable()->constrained('school_classes')->nullOnDelete();
            $table->foreignId('fee_head_id')->nullable()->constrained('fee_heads')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->string('notes', 300)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->unsignedTinyInteger('alive')->nullable()->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['school_id', 'name', 'alive'], 'uq_item_kits_name_alive');
            $table->index(['school_id', 'fee_head_id'], 'idx_item_kits_fee_head');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('item_kits');
    }
};

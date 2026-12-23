<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where stock is kept - Main store, Lab room, Sports room (inventory-module.md
 * §4). Stock is counted per store x item size. `incharge_staff_id` is the
 * member of staff who answers for it; optional.
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('stores')) {
            return;
        }

        Schema::create('stores', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->foreignId('incharge_staff_id')->nullable()->constrained('staff')->nullOnDelete();
            $table->string('notes', 300)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->unsignedTinyInteger('alive')->nullable()->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['school_id', 'name', 'alive'], 'uq_stores_name_alive');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stores');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What kind of thing an inventory item is - Stationery, Uniform, Books, Lab
 * (docs/design/inventory-module.md §4, §11.2). A school's own rows, made on
 * Inventory -> Setup; a starter set is added the first time inventory opens.
 *
 * `ledger_id` is the accounts head its purchases are booked to once the
 * Accounts listener lands (M19-03); empty until then. A removed category
 * frees its name through `alive` (SoftDeletesKeepingKeys).
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('item_categories')) {
            return;
        }

        Schema::create('item_categories', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->foreignId('ledger_id')->nullable()->constrained('ledgers')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->unsignedTinyInteger('alive')->nullable()->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['school_id', 'name', 'alive'], 'uq_item_categories_name_alive');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('item_categories');
    }
};

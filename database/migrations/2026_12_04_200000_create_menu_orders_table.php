<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Settings -> Menu order (owner, 2026-12-04): the place of each page within
 * its main menu group, or within its dropdown (Support\Navigation\MenuOrder).
 * A page with no row keeps the shipped order.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('menu_orders')) {
            return;
        }

        Schema::create('menu_orders', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->id();
            // Route and address, never the label (MenuOrder::keyed).
            $table->string('item_key', 191)->unique('uq_menu_orders_item_key');
            $table->unsignedSmallInteger('position');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_orders');
    }
};

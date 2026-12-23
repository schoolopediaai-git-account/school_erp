<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff -> Staff order (owner, 2026-12-07): the order the school wants its
 * departments and designations in, which is the order of the Staff
 * directory - department first, then designation, then name.
 *
 * Departments and designations are lookup rows, most of them national
 * (school_id 0) and shared, so the order is kept here, a row per school per
 * value, and lookups.sort_order is left alone. A value with no row here
 * comes after the ordered ones, in the list's own order.
 *
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('staff_list_orders')) {
            return;
        }

        Schema::create('staff_list_orders', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lookup_id')->constrained('lookups')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->timestamps();

            $table->unique(['school_id', 'lookup_id'], 'uq_staff_list_orders_school_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_list_orders');
    }
};

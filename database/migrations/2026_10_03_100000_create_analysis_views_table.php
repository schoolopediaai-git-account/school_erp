<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Saved views on the accounts analysis page (M10-55): a person's named set of
 * filters ("Monthly review", "Transport"), opened again in one click. Private
 * to the person who saved it; holds no money, only the filter choice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('analysis_views')) {
            return;
        }

        Schema::create('analysis_views', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->json('filters');
            $table->datetime('created_at', 3)->nullable();
            $table->datetime('updated_at', 3)->nullable();

            $table->unique(['school_id', 'user_id', 'name'], 'uq_analysis_views_name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('analysis_views');
    }
};

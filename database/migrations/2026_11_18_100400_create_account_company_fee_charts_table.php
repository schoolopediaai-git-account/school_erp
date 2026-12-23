<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Student -> company by fee chart (plan §4.1, when the school picks "by fee
 * chart"). One chart belongs to one company, so the chart is unique per
 * school.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('account_company_fee_charts')) {
            return;
        }

        Schema::create('account_company_fee_charts', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('company_id')->constrained('account_companies')->cascadeOnDelete();
            $table->foreignId('fee_chart_id')->constrained('fee_charts')->cascadeOnDelete();
            $table->dateTime('created_at', 3)->nullable();
            $table->dateTime('updated_at', 3)->nullable();

            $table->unique(['school_id', 'fee_chart_id'], 'uq_account_company_fee_charts');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_company_fee_charts');
    }
};

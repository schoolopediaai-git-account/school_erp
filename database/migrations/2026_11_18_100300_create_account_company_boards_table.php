<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Student -> company by board (plan §4.1, StudentCompanyResolver): CBSE ->
 * company 1, RBSE -> company 2. One board belongs to one company, so the
 * board is unique per school.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('account_company_boards')) {
            return;
        }

        Schema::create('account_company_boards', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('company_id')->constrained('account_companies')->cascadeOnDelete();
            // lookups type board
            $table->foreignId('lookup_id')->constrained('lookups')->cascadeOnDelete();
            $table->dateTime('created_at', 3)->nullable();
            $table->dateTime('updated_at', 3)->nullable();

            $table->unique(['school_id', 'lookup_id'], 'uq_account_company_boards');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_company_boards');
    }
};

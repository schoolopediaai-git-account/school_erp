<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which companies a user may open in Accounts (plan §5.6). Super admin and
 * admin need no rows - they always see every company (AccountsContext).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('account_company_user')) {
            return;
        }

        Schema::create('account_company_user', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('company_id')->constrained('account_companies')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->dateTime('created_at', 3)->nullable();
            $table->dateTime('updated_at', 3)->nullable();

            $table->unique(['company_id', 'user_id'], 'uq_account_company_user');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_company_user');
    }
};

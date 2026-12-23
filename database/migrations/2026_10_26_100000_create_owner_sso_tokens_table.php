<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One-click sign-in from the Owner Portal (POST /sso/owner): every token id
 * (jti) that has been used, so the same token can never sign in twice.
 *
 *   jti        the token's id, 32 lowercase hex characters; unique, which is
 *              what refuses a replay even when two arrive at once.
 *   user_id    who it signed in; null while the sign-in is still being
 *              checked, and for a token refused after its id was taken.
 *   expires_at when the token stopped being valid. Rows a day past it are
 *              deleted the next time a token is used - an expired token is
 *              refused on its time already, so its id need not be kept.
 *
 * Written only by OwnerSsoController. Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('owner_sso_tokens')) {
            return;
        }

        Schema::create('owner_sso_tokens', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->char('jti', 32)->unique();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('expires_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_sso_tokens');
    }
};

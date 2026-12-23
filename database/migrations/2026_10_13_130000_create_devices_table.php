<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The phones a login has the app on, for push notifications (Firebase Cloud
 * Messaging). One row per phone: the FCM registration token is unique, so a
 * shared phone that signs in as somebody else moves its row to them
 * (DeviceService::register).
 *
 * The token is ASCII and compared exactly (ascii_bin): FCM tokens are
 * case-sensitive, and a case-insensitive unique key could merge two phones.
 *
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('devices')) {
            return;
        }

        Schema::create('devices', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('token', 512)->charset('ascii')->collation('ascii_bin')->unique();
            $table->string('platform', 10);
            $table->string('app_version', 32)->nullable();
            $table->dateTime('last_seen_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('devices');
    }
};

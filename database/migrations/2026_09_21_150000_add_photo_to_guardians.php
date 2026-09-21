<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A parent's photograph, set on the Parents page. Kept on the private disk
 * like every other upload and streamed after a permission check
 * (DocumentController::guardianPhoto). Resumable.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('guardians', 'photo_path')) {
            Schema::table('guardians', function (Blueprint $table) {
                $table->string('photo_disk', 30)->nullable()->after('is_primary_contact');
                $table->string('photo_path', 255)->nullable()->after('photo_disk');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('guardians', 'photo_path')) {
            Schema::table('guardians', fn (Blueprint $table) => $table->dropColumn(['photo_disk', 'photo_path']));
        }
    }
};

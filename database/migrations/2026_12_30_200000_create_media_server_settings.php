<?php

use App\Support\Lookups\LookupBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where new Gallery photos and videos are kept (owner, 2026-12-30): this
 * server, Cloudflare R2 or Cloudinary, chosen on Settings -> School details.
 *
 * The choices are a list (lookups, type `media_server`); each value's
 * `maps_to` is the behaviour the code knows. Both services keep their own
 * columns, so files already sent to one can still be deleted there after the
 * school moves to the other. The biggest photo and video the Gallery takes
 * are set here too. The secrets are encrypted by the model.
 *
 * Resumable: the table is created only if missing, the list rows are
 * insert-or-ignore.
 */
return new class extends Migration
{
    public function up(): void
    {
        LookupBackfill::seed('media_server', [
            ['local', 'This server', 'local'],
            ['r2', 'Cloudflare R2', 'r2'],
            ['cloudinary', 'Cloudinary', 'cloudinary'],
        ]);

        if (Schema::hasTable('media_server_settings')) {
            return;
        }

        Schema::create('media_server_settings', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->unique('uq_media_server_settings_school')->constrained()->cascadeOnDelete();
            $table->string('provider', 40)->default('local');
            $table->string('r2_account_id', 64)->nullable();
            $table->string('r2_bucket', 63)->nullable();
            $table->string('r2_access_key_id', 128)->nullable();
            $table->text('r2_secret')->nullable();
            $table->string('r2_public_url', 255)->nullable();
            $table->string('cloudinary_cloud_name', 80)->nullable();
            $table->string('cloudinary_api_key', 80)->nullable();
            $table->text('cloudinary_secret')->nullable();
            // The biggest photo and video the Gallery takes, in MB.
            $table->unsignedSmallInteger('photo_max_mb')->default(2);
            $table->unsignedSmallInteger('video_max_mb')->default(5);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->datetime('created_at', 3)->nullable();
            $table->datetime('updated_at', 3)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_server_settings');
    }
};

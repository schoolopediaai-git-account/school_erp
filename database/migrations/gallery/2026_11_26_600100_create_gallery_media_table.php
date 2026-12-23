<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gallery (docs/design/gallery-plan.md 2): the photos of a post, in slider
 * order (sort), or its one YouTube video.
 *
 * An image row has path and thumb_path (public disk, gallery/YYYY/MM/...)
 * and its size after the resize. A youtube row has youtube_id and the link
 * as pasted (youtube_url); its thumbnail comes from YouTube itself.
 *
 * Removing a post is a soft delete, so its media stay; the cascade only
 * matters if a post row is ever really deleted.
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    protected $connection = 'gallery';

    public function up(): void
    {
        $schema = Schema::connection('gallery');

        if ($schema->hasTable('gallery_media')) {
            return;
        }

        $schema->create('gallery_media', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('post_id')->constrained('gallery_posts', 'id', 'fk_gallery_media_post')->cascadeOnDelete();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->string('type', 10);
            $table->string('path', 255)->nullable();
            $table->string('thumb_path', 255)->nullable();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->string('youtube_id', 20)->nullable();
            $table->string('youtube_url', 500)->nullable();
            $table->datetimes();

            $table->index(['post_id', 'sort'], 'ix_gallery_media_post_sort');
        });

        DB::connection('gallery')->statement("ALTER TABLE gallery_media ADD CONSTRAINT chk_gallery_media_type CHECK (type IN ('image', 'youtube'))");
    }

    public function down(): void
    {
        Schema::connection('gallery')->dropIfExists('gallery_media');
    }
};

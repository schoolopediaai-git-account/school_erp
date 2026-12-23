<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gallery (docs/design/gallery-plan.md 2): one row per post - photos (one
 * photo, or a slider of up to 10) or one YouTube video.
 *
 * On the `gallery` connection, its own database. Nothing here points at the
 * main database: posted_by is the main database's users.id as a plain number,
 * never a foreign key across the two.
 *
 * posted_at is the date the post shows (defaults to today, can be changed);
 * the feed is newest first by it. Remove is a soft delete (deleted_at).
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    protected $connection = 'gallery';

    public function up(): void
    {
        $schema = Schema::connection('gallery');

        if ($schema->hasTable('gallery_posts')) {
            return;
        }

        $schema->create('gallery_posts', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->string('kind', 10);
            $table->text('caption')->nullable();
            $table->unsignedBigInteger('posted_by');
            $table->date('posted_at');
            $table->datetimes();
            $table->softDeletesDatetime();

            // The feed: newest first, optionally between two dates.
            $table->index(['deleted_at', 'posted_at', 'id'], 'ix_gallery_posts_feed');
        });

        DB::connection('gallery')->statement("ALTER TABLE gallery_posts ADD CONSTRAINT chk_gallery_posts_kind CHECK (kind IN ('photos', 'video'))");
    }

    public function down(): void
    {
        Schema::connection('gallery')->dropIfExists('gallery_posts');
    }
};

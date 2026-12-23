<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gallery (docs/design/gallery-plan.md 2): a user's save mark on a post.
 * Saves are private to each user; one per user and post (unique).
 *
 * user_id is the main database's users.id as a plain number, never a
 * foreign key across the two databases.
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    protected $connection = 'gallery';

    public function up(): void
    {
        $schema = Schema::connection('gallery');

        if ($schema->hasTable('gallery_saves')) {
            return;
        }

        $schema->create('gallery_saves', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('post_id')->constrained('gallery_posts', 'id', 'fk_gallery_saves_post')->cascadeOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->dateTime('saved_at');

            $table->unique(['post_id', 'user_id'], 'uq_gallery_saves_post_user');
            // "My saved posts", newest saved first.
            $table->index(['user_id', 'saved_at'], 'ix_gallery_saves_user');
        });
    }

    public function down(): void
    {
        Schema::connection('gallery')->dropIfExists('gallery_saves');
    }
};

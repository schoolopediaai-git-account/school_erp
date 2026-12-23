<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gallery: the order of the posts, set by dragging them on the website's
 * Gallery page. The feed (web and app) shows the highest position first; a
 * new post gets the next position, so it starts at the top.
 *
 * Posts already there are numbered by date (oldest 1), so the order they
 * showed in stays the same.
 *
 * Resumable: the column is added only if missing, and the numbering only
 * touches posts still at 0.
 */
return new class extends Migration
{
    protected $connection = 'gallery';

    public function up(): void
    {
        $schema = Schema::connection('gallery');

        if (! $schema->hasTable('gallery_posts')) {
            return;
        }

        if (! $schema->hasColumn('gallery_posts', 'position')) {
            $schema->table('gallery_posts', function (Blueprint $table) {
                $table->unsignedInteger('position')->default(0)->after('posted_at');
                $table->index(['deleted_at', 'position', 'id'], 'ix_gallery_posts_position');
            });
        }

        $db = DB::connection('gallery');
        $next = (int) $db->table('gallery_posts')->max('position');

        $db->table('gallery_posts')->where('position', 0)
            ->orderBy('posted_at')->orderBy('id')
            ->pluck('id')
            ->each(function ($id) use ($db, &$next) {
                $db->table('gallery_posts')->where('id', $id)->update(['position' => ++$next]);
            });
    }

    public function down(): void
    {
        $schema = Schema::connection('gallery');

        if ($schema->hasColumn('gallery_posts', 'position')) {
            $schema->table('gallery_posts', function (Blueprint $table) {
                $table->dropIndex('ix_gallery_posts_position');
                $table->dropColumn('position');
            });
        }
    }
};

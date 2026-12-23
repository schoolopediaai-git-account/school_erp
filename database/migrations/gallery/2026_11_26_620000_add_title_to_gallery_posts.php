<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gallery: an optional title on a post - the event a group of photos is
 * from, e.g. "Annual Sports Day". Shown above the description on the web
 * and in the app, and searched with it.
 *
 * Resumable: the column is added only if missing.
 */
return new class extends Migration
{
    protected $connection = 'gallery';

    public function up(): void
    {
        $schema = Schema::connection('gallery');

        if (! $schema->hasTable('gallery_posts') || $schema->hasColumn('gallery_posts', 'title')) {
            return;
        }

        $schema->table('gallery_posts', function (Blueprint $table) {
            $table->string('title', 150)->nullable()->after('kind');
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('gallery');

        if ($schema->hasColumn('gallery_posts', 'title')) {
            $schema->table('gallery_posts', fn (Blueprint $table) => $table->dropColumn('title'));
        }
    }
};

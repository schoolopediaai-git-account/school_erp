<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gallery: how long a post stays (owner, 2026-12-30). Empty is Lifetime -
 * every post already there. A date is the last day it shows; after it the
 * post is only out of the lists, never deleted.
 */
return new class extends Migration
{
    protected $connection = 'gallery';

    public function up(): void
    {
        $schema = Schema::connection('gallery');

        if ($schema->hasTable('gallery_posts') && ! $schema->hasColumn('gallery_posts', 'show_until')) {
            $schema->table('gallery_posts', fn (Blueprint $table) => $table->date('show_until')->nullable()->after('posted_at'));
        }
    }

    public function down(): void
    {
        $schema = Schema::connection('gallery');

        if ($schema->hasColumn('gallery_posts', 'show_until')) {
            $schema->table('gallery_posts', fn (Blueprint $table) => $table->dropColumn('show_until'));
        }
    }
};

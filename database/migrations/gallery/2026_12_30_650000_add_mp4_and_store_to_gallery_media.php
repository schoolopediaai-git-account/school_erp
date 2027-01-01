<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gallery (owner, 2026-12-30): an MP4 video beside YouTube, and where each
 * file is kept.
 *
 * - type gets `video`: an MP4, either uploaded (path is set) or a link to
 *   one on another site (path empty, file_url is the link).
 * - store: where path and thumb_path are - `local` (this server's public
 *   disk; every file already there), `r2` or `cloudinary`.
 * - file_url, thumb_url: the full addresses, for a file not on this server.
 *
 * Resumable: columns only if missing; the check is dropped and made again.
 */
return new class extends Migration
{
    protected $connection = 'gallery';

    public function up(): void
    {
        $schema = Schema::connection('gallery');

        foreach ([
            'store' => fn (Blueprint $t) => $t->string('store', 20)->default('local')->after('type'),
            'file_url' => fn (Blueprint $t) => $t->string('file_url', 600)->nullable()->after('thumb_path'),
            'thumb_url' => fn (Blueprint $t) => $t->string('thumb_url', 600)->nullable()->after('file_url'),
        ] as $column => $add) {
            if (! $schema->hasColumn('gallery_media', $column)) {
                $schema->table('gallery_media', $add);
            }
        }

        $this->types("'image', 'youtube', 'video'");
    }

    public function down(): void
    {
        DB::connection('gallery')->table('gallery_media')->where('type', 'video')->delete();
        $this->types("'image', 'youtube'");

        foreach (['store', 'file_url', 'thumb_url'] as $column) {
            Schema::connection('gallery')->table('gallery_media', fn (Blueprint $t) => $t->dropColumn($column));
        }
    }

    private function types(string $list): void
    {
        $db = DB::connection('gallery');

        $there = $db->selectOne(
            "SELECT COUNT(*) AS n FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'gallery_media' AND CONSTRAINT_NAME = 'chk_gallery_media_type'",
        );

        if ((int) $there->n > 0) {
            $db->statement('ALTER TABLE gallery_media DROP CONSTRAINT chk_gallery_media_type');
        }

        $db->statement("ALTER TABLE gallery_media ADD CONSTRAINT chk_gallery_media_type CHECK (type IN ({$list}))");
    }
};

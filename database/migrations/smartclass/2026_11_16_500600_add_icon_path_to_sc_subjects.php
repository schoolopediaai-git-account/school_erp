<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Smart class (docs/design/smart-class-elibrary-plan.md 3.3, E14.1): a
 * subject may have its own logo - a square WebP kept on the private disk at
 * smartclass/elibrary/subject-icons/<year>/<month>/. NULL = no logo; the
 * screens and the app then show the flat book drawn in the subject's colour.
 *
 * Resumable: the column is added only when it is not there yet.
 */
return new class extends Migration
{
    protected $connection = 'smartclass';

    public function up(): void
    {
        $schema = Schema::connection('smartclass');

        if (! $schema->hasColumn('sc_subjects', 'icon_path')) {
            $schema->table('sc_subjects', function (Blueprint $table) {
                $table->string('icon_path', 255)->nullable()->after('colour');
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection('smartclass');

        if ($schema->hasColumn('sc_subjects', 'icon_path')) {
            $schema->table('sc_subjects', fn (Blueprint $table) => $table->dropColumn('icon_path'));
        }
    }
};

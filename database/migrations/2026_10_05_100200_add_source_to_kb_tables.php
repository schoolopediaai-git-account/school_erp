<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a learned paraphrase or synonym came from: 'people' (staff picking
 * "did you mean" answers, or added by hand), 'claude' (classified by Claude
 * when the rule engine could not answer) or 'pack' (imported from another
 * school's knowledge pack). Existing rows are all 'people'.
 *
 * Resumable: each column is added only if it is missing (DDL is not
 * transactional in MySQL).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['kb_questions', 'kb_synonyms'] as $name) {
            if (! Schema::hasColumn($name, 'source')) {
                Schema::table($name, function (Blueprint $table) {
                    $table->string('source', 10)->default('people');
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['kb_questions', 'kb_synonyms'] as $name) {
            if (Schema::hasColumn($name, 'source')) {
                Schema::table($name, function (Blueprint $table) {
                    $table->dropColumn('source');
                });
            }
        }
    }
};

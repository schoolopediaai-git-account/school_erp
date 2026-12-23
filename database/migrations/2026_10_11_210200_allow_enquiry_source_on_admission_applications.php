<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An application can now start from an admission enquiry (front-desk-module.md
 * §4.4, M23-22): source ENQUIRY, beside ONLINE and OFFLINE. The CHECK is
 * replaced with one that allows it.
 *
 * Resumable: dropped only if present, added only if absent. down() puts the
 * old CHECK back, which fails while an ENQUIRY application exists - on
 * purpose: rolling back must not hide those rows.
 */
return new class extends Migration
{
    private const NAME = 'chk_admission_source';

    public function up(): void
    {
        $this->replace("source IN ('ONLINE', 'OFFLINE', 'ENQUIRY')");
    }

    public function down(): void
    {
        $this->replace("source IN ('ONLINE', 'OFFLINE')");
    }

    private function replace(string $check): void
    {
        $current = DB::table('information_schema.CHECK_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('CONSTRAINT_NAME', self::NAME)
            ->value('CHECK_CLAUSE');

        if ($current !== null && str_contains((string) $current, 'ENQUIRY') === str_contains($check, 'ENQUIRY')) {
            return;
        }

        if ($current !== null) {
            DB::statement('ALTER TABLE admission_applications DROP CONSTRAINT '.self::NAME);
        }

        DB::statement('ALTER TABLE admission_applications ADD CONSTRAINT '.self::NAME." CHECK ({$check})");
    }
};

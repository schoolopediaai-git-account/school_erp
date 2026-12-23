<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * transfer_certificates.student_id was first made ON DELETE CASCADE. MariaDB
 * took it; MySQL 8 refuses it (error 3104 / #138: "Cannot add foreign key on
 * the base column of stored column") because live_student_id is generated
 * from student_id. A TC is a legal record and a student is only ever
 * soft-deleted, so the key restricts instead.
 *
 * Runs only while the key still cascades, so it can be run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        $rule = DB::table('information_schema.REFERENTIAL_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'transfer_certificates')
            ->where('CONSTRAINT_NAME', 'transfer_certificates_student_id_foreign')
            ->value('DELETE_RULE');

        if ($rule !== 'CASCADE') {
            return;
        }

        DB::statement('ALTER TABLE transfer_certificates DROP FOREIGN KEY transfer_certificates_student_id_foreign');
        DB::statement('ALTER TABLE transfer_certificates ADD CONSTRAINT transfer_certificates_student_id_foreign FOREIGN KEY (student_id) REFERENCES students (id) ON DELETE RESTRICT');
    }

    public function down(): void
    {
        // Nothing: the cascade cannot exist on MySQL 8.
    }
};

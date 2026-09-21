<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The school's own start to an admission number - "SPH" in SPH-00001 - set on
 * School details. The five digits after it are the running count
 * (StudentService::nextAdmissionNumber). Resumable.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('schools', 'admission_prefix')) {
            Schema::table('schools', function (Blueprint $table) {
                $table->string('admission_prefix', 10)->nullable()->after('code');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('schools', 'admission_prefix')) {
            Schema::table('schools', fn (Blueprint $table) => $table->dropColumn('admission_prefix'));
        }
    }
};

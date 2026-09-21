<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The school's print header (letterhead): an image the school uploads with
 * its logo, name and address laid out as it likes. Everything printed - report
 * cards, certificates, reports - carries it at the top. Without one, the header
 * is made from the school's details.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schools', function (Blueprint $table) {
            $table->string('print_header_disk', 20)->nullable()->after('logo_path');
            $table->string('print_header_path')->nullable()->after('print_header_disk');
        });
    }

    public function down(): void
    {
        Schema::table('schools', function (Blueprint $table) {
            $table->dropColumn(['print_header_disk', 'print_header_path']);
        });
    }
};

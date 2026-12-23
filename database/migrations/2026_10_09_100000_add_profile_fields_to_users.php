<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * My profile, for a login with no person behind it.
 *
 * A member of staff keeps their mobile and photograph on the staff record, and
 * a parent on their guardian row - those are the person, and the office reads
 * them there. A super admin or an office login that was never given a staff
 * file has nowhere else to keep them, so they live on the user row:
 *
 *   - `phone`       ten digits, as everywhere else in the app (+91 is painted);
 *   - `photo_disk`  the private disk the photograph is on (UploadHandler);
 *   - `photo_path`  its path there. Null is "no photograph".
 *
 * Written to be re-run: each column is added only if it is not there yet.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'phone')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('phone', 15)->nullable()->after('email');
            });
        }

        if (! Schema::hasColumn('users', 'photo_disk')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('photo_disk', 30)->nullable()->after('phone');
            });
        }

        if (! Schema::hasColumn('users', 'photo_path')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('photo_path', 255)->nullable()->after('photo_disk');
            });
        }
    }

    public function down(): void
    {
        foreach (['photo_path', 'photo_disk', 'phone'] as $column) {
            if (Schema::hasColumn('users', $column)) {
                Schema::table('users', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};

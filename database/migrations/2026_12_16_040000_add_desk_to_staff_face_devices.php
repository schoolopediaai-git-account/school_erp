<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Face Desk computers in staff_face_devices (staff-face-desk-contract.md 1,
 * 4.1): kind phone / desktop, the desk's own key, its computer name and app
 * version, who approved it and when it last called. A desk row is not a
 * day's row, so valid_on and session_id become nullable. One row per login
 * per desk key. Resumable: each step runs only when still needed.
 */
return new class extends Migration
{
    /** @return array<string, callable(Blueprint): mixed> */
    private function columns(): array
    {
        return [
            'kind' => fn (Blueprint $t) => $t->string('kind', 10)->default('phone')->after('user_id'),
            'desk_key' => fn (Blueprint $t) => $t->string('desk_key', 64)->nullable()->after('kind'),
            'name' => fn (Blueprint $t) => $t->string('name', 100)->nullable()->after('desk_key'),
            'app_version' => fn (Blueprint $t) => $t->string('app_version', 20)->nullable()->after('name'),
            'approved_at' => fn (Blueprint $t) => $t->dateTime('approved_at')->nullable()->after('distance_m'),
            'approved_by' => fn (Blueprint $t) => $t->foreignId('approved_by')->nullable()->after('approved_at')
                ->constrained('users')->nullOnDelete(),
            'last_seen_at' => fn (Blueprint $t) => $t->dateTime('last_seen_at')->nullable()->after('approved_by'),
        ];
    }

    public function up(): void
    {
        foreach ($this->columns() as $column => $add) {
            if (! Schema::hasColumn('staff_face_devices', $column)) {
                Schema::table('staff_face_devices', fn (Blueprint $table) => $add($table));
            }
        }

        Schema::table('staff_face_devices', function (Blueprint $table) {
            $table->date('valid_on')->nullable()->change();
            $table->string('session_id', 100)->nullable()->change();
        });

        if (! Schema::hasIndex('staff_face_devices', 'uq_staff_face_devices_user_desk')) {
            Schema::table('staff_face_devices', fn (Blueprint $table) => $table->unique(['user_id', 'desk_key'], 'uq_staff_face_devices_user_desk'));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('staff_face_devices', 'uq_staff_face_devices_user_desk')) {
            Schema::table('staff_face_devices', fn (Blueprint $table) => $table->dropUnique('uq_staff_face_devices_user_desk'));
        }
        if (Schema::hasColumn('staff_face_devices', 'approved_by')) {
            Schema::table('staff_face_devices', fn (Blueprint $table) => $table->dropConstrainedForeignId('approved_by'));
        }
        foreach (['kind', 'desk_key', 'name', 'app_version', 'approved_at', 'last_seen_at'] as $column) {
            if (Schema::hasColumn('staff_face_devices', $column)) {
                Schema::table('staff_face_devices', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
        // valid_on and session_id stay nullable: desk rows may still be there.
    }
};

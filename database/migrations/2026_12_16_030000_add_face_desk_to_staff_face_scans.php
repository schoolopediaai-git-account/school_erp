<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a Face Desk scan saves besides the kiosk's columns
 * (staff-face-desk-contract.md 4.3): the Face ID it matched, the app's
 * real-face score and the blinks it counted. Resumable: each column is added
 * only when missing.
 */
return new class extends Migration
{
    /** @return array<string, callable(Blueprint): mixed> */
    private function columns(): array
    {
        return [
            'face_profile_id' => fn (Blueprint $t) => $t->foreignId('face_profile_id')->nullable()->after('staff_id')
                ->constrained('staff_face_profiles')->nullOnDelete(),
            'spoof_score' => fn (Blueprint $t) => $t->decimal('spoof_score', 5, 4)->nullable()->after('second_score'),
            'blinks' => fn (Blueprint $t) => $t->unsignedTinyInteger('blinks')->nullable()->after('live_check'),
        ];
    }

    public function up(): void
    {
        foreach ($this->columns() as $column => $add) {
            if (! Schema::hasColumn('staff_face_scans', $column)) {
                Schema::table('staff_face_scans', fn (Blueprint $table) => $add($table));
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('staff_face_scans', 'face_profile_id')) {
            Schema::table('staff_face_scans', fn (Blueprint $table) => $table->dropConstrainedForeignId('face_profile_id'));
        }
        foreach (['spoof_score', 'blinks'] as $column) {
            if (Schema::hasColumn('staff_face_scans', $column)) {
                Schema::table('staff_face_scans', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};

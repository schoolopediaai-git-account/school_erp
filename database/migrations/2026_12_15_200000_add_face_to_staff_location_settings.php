<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff face attendance on a kiosk phone (staff-face-kiosk-contract.md 2.1):
 * how staff attendance is taken (By location / By face / Both) and the face
 * boxes of the settings page. Resumable: each column is added only when it
 * is missing.
 */
return new class extends Migration
{
    /** @return array<string, callable(Blueprint): mixed> */
    private function columns(): array
    {
        return [
            'method' => fn (Blueprint $t) => $t->string('method', 10)->default('location')->after('is_enabled'),
            'face_match_threshold' => fn (Blueprint $t) => $t->decimal('face_match_threshold', 4, 3)->default(0.600),
            'face_match_margin' => fn (Blueprint $t) => $t->decimal('face_match_margin', 4, 3)->default(0.050),
            'face_live_check' => fn (Blueprint $t) => $t->boolean('face_live_check')->default(true),
            'face_repeat_minutes' => fn (Blueprint $t) => $t->unsignedInteger('face_repeat_minutes')->default(5),
            'face_out_gap_minutes' => fn (Blueprint $t) => $t->unsignedInteger('face_out_gap_minutes')->default(30),
            'keep_face_photos_days' => fn (Blueprint $t) => $t->unsignedInteger('keep_face_photos_days')->default(90),
        ];
    }

    public function up(): void
    {
        foreach ($this->columns() as $column => $add) {
            if (! Schema::hasColumn('staff_location_settings', $column)) {
                Schema::table('staff_location_settings', fn (Blueprint $table) => $add($table));
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys($this->columns()) as $column) {
            if (Schema::hasColumn('staff_location_settings', $column)) {
                Schema::table('staff_location_settings', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Face Desk's own match settings (staff-face-desk-contract.md 5): SFace
 * cosine threshold, the margin over the next Face ID, and the support a
 * second photo of the same Face ID must reach. The old kiosk columns stay
 * untouched. Resumable: each column is added only when missing.
 */
return new class extends Migration
{
    /** @return array<string, callable(Blueprint): mixed> */
    private function columns(): array
    {
        return [
            'face_desk_threshold' => fn (Blueprint $t) => $t->decimal('face_desk_threshold', 4, 3)->default(0.450),
            'face_desk_margin' => fn (Blueprint $t) => $t->decimal('face_desk_margin', 4, 3)->default(0.080),
            'face_desk_support' => fn (Blueprint $t) => $t->decimal('face_desk_support', 4, 3)->default(0.360),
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

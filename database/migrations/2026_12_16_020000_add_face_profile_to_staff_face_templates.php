<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A registered face print belongs to a Face ID (staff_face_profiles), not
 * loosely to the staff member (staff-face-desktop-plan.md 4a). Nullable: the
 * old phone kiosk's prints have none and are never matched by Face Desk.
 * Resumable: added only when missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('staff_face_templates', 'face_profile_id')) {
            return;
        }

        Schema::table('staff_face_templates', function (Blueprint $table) {
            $table->foreignId('face_profile_id')->nullable()->after('staff_id')
                ->constrained('staff_face_profiles')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('staff_face_templates', 'face_profile_id')) {
            return;
        }

        Schema::table('staff_face_templates', function (Blueprint $table) {
            $table->dropConstrainedForeignId('face_profile_id');
        });
    }
};

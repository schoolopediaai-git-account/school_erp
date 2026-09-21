<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Identity cards (M14-05): one card design for students and one for staff.
 *
 * A card is single-sided and portrait, with the photograph - so the design is
 * small: which details print under the name and in what order, the colour,
 * the validity line, who signs and their scanned signature. IdCardLayout
 * keeps `settings` to what the card knows.
 *
 * The pages are the office's: the ability to print them follows who can
 * already open the students or the staff.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('id_card_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            // STUDENT or STAFF
            $table->string('type', 10);
            $table->json('settings');
            $table->timestamps();

            $table->unique(['school_id', 'type'], 'uq_id_card_settings');
        });

        // A role the school has edited, and that can already see students or
        // staff, is given the matching card page once.
        foreach (['students.view' => 'students.id-cards', 'staff.view' => 'staff.id-cards'] as $sees => $prints) {
            $roles = DB::table('roles')
                ->whereNotNull('abilities_configured_at')
                ->whereIn('id', DB::table('role_abilities')->where('ability', $sees)->select('role_id'))
                ->pluck('id');

            foreach ($roles as $roleId) {
                DB::table('role_abilities')->insertOrIgnore([
                    'role_id' => $roleId, 'ability' => $prints, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')->whereIn('ability', ['students.id-cards', 'staff.id-cards'])->delete();
        Schema::dropIfExists('id_card_settings');
    }
};

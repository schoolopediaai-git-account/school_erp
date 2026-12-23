<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Smart class -> Games settings (docs/design/smart-class-games-plan.md 7a,
 * 7 Q10): one row in the main database, apart from the E-library's - the
 * biggest game zip that may be uploaded, in MB (default 2). Read and saved
 * through App\Support\SmartClass\GameSettings (Settings -> Games settings).
 *
 * The row is made here, and again by GameSetting::current() if it is ever
 * missing.
 *
 * Resumable: the table is created only if missing, the row only if none.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('game_settings')) {
            Schema::create('game_settings', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->unsignedSmallInteger('max_game_mb')->default(2);
                $table->foreignId('updated_by')->nullable()->constrained('users', 'id', 'fk_game_settings_updated_by')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! DB::table('game_settings')->exists()) {
            DB::table('game_settings')->insert(['max_game_mb' => 2, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('game_settings');
    }
};

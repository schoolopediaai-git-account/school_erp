<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Smart class -> Games (docs/design/smart-class-games-plan.md 8.1, 9.1): one
 * row per finished play of a game by a student, for the Game report.
 *
 * student_id is the main database's students.id and user_id the login that
 * played (a parent playing as the child), both plain numbers - no foreign key
 * across databases. game_id has a foreign key with no cascade: a removed game
 * is a soft delete, and its plays stay in the report.
 *
 * score and max_score are what the game sent (null when it sent none), stars
 * 0 to 5. started_at is when play began (SchoolGame.start), when known;
 * finished_at when the game called SchoolGame.finish.
 *
 * Resumable: the table is created only if missing.
 */
return new class extends Migration
{
    protected $connection = 'smartclass';

    public function up(): void
    {
        $schema = Schema::connection('smartclass');

        if ($schema->hasTable('sc_game_plays')) {
            return;
        }

        $schema->create('sc_game_plays', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('game_id')->constrained('sc_games', 'id', 'fk_sc_game_plays_game');
            $table->unsignedBigInteger('student_id');
            $table->unsignedBigInteger('user_id');
            $table->decimal('score', 8, 2)->nullable();
            $table->decimal('max_score', 8, 2)->nullable();
            $table->unsignedTinyInteger('stars')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('finished_at');
            $table->dateTime('created_at')->nullable();

            // A student's plays (the report row and its history drawer).
            $table->index(['student_id', 'game_id'], 'ix_sc_game_plays_student');
            // A game's plays over a date range.
            $table->index(['game_id', 'finished_at'], 'ix_sc_game_plays_game');
        });
    }

    public function down(): void
    {
        Schema::connection('smartclass')->dropIfExists('sc_game_plays');
    }
};

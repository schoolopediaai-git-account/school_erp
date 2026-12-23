<?php

use App\Support\Lookups\LookupBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The chatbot's learning step can use another AI provider than Claude:
 * OpenRouter, for its free models (owner, 2026-10-05), chosen by the super
 * admin.
 *
 * The providers are a list (lookups, type `ai_provider`), not options typed
 * into a screen; each value's `maps_to` is the built-in behaviour the code
 * branches on (`claude`, `openrouter` - App\Services\Chatbot\Ai\
 * ClassifierDrivers). chatbot_settings.provider holds the chosen value's
 * code. The Claude key and model keep their columns; OpenRouter gets its
 * own (key encrypted like the Claude one). Every call records the provider.
 *
 * Resumable: each column is added only if missing, and the list rows are
 * insert-or-ignore.
 */
return new class extends Migration
{
    public function up(): void
    {
        LookupBackfill::seed('ai_provider', [
            ['claude', 'Claude (Anthropic)', 'claude'],
            ['openrouter', 'OpenRouter', 'openrouter'],
        ]);

        if (! Schema::hasColumn('chatbot_settings', 'provider')) {
            Schema::table('chatbot_settings', function (Blueprint $table) {
                $table->string('provider', 40)->default('claude')->after('ai_enabled');
            });
        }

        if (! Schema::hasColumn('chatbot_settings', 'openrouter_api_key')) {
            Schema::table('chatbot_settings', function (Blueprint $table) {
                $table->text('openrouter_api_key')->nullable()->after('model');
            });
        }

        if (! Schema::hasColumn('chatbot_settings', 'openrouter_model')) {
            Schema::table('chatbot_settings', function (Blueprint $table) {
                $table->string('openrouter_model', 120)->nullable()->after('openrouter_api_key');
            });
        }

        if (! Schema::hasColumn('chatbot_ai_calls', 'provider')) {
            Schema::table('chatbot_ai_calls', function (Blueprint $table) {
                $table->string('provider', 40)->default('claude')->after('user_id');
            });
        }
    }

    public function down(): void
    {
        foreach (['chatbot_settings' => ['provider', 'openrouter_api_key', 'openrouter_model'], 'chatbot_ai_calls' => ['provider']] as $table => $columns) {
            foreach ($columns as $column) {
                if (Schema::hasColumn($table, $column)) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropColumn($column));
                }
            }
        }
    }
};

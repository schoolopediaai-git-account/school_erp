<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the office can do to one login short of deleting it.
 *
 * - **Blocked**: nobody signs in with it, anywhere, until it is unblocked -
 *   somebody on a notice period, a suspension, a lost phone. The account,
 *   its tasks and its history stay. blocked_at is the flag; the reason and
 *   who did it are there for whoever asks later.
 * - **Where from**: the website and the phone app, separately. A driver may
 *   need only the app; an office login may need only the website.
 * - **user_abilities**: this one person's pages and actions, where they differ
 *   from their role's. granted = 1 adds one the role lacks, 0 takes away one
 *   it has. A row that agrees with the role is never kept, so an empty table
 *   means "exactly the role".
 *
 * Written to be re-run: each step checks whether it already happened.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'blocked_at')) {
            Schema::table('users', function (Blueprint $table) {
                $table->timestamp('blocked_at')->nullable()->after('role_id');
                $table->string('blocked_reason', 255)->nullable()->after('blocked_at');
                $table->foreignId('blocked_by')->nullable()->after('blocked_reason')
                    ->constrained('users')->nullOnDelete();
                $table->boolean('web_access')->default(true)->after('blocked_by');
                $table->boolean('app_access')->default(true)->after('web_access');
            });
        }

        if (! Schema::hasTable('user_abilities')) {
            Schema::create('user_abilities', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                // The same name the sidebar entry, the route and the API token carry.
                $table->string('ability', 80);
                $table->boolean('granted');
                $table->timestamps();

                $table->unique(['user_id', 'ability'], 'uq_user_ability');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_abilities');

        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('blocked_by');
            $table->dropColumn(['blocked_at', 'blocked_reason', 'web_access', 'app_access']);
        });
    }
};

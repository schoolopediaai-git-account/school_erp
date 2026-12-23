<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Notice templates are gone (owner, 2026-12-06): the page, its menu item, the
| "Use a template" pick on the Notice board and on Fee defaulters, and the
| notices.templates permission. This drops what 2026_12_03_200000 made and
| the ticks and menu position left behind. Live: database/remove-notice-
| templates-update.sql does the same.
*/
return new class extends Migration
{
    public function up(): void
    {
        foreach (['role_abilities', 'user_abilities'] as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->where('ability', 'like', 'notices.templates%')->delete();
            }
        }

        if (Schema::hasTable('menu_orders')) {
            DB::table('menu_orders')->where('item_key', 'communication.notice-templates')->delete();
        }

        Schema::dropIfExists('notice_templates');
    }

    public function down(): void
    {
        // Nothing to bring back: the feature is removed for good.
    }
};

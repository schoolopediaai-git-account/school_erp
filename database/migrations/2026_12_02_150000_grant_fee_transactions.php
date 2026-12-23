<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Reports -> Fee transactions has its own permission, and its own Delete
 * (owner, 2026-12-02). A role already edited on Settings -> Permissions does
 * not follow the defaults: one that reads Fee dues gets the page; an admin or
 * principal gets the page and Delete. Running it again adds nothing twice.
 */
return new class extends Migration
{
    private const PAGE = 'reports.fees.transactions';

    public function up(): void
    {
        $edited = fn () => DB::table('roles')->whereNull('deleted_at')->whereNotNull('abilities_configured_at');
        $give = fn ($ids, string $ability) => collect($ids)->each(fn ($id) => DB::table('role_abilities')
            ->insertOrIgnore(['role_id' => $id, 'ability' => $ability, 'created_at' => now(), 'updated_at' => now()]));

        $heads = $edited()->whereIn('code', ['admin', 'principal'])->pluck('id');
        $readers = $edited()->whereIn('id', DB::table('role_abilities')->where('ability', 'fees.dues')->select('role_id'))->pluck('id');

        $give($readers->merge($heads)->unique(), self::PAGE);
        $give($heads, self::PAGE.':delete');
    }

    public function down(): void
    {
        foreach (['role_abilities', 'user_abilities'] as $table) {
            DB::table($table)->whereIn('ability', [self::PAGE, self::PAGE.':delete'])->delete();
        }
    }
};

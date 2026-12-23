<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Reports -> Fee dues report and Fee defaulters report have a permission each
 * (owner, 2026-12-03). A role already edited on Settings -> Permissions does
 * not follow the defaults: one that reads Fee dues gets both, so do an edited
 * admin and principal. A person's own tick on Fee dues is copied as it is.
 * Running it again adds nothing twice.
 */
return new class extends Migration
{
    private const PAGES = ['reports.fees.dues', 'reports.fees.defaulters'];

    public function up(): void
    {
        $readers = DB::table('role_abilities')->where('ability', 'fees.dues')->pluck('role_id');
        $roles = DB::table('roles')->whereNull('deleted_at')->whereNotNull('abilities_configured_at')
            ->where(fn ($q) => $q->whereIn('code', ['admin', 'principal'])->orWhereIn('id', $readers))
            ->pluck('id');
        $people = DB::table('user_abilities')->where('ability', 'fees.dues')->get(['user_id', 'granted']);

        foreach (self::PAGES as $page) {
            foreach ($roles as $id) {
                DB::table('role_abilities')->insertOrIgnore(['role_id' => $id, 'ability' => $page, 'created_at' => now(), 'updated_at' => now()]);
            }
            foreach ($people as $p) {
                DB::table('user_abilities')->insertOrIgnore(['user_id' => $p->user_id, 'ability' => $page, 'granted' => $p->granted, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        foreach (['role_abilities', 'user_abilities'] as $table) {
            DB::table($table)->whereIn('ability', self::PAGES)->delete();
        }
    }
};

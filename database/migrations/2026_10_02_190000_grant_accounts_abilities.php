<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * accounts.view is split into the module's abilities (M10-36). A role the
 * school has already edited on Settings -> Permissions no longer follows the
 * shipped defaults, so it is given the new ones here once - the same roles
 * the defaults give them to (Abilities::DEFAULTS). Roles not yet edited read
 * the defaults and need nothing.
 */
return new class extends Migration
{
    private const ACCOUNTANT = [
        'accounts.view', 'accounts.entry', 'accounts.approve', 'accounts.journal', 'accounts.bank',
        'accounts.reports', 'accounts.settings', 'accounts.analysis', 'accounts.vendors',
    ];

    /** @return array<string, list<string>> */
    private function grants(): array
    {
        return [
            'admin' => [...self::ACCOUNTANT, 'accounts.lock'],
            'principal' => [...self::ACCOUNTANT, 'accounts.lock'],
            'accountant' => self::ACCOUNTANT,
            'clerk' => ['accounts.entry'],
        ];
    }

    public function up(): void
    {
        foreach ($this->grants() as $code => $abilities) {
            $roleId = DB::table('roles')->where('code', $code)->whereNotNull('abilities_configured_at')->value('id');

            if ($roleId === null) {
                continue;
            }

            foreach ($abilities as $ability) {
                DB::table('role_abilities')->insertOrIgnore([
                    'role_id' => $roleId,
                    'ability' => $ability,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('role_abilities')
            ->whereIn('ability', ['accounts.entry', 'accounts.approve', 'accounts.journal', 'accounts.bank', 'accounts.reports', 'accounts.settings', 'accounts.analysis', 'accounts.vendors', 'accounts.lock'])
            ->delete();
    }
};

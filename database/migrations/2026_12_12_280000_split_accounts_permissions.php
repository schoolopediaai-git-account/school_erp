<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Accounts, one tick per page (owner, 2026-12-12): every voucher type,
 * master, report, banking tab and setup page is its own tick with its own
 * Add, Edit and Delete (Support\Access\AccountsAbilities).
 *
 * Nobody's access changes (owner: "jaisa hai waisa rahe"): every role the
 * school has edited, and every person's own tick on Login access, that held
 * one of the old broad ticks is given each new tick it covered, the same way
 * round (given or taken away). The old broad ticks that are no longer ticked
 * (accounts.view, .entry, .journal, .reports, .bank) are then removed: a
 * person holds them while they hold any page they covered.
 *
 * The map is written out here, not read from the code, so this migration
 * does the same thing whenever it runs. The live copy is
 * database/update-1.42.0-to-1.42.1.sql.
 */
return new class extends Migration
{
    private const MAP = [
        'accounts.view' => [
            'accounts.gateway',
            'accounts.dashboard',
            'accounts.daybook',
            'accounts.ledgers',
            'accounts.bank-accounts',
            'accounts.assets',
            'accounts.yearend',
        ],
        'accounts.entry' => [
            'accounts.voucher.payment',
            'accounts.voucher.payment:add',
            'accounts.voucher.receipt',
            'accounts.voucher.receipt:add',
            'accounts.voucher.contra',
            'accounts.voucher.contra:add',
            'accounts.donations',
            'accounts.donations:add',
            'accounts.recurring',
            'accounts.recurring:add',
            'accounts.recurring:edit',
            'accounts.recurring:delete',
        ],
        'accounts.journal' => [
            'accounts.voucher.journal',
            'accounts.voucher.journal:add',
            'accounts.voucher.journal:edit',
            'accounts.voucher.journal:delete',
            'accounts.voucher.sales',
            'accounts.voucher.sales:add',
            'accounts.voucher.sales:edit',
            'accounts.voucher.sales:delete',
            'accounts.voucher.purchase',
            'accounts.voucher.purchase:add',
            'accounts.voucher.purchase:edit',
            'accounts.voucher.purchase:delete',
            'accounts.voucher.debit-note',
            'accounts.voucher.debit-note:add',
            'accounts.voucher.debit-note:edit',
            'accounts.voucher.debit-note:delete',
            'accounts.voucher.credit-note',
            'accounts.voucher.credit-note:add',
            'accounts.voucher.credit-note:edit',
            'accounts.voucher.credit-note:delete',
            'accounts.voucher.payment:edit',
            'accounts.voucher.receipt:edit',
            'accounts.voucher.contra:edit',
            'accounts.voucher.payment:delete',
            'accounts.voucher.receipt:delete',
            'accounts.voucher.contra:delete',
            'accounts.opening-balances',
            'accounts.opening-balances:edit',
            'accounts.opening-balances:delete',
            'accounts.opening-bills',
            'accounts.opening-bills:edit',
            'accounts.assets:add',
            'accounts.assets:edit',
            'accounts.assets:delete',
        ],
        'accounts.reports' => [
            'accounts.report.balance',
            'accounts.report.income',
            'accounts.report.trial',
            'accounts.report.group',
            'accounts.report.cash',
            'accounts.report.bank',
            'accounts.report.ledger',
            'accounts.report.columnar',
            'accounts.report.receipts',
            'accounts.report.payables',
            'accounts.report.receivables',
            'accounts.report.cashflow',
            'accounts.report.fundsflow',
            'accounts.report.ratios',
            'accounts.report.monthly',
            'accounts.report.expense',
            'accounts.report.budget-actual',
            'accounts.report.consolidated',
        ],
        'accounts.bank' => [
            'accounts.bank.cash-closing',
            'accounts.bank.cash-closing:edit',
            'accounts.bank.petty',
            'accounts.bank.petty:edit',
            'accounts.bank.cheques',
            'accounts.bank.cheques:edit',
            'accounts.bank.reconcile',
            'accounts.bank.reconcile:edit',
        ],
        'accounts.vendors' => [
            'accounts.vendors',
            'accounts.vendors:add',
            'accounts.vendors:edit',
            'accounts.vendors:delete',
            'accounts.supplier-bill',
            'accounts.supplier-bill:add',
        ],
        'accounts.settings' => [
            'accounts.settings',
            'accounts.settings:edit',
            'accounts.ledgers',
            'accounts.ledgers:add',
            'accounts.ledgers:edit',
            'accounts.ledgers:delete',
            'accounts.bank-accounts:edit',
            'accounts.budgets',
            'accounts.budgets:edit',
        ],
        'accounts.companies' => [
            'accounts.companies',
            'accounts.companies:edit',
        ],
    ];

    private const DERIVED = ['accounts.view', 'accounts.entry', 'accounts.journal', 'accounts.reports', 'accounts.bank'];

    public function up(): void
    {
        $now = now();

        foreach (self::MAP as $old => $new) {
            foreach (DB::table('role_abilities')->where('ability', $old)->pluck('role_id') as $roleId) {
                DB::table('role_abilities')->insertOrIgnore(array_map(
                    fn (string $ability) => ['role_id' => $roleId, 'ability' => $ability, 'created_at' => $now, 'updated_at' => $now],
                    $new,
                ));
            }

            foreach (DB::table('user_abilities')->where('ability', $old)->get(['user_id', 'granted']) as $row) {
                DB::table('user_abilities')->insertOrIgnore(array_map(
                    fn (string $ability) => ['user_id' => $row->user_id, 'ability' => $ability, 'granted' => $row->granted, 'created_at' => $now, 'updated_at' => $now],
                    $new,
                ));
            }
        }

        DB::table('role_abilities')->whereIn('ability', self::DERIVED)->delete();
        DB::table('user_abilities')->whereIn('ability', self::DERIVED)->delete();
    }

    public function down(): void
    {
        // The old broad ticks come back for whoever holds a page they covered;
        // the new ticks stay (they are harmless to the old code).
        $now = now();

        foreach (self::MAP as $old => $new) {
            if (! in_array($old, self::DERIVED, true)) {
                continue;
            }

            foreach (DB::table('role_abilities')->whereIn('ability', $new)->distinct()->pluck('role_id') as $roleId) {
                DB::table('role_abilities')->insertOrIgnore(['role_id' => $roleId, 'ability' => $old, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }
};

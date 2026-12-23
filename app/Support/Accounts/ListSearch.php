<?php

namespace App\Support\Accounts;

use App\Models\Accounts\Voucher;

/**
 * The search box on the Accounts lists: one way to read what was typed.
 *
 * A term is matched as text (LIKE, with % and _ taken literally) and, when it
 * reads as an amount ("4500", "4,500", "4500.50"), also as an exact figure.
 * Voucher::scopeSearch reads a term the same way.
 */
final class ListSearch
{
    public static function clean(?string $term): string
    {
        return trim((string) $term);
    }

    /** The LIKE pattern for a term, its wildcards escaped. */
    public static function like(string $term): string
    {
        return '%'.addcslashes($term, '%_\\').'%';
    }

    /** The term as an amount with two decimals, or null when it is not one. */
    public static function amount(string $term): ?string
    {
        if (! preg_match('/^\d[\d,]*(\.\d{1,2})?$/', $term)) {
            return null;
        }

        return bcadd(str_replace(',', '', $term), '0', 2);
    }

    /** Whether any of the texts has the term in it, ignoring case. */
    public static function textHas(string $term, ?string ...$texts): bool
    {
        foreach ($texts as $text) {
            if ($text !== null && $text !== '' && mb_stripos($text, $term) !== false) {
                return true;
            }
        }

        return false;
    }

    /** Whether any of the figures equals the typed amount (null amount = never). */
    public static function amountIs(?string $amount, string|int|float|null ...$figures): bool
    {
        if ($amount === null) {
            return false;
        }

        foreach ($figures as $figure) {
            if ($figure !== null && is_numeric($figure) && bccomp(bcadd((string) $figure, '0', 2), $amount, 2) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Which of these vouchers match the term (Voucher::scopeSearch: number,
     * narration, party, a line's narration or ledger, the total).
     *
     * @param  array<int, int|null>  $voucherIds
     * @return array<int, true> voucher id => true
     */
    public static function matchingVouchers(array $voucherIds, string $term): array
    {
        $ids = array_values(array_unique(array_filter($voucherIds, fn ($id) => $id !== null)));

        if ($ids === [] || $term === '') {
            return [];
        }

        return array_fill_keys(
            Voucher::query()->whereKey($ids)->search($term)->pluck('id')->map(fn ($id) => (int) $id)->all(),
            true,
        );
    }
}

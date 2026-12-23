<?php

namespace App\Models\Accounts;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\HasLookups;
use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An account the school posts to (M10-02): Cash, SBI Current A/c, Tuition
 * fee, Electricity, a vendor.
 *
 * It holds no balance - that is the sum of its voucher lines
 * (Services\Accounts\LedgerBalanceService). Code finds the ledgers it depends
 * on by `system_key`, never by name (ChartOfAccountsService).
 *
 * A bank ledger's bank is a row of the Banks list: `bank_code` reads and
 * writes `bank_id` (HasLookups, ADR-017), and its name is the list's.
 *
 * @property int $id
 * @property int $account_group_id
 * @property string $name
 * @property string $kind
 * @property ?string $system_key
 * @property bool $is_active
 * @property ?int $bank_id
 * @property ?string $account_no
 * @property ?string $ifsc
 * @property ?string $branch
 */
class Ledger extends Model
{
    use BelongsToCompany, BelongsToSchool, HasLookups, RecordsActivity, SoftDeletesKeepingKeys;

    public const CASH = 'cash';

    public const BANK = 'bank';

    /** A vendor, a donor - somebody money is owed to or by. */
    public const PARTY = 'party';

    public const GENERAL = 'general';

    public const KINDS = [self::CASH, self::BANK, self::PARTY, self::GENERAL];

    protected bool $keepsKeysAlive = true;

    protected $guarded = [];

    /** @return array<string, array{0: string, 1: string}> */
    public static function lookupAttributes(): array
    {
        return ['bank_code' => ['bank', 'bank_id']];
    }

    /** The bank's name from the Banks list - never stored text. */
    public function bankName(): ?string
    {
        return $this->lookupLabel('bank_code');
    }

    /**
     * How a cash or bank ledger reads in a "which account" dropdown: a bank
     * account with its bank and the last four digits, so two accounts in
     * one bank are told apart - "School A/c · HDFC Bank · ••1234".
     */
    public function moneyLabel(): string
    {
        if ($this->kind !== self::BANK) {
            return $this->name;
        }

        $digits = preg_replace('/\D/', '', (string) $this->account_no);
        $parts = array_filter([
            $this->name,
            ($bank = $this->bankName()) !== null && ! str_contains(mb_strtolower($this->name), mb_strtolower($bank)) ? $bank : null,
            $digits !== '' && ! str_contains($this->name, substr($digits, -4)) ? '••'.substr($digits, -4) : null,
        ]);

        return implode(' · ', $parts);
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** @return BelongsTo<AccountGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(AccountGroup::class, 'account_group_id');
    }

    /** @return HasMany<VoucherLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(VoucherLine::class);
    }

    /** Cash and bank: the ledgers money is paid from or received into. */
    public function isMoney(): bool
    {
        return in_array($this->kind, [self::CASH, self::BANK], true);
    }

    /** @param Builder<Ledger> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * Ledgers whose group has this nature - 'expense' for an expense type
     * dropdown, 'income' for an income type.
     *
     * @param  Builder<Ledger>  $query
     */
    public function scopeOfNature(Builder $query, string ...$natures): void
    {
        $query->whereHas('group', fn (Builder $g) => $g->whereIn('nature', $natures));
    }

    /**
     * @param  Builder<Ledger>  $query
     */
    public function scopeOfKind(Builder $query, string ...$kinds): void
    {
        $query->whereIn('kind', $kinds);
    }
}

<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\HasLookups;
use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What the school charges for (M08-02): Tuition, Admission, Transport.
 *
 * A head is the unit every later question is asked about - what was collected
 * under it, what is owed on it, which account it posts to. The legacy ERP had
 * no such unit, which is why it could never answer "how much of this year's
 * collection was transport".
 *
 * Written only through FeeStructureService.
 */
class FeeHead extends Model
{
    use BelongsToSchool, HasLookups, RecordsActivity, SoftDeletesKeepingKeys;

    /** Its unique code or name carries `alive`, so a removed row frees it. */
    protected bool $keepsKeysAlive = true;

    protected $guarded = [];

    /** @return array<string, array{0: string, 1: string}> */
    public static function lookupAttributes(): array
    {
        return [
            'kind_code' => ['fee_head_kind', 'kind_id'],
            'applies_to_code' => ['fee_applies_to', 'applies_to_id'],
            // For one board's students only; null = every board (owner, 2026-12-08).
            'board_code' => ['board', 'board_id'],
        ];
    }

    /**
     * Who the head is charged to, as a behaviour billing can branch on - the
     * school's own label for it lives on the lookup (ADR-017).
     *
     * @return array<string, string>
     */
    public static function lookupBehaviourColumns(): array
    {
        return ['applies_to_code' => 'applies_to'];
    }

    /** @return array<string, string> */
    public static function lookupBehaviourDefaults(): array
    {
        return ['applies_to_code' => self::FOR_EVERYONE];
    }

    /** Charged to every student on the price list. */
    public const FOR_EVERYONE = 'ALL';

    /**
     * `system_key` of the head a library fine is billed on (L-20). The school
     * may rename the head; the key never changes.
     */
    public const SYSTEM_LIBRARY_FINE = 'library_fine';

    /** A head the system charges to by itself, kept off the pricing screens. */
    public function isSystem(): bool
    {
        return $this->system_key !== null;
    }

    /**
     * The heads a school prices and assigns - every head but the system's own.
     *
     * @param  Builder<FeeHead>  $query
     */
    public function scopeChargeable(Builder $query): void
    {
        $query->whereNull($query->qualifyColumn('system_key'));
    }

    /**
     * The short code a name makes: "Tuition fee" is TUITION_FEE, "CLASS (I-V)"
     * is CLASS_I_V. Nobody types it - reports name the head by it.
     */
    public static function codeFor(string $name): string
    {
        $code = trim((string) preg_replace('/[^A-Z0-9]+/', '_', strtoupper(trim($name))), '_');

        return rtrim(substr($code, 0, 20), '_');
    }

    /** Charged only to a student admitted in the session being billed. */
    public const FOR_NEW_ADMISSIONS = 'NEW';

    /** Charged only to a student who was already on the roll before it. */
    public const FOR_CONTINUING = 'CONTINUING';

    /**
     * Charged only to the students picked by hand on its row in Fee setup
     * (owner, 2026-10-13) - transport, hostel, bus. Never given by class:
     * not by "Give class fees", not on admission, not by the fee sheet.
     */
    public const FOR_CHOSEN = 'CHOSEN';

    /** Is this head for chosen students only - picked by hand, never given by class? */
    public function isForChosen(): bool
    {
        return ($this->applies_to ?? self::FOR_EVERYONE) === self::FOR_CHOSEN;
    }

    /**
     * A head's name as two heads are compared by (owner, 2026-10-13): case
     * and runs of spaces do not count, so "tuition  fee" is "Tuition Fee".
     * The fee sheet import matches a column to a head by it, which is why a
     * school cannot have two active heads with the same one.
     */
    public static function matchName(string $name): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim($name)) ?? '');
    }

    /**
     * Has anybody, in any session, been billed on this head? Its plan is then
     * fixed - moving it would re-split instalments parents hold receipts
     * against - but its name can still change.
     */
    public function isBilled(): bool
    {
        return $this->exists && FeeDemand::query()->where('fee_head_id', $this->id)->exists();
    }

    /** Does this head fall on a student who is, or is not, new this session? */
    /**
     * Who pays this head, in the words of the "Who pays" list (Settings ->
     * Lists, fee_applies_to) - read by the head's applies_to_id, never typed
     * in code (owner, 2026-11-18: "id ke hisabse link karo hardcoded text
     * nehi hona chahiye"). Null for a head every student pays, unless
     * $everyone asks for that name too.
     */
    public function whoPaysLabel(bool $everyone = false): ?string
    {
        if (! $everyone && ($this->applies_to ?? self::FOR_EVERYONE) === self::FOR_EVERYONE) {
            return null;
        }

        return $this->lookupLabel('applies_to_code');
    }

    /**
     * Is this head billed to $student? New or continuing (applies_to), and -
     * for a head kept to one board, a CBSE registration fee - studying under
     * that board (owner, 2026-12-08: "only cbse board wale student ke liye").
     * A student with no board is not on that board. With no student (a
     * figure quoted before anybody is picked) the board is not asked.
     */
    public function appliesTo(bool $isNewAdmission, ?Student $student = null): bool
    {
        if ($student !== null && ! $this->forBoard($student->board_id === null ? null : (int) $student->board_id)) {
            return false;
        }

        return match ($this->applies_to ?? self::FOR_EVERYONE) {
            self::FOR_NEW_ADMISSIONS => $isNewAdmission,
            self::FOR_CONTINUING => ! $isNewAdmission,
            // Whoever was picked for it pays it, new or not.
            self::FOR_CHOSEN => true,
            default => true,
        };
    }

    /** Is this head for students of the board with id $boardId? A head for every board is. */
    public function forBoard(?int $boardId): bool
    {
        return $this->board_id === null || ($boardId !== null && (int) $this->board_id === $boardId);
    }

    /** "CBSE students only", or null for a head every board pays. */
    public function boardLabel(): ?string
    {
        $board = $this->lookupLabel('board_code');

        return $board === null ? null : __(':board students only', ['board' => $board]);
    }

    /** Who pays and which board, for a head's heading: "New admissions only, CBSE students only"; null for everyone. */
    public function forWhomLabel(): ?string
    {
        $for = array_filter([$this->whoPaysLabel(), $this->boardLabel()]);

        return $for === [] ? null : implode(', ', $for);
    }

    protected function casts(): array
    {
        return [
            'board_id' => 'integer',
            'is_refundable' => 'boolean',
            'charge_once' => 'boolean',
            // A year's worth, or the one-time amount of a charge-once head.
            'amount' => 'decimal:2',
            // The plan whose dates it falls due on; null until one is chosen.
            'fee_plan_id' => 'integer',
            // The fee chart it is drawn on; null = every chart (FeeChartService).
            'fee_chart_id' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Lookup, $this> */
    public function kind(): BelongsTo
    {
        return $this->belongsTo(Lookup::class, 'kind_id');
    }

    /** @return BelongsTo<FeePlan, $this> the instalment plan it falls due on */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(FeePlan::class, 'fee_plan_id');
    }

    /** @return BelongsTo<FeeChart, $this> the one fee chart it shows on; null = every chart */
    public function chart(): BelongsTo
    {
        return $this->belongsTo(FeeChart::class, 'fee_chart_id');
    }

    /** @return HasMany<FeeStructureLine, $this> every price list naming it */
    public function lines(): HasMany
    {
        return $this->hasMany(FeeStructureLine::class);
    }
}

<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\BelongsToSession;
use Illuminate\Database\Eloquent\Model;

/**
 * The school's RTE claim on the government for one academic session
 * (design §5.10 part 3).
 *
 * Phase 1 holds only its status, always `draft`: who is on it and for how
 * much is read live from the fee ledger's rte_transfer entries
 * (RteClaimService). The next phase moves it on - submitted with a portal
 * reference, sanctioned, received, closed.
 *
 * Written only through RteService.
 */
class RteClaim extends Model
{
    use BelongsToSchool, BelongsToSession;

    public const DRAFT = 'draft';

    public const SUBMITTED = 'submitted';

    public const SANCTIONED = 'sanctioned';

    public const RECEIVED = 'received';

    public const CLOSED = 'closed';

    public const STATUSES = [self::DRAFT, self::SUBMITTED, self::SANCTIONED, self::RECEIVED, self::CLOSED];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'submitted_on' => 'date',
            'sanctioned_amount' => 'decimal:2',
        ];
    }

    /** "Draft", "Submitted" - what the screen and the export call it. */
    public function statusLabel(): string
    {
        return match ($this->status) {
            self::SUBMITTED => __('Submitted'),
            self::SANCTIONED => __('Sanctioned'),
            self::RECEIVED => __('Received'),
            self::CLOSED => __('Closed'),
            default => __('Draft'),
        };
    }

    /**
     * The status line on RTE claims: "Submitted on 12 Nov 2026 · ref ABC",
     * or just the status when the claim was never sent.
     */
    public function statusLine(): string
    {
        if ($this->status === self::SUBMITTED && $this->submitted_on !== null) {
            $line = __('Submitted on :date', ['date' => $this->submitted_on->format('d M Y')]);

            return $this->portal_ref ? $line.' · '.__('ref :ref', ['ref' => $this->portal_ref]) : $line;
        }

        return $this->statusLabel();
    }
}

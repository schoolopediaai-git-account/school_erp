<?php

namespace App\Http\Resources\Accounts;

use App\Models\Accounts\Voucher;
use App\Models\Accounts\VoucherLine;
use App\Support\Content\Words;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A voucher as the books know it (M10-08). Amounts are two-decimal strings,
 * never floats, so a client adds them exactly. The lines come only on the
 * single-voucher read; the day book list carries the voucher alone.
 *
 * @mixin Voucher
 */
class VoucherResource extends JsonResource
{
    /** Type code => what the books call it. */
    #[Words]
    public const TYPE_LABELS = [
        Voucher::RECEIPT => 'Receipt',
        Voucher::PAYMENT => 'Payment',
        Voucher::CONTRA => 'Contra',
        Voucher::JOURNAL => 'Journal',
        Voucher::PURCHASE => 'Purchase',
        Voucher::SALES => 'Sales',
        Voucher::DEBIT_NOTE => 'Debit Note',
        Voucher::CREDIT_NOTE => 'Credit Note',
    ];

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $user = fn (?object $u) => $u === null ? null : ['id' => $u->id, 'name' => $u->name];

        return [
            'id' => $this->id,
            'number' => $this->number,
            'type' => $this->type,
            'type_label' => __(self::TYPE_LABELS[$this->type] ?? $this->type),
            'date' => $this->voucher_date->toDateString(),
            'status' => $this->status,
            'narration' => $this->narration,
            'amount' => (string) $this->total_amount,
            'party' => $this->whenLoaded('party', fn () => $this->party ? ['id' => $this->party->id, 'name' => $this->party->name] : null),
            'source_type' => $this->getAttribute('source_type'),
            'reversal_of_id' => $this->reversal_of_id,
            'reversed_by' => $this->whenLoaded('reversal', fn () => $this->reversal ? ['id' => $this->reversal->id, 'number' => $this->reversal->number] : null),
            'created_by' => $this->whenLoaded('creator', fn () => $user($this->creator)),
            'approved_by' => $this->whenLoaded('approver', fn () => $user($this->approver)),
            'approved_at' => $this->getAttribute('approved_at')?->toIso8601String(),
            'cancelled' => $this->getAttribute('cancelled_at') === null ? null : [
                'at' => $this->getAttribute('cancelled_at')->toIso8601String(),
                'reason' => $this->getAttribute('cancel_reason'),
            ],
            'lines' => $this->whenLoaded('lines', fn () => $this->lines->map(fn (VoucherLine $line) => [
                'ledger' => ['id' => $line->ledger_id, 'name' => $line->ledger?->name],
                'debit' => (string) $line->getAttribute('debit_amount'),
                'credit' => (string) $line->getAttribute('credit_amount'),
                'narration' => $line->getAttribute('narration'),
            ])->values()->all()),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}

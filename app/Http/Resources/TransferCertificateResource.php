<?php

namespace App\Http\Resources;

use App\Models\TransferCertificate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One transfer certificate (M14-02).
 *
 * A draft carries `values` - what the form holds, every item keyed as the
 * layout names it. An issued or cancelled TC carries `items` as well: exactly
 * what was printed, numbered, frozen at issue. A client shows those and never
 * works an item out for itself.
 *
 * @mixin TransferCertificate
 */
class TransferCertificateResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $print = $this->data['print'] ?? null;

        return [
            'id' => $this->id,
            'number' => $this->number,
            'status' => $this->status,
            'status_label' => $this->statusLabel(),
            'format' => $this->format,
            'student' => [
                'id' => $this->student_id,
                'name' => $this->student?->fullName(),
                'admission_no' => $this->student?->admission_no,
            ],
            'class' => $this->schoolClass ? ['code' => $this->schoolClass->code, 'name' => $this->schoolClass->name] : null,
            'section' => $this->section?->name,
            'application_date' => $this->application_date?->toDateString(),
            'issue_date' => $this->issue_date?->toDateString(),
            'issued_at' => $this->issued_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancel_reason' => $this->cancel_reason,
            'dues_at_issue' => $this->dues_at_issue === null ? null : (float) $this->dues_at_issue,
            'dues_override_reason' => $this->dues_override_reason,
            'reprint_count' => (int) $this->reprint_count,
            'values' => $this->data['values'] ?? [],
            'items' => $print['items'] ?? null,
            'pdf_url' => $this->isCancelled() ? null : url('/api/v1/transfer-certificates/'.$this->id.'/pdf'),
        ];
    }
}

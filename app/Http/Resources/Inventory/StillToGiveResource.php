<?php

namespace App\Http\Resources\Inventory;

use App\Models\Enrollment;
use App\Models\Inventory\StockHandoverDue;
use App\Models\Student;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One item of a paid-for set still to be given to a student (M19-14).
 * Quantities are three-decimal strings in the item's own unit;
 * `still_to_give` is what is left. `size` is the size noted for the child,
 * null until one is noted. `fee_receipt_no` is the receipt that paid for it.
 * `flag` is `receipt_cancelled` or `refunded` when the school should take a
 * look (with `flag_note`), else null. The student's `class` and `section`
 * are this session's; null when not enrolled in it. No money: the set was
 * paid for in fees.
 *
 * @mixin StockHandoverDue
 */
class StillToGiveResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Student|null $student */
        $student = $this->student;
        /** @var Enrollment|null $enrolment */
        $enrolment = $student?->enrollments->first();
        $size = $this->variant?->size;

        return [
            'id' => $this->id,
            'student' => $student === null ? null : [
                'id' => $student->id,
                'name' => $student->fullName(),
                'admission_no' => $student->admission_no,
                'class' => $enrolment?->schoolClass === null ? null : ['id' => $enrolment->schoolClass->id, 'name' => $enrolment->schoolClass->name],
                'section' => $enrolment?->section === null ? null : ['id' => $enrolment->section->id, 'name' => $enrolment->section->name],
            ],
            'set' => ['id' => $this->item_kit_id, 'name' => (string) $this->kit->name],
            'item' => ['id' => $this->item_id, 'name' => (string) $this->item->name],
            'unit' => (string) $this->item->unit->code,
            'item_variant_id' => $this->item_variant_id,
            'size' => $size === null || $size === '' ? null : $size,
            'qty_due' => (string) $this->qty_due,
            'qty_given' => (string) $this->qty_given,
            'still_to_give' => $this->outstanding(),
            'fee_receipt_no' => $this->fee_receipt_no,
            'flag' => $this->flag,
            'flag_note' => $this->flag_note,
        ];
    }
}

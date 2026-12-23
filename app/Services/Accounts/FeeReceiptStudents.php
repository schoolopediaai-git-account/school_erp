<?php

namespace App\Services\Accounts;

use Illuminate\Support\Facades\DB;

/**
 * Which student a fee voucher is for, so every list of vouchers can show the
 * admission number (<x-fee-student-badge>). Joined by id: a voucher the fee
 * side posted carries its source_type and source_id; a reversal is read
 * through the voucher it reverses. Vouchers typed by hand have no student
 * and are not in the answer.
 */
class FeeReceiptStudents
{
    /** source_type => the table its source_id is in; each has school_id and student_id. */
    private const SOURCES = [
        'fee_receipt' => 'fee_receipts',
        'fee_refund' => 'fee_ledger_entries',
        'fee_instalment_refund' => 'fee_refunds',
        'lwtc_receipt' => 'lwtc_receipts',
    ];

    /**
     * @param  iterable<int|string|null>  $voucherIds  vouchers the caller may already see
     * @return array<int, array{id: int, admission_no: string, name: string, lwtc: bool}> by voucher id
     */
    public function forVouchers(iterable $voucherIds): array
    {
        $ids = collect($voucherIds)->filter()->map(fn ($id) => (int) $id)->unique()->values();
        $out = [];

        foreach ($ids->chunk(1000) as $chunk) {
            $sources = DB::table('vouchers as v')
                ->leftJoin('vouchers as o', 'o.id', '=', 'v.reversal_of_id')
                ->whereIn('v.id', $chunk->all())
                ->selectRaw('v.id as voucher_id, v.school_id, coalesce(o.source_type, v.source_type) as source_type, coalesce(o.source_id, v.source_id) as source_id')
                ->get()
                ->groupBy('source_type');

            foreach (self::SOURCES as $type => $table) {
                $vouchers = $sources->get($type);
                if ($vouchers === null) {
                    continue;
                }

                $students = DB::table("{$table} as f")
                    ->join('students as s', 's.id', '=', 'f.student_id')
                    ->whereNull('s.deleted_at')
                    ->whereNotNull('s.admission_no')
                    ->whereIn('f.id', $vouchers->pluck('source_id')->unique()->all())
                    ->get(['f.id as source_id', 'f.school_id', 's.id', 's.admission_no', 's.first_name', 's.last_name'])
                    ->keyBy('source_id');

                foreach ($vouchers as $v) {
                    $s = $students->get($v->source_id);
                    if ($s !== null && (int) $s->school_id === (int) $v->school_id) {
                        $out[(int) $v->voucher_id] = [
                            'id' => (int) $s->id,
                            'admission_no' => (string) $s->admission_no,
                            'name' => trim($s->first_name.' '.$s->last_name),
                            'lwtc' => $type === 'lwtc_receipt',
                        ];
                    }
                }
            }
        }

        return $out;
    }
}

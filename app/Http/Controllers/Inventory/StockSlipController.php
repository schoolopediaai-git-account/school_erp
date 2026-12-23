<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockEntryLine;
use App\Models\School;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Printing\Letterhead;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;

/**
 * The slip (parchi) of a Stock out or a store-to-store move (M19-23,
 * inventory-module.md §5.2): what was handed over, to whom, by whom, and a
 * line for the receiver to sign. A5 - half an A4 sheet.
 *
 * The same route prints the receipt of a sale to a student paid now
 * (M19-26, §5.3) - items, price, total, how it was paid - and the slip of
 * a kit handed over against fees already paid (HND/..., §5.9) or of a size
 * exchange: what was given, no money, "Paid through fees" with the
 * student's name and class. A sale added to fee dues has nothing here: a 404
 * (its money is on the fee receipt).
 *
 * Read from the stored lines only - an entry never changes, so a reprint is
 * the original. A corrected (reversed) entry prints with that said across it.
 * The entry is found through the school scope, so another school's number is
 * a 404.
 */
class StockSlipController extends Controller
{
    public function show(StockEntry $entry, LookupCatalogue $lookups): Response
    {
        abort_unless(auth()->user()?->can('inventory.view'), 403);

        // A sale paid now prints its receipt here too (M19-26): the entry's
        // number is the receipt the parent is handed.
        if ($entry->type === StockEntry::SALE && $entry->payment === StockEntry::PAY_NOW) {
            return Pdf::loadView('pdf.inventory.sale-receipt', self::receiptData($entry, $lookups))
                ->setPaper('a5')
                ->stream('receipt-'.str_replace('/', '-', $entry->number).'.pdf');
        }

        // Handed over against a kit paid through fees (HND/...), or a size
        // exchange: a slip with no money, for the parent to sign.
        if ($entry->type === StockEntry::SALE && in_array($entry->payment, [StockEntry::PAY_FEES_PAID, StockEntry::PAY_EXCHANGE], true)) {
            return Pdf::loadView('pdf.inventory.handover-slip', self::receiptData($entry, $lookups))
                ->setPaper('a5')
                ->stream('slip-'.str_replace('/', '-', $entry->number).'.pdf');
        }

        abort_unless(in_array($entry->type, [StockEntry::ISSUE, StockEntry::TRANSFER], true), 404);

        return Pdf::loadView('pdf.inventory.slip', self::data($entry, $lookups))
            ->setPaper('a5')
            ->stream('slip-'.str_replace('/', '-', $entry->number).'.pdf');
    }

    /**
     * What the slip prints.
     *
     * @return array{entry: StockEntry, school: ?School, letterhead: list<string>, title: string, to: string, from: string, lines: list<array{item: string, size: string, qty: string, unit: string, back_by: ?string, notes: ?string}>, backBy: bool}
     */
    public static function data(StockEntry $entry, LookupCatalogue $lookups): array
    {
        $entry->loadMissing(['store', 'toStore', 'staff', 'creator:id,name', 'reversedBy', 'lines.variant.item', 'lines.unit']);
        $school = School::query()->find($entry->school_id);
        $moving = $entry->type === StockEntry::TRANSFER;

        $lines = $entry->lines->map(fn (StockEntryLine $l) => [
            'item' => (string) ($l->variant->item?->name ?? ''),
            'size' => (string) $l->variant->size,
            'qty' => self::trim((string) $l->qty),
            'unit' => (string) $l->unit->code,
            'back_by' => $l->due_back_date?->format('d/m/Y'),
            'notes' => $l->notes,
        ])->values()->all();

        return [
            'entry' => $entry,
            'school' => $school,
            'letterhead' => Letterhead::lines($school),
            'letterheadImage' => Letterhead::for($school)['image'],
            'title' => $moving ? __('Store to store slip') : __('Stock out slip'),
            'to' => $moving
                ? (string) ($entry->toStore?->name ?? '')
                : (string) ($entry->staff?->fullName() ?? $lookups->label($entry->department_id) ?? ''),
            'from' => (string) ($entry->store?->name ?? ''),
            'lines' => $lines,
            'backBy' => collect($lines)->contains(fn ($l) => $l['back_by'] !== null),
        ];
    }

    /**
     * What a sale's receipt prints (a sale paid now) - from the stored lines,
     * so a reprint is the original.
     *
     * The class is the student's this session (their current enrolment).
     *
     * @return array{entry: StockEntry, school: ?School, letterhead: list<string>, student: string, admissionNo: string, class: string, mode: string, lines: list<array{item: string, size: string, qty: string, unit: string, rate: string, amount: string}>}
     */
    public static function receiptData(StockEntry $entry, LookupCatalogue $lookups): array
    {
        $entry->loadMissing(['student.currentEnrollment.schoolClass', 'student.currentEnrollment.section', 'creator:id,name', 'reversedBy', 'lines.variant.item', 'lines.unit']);
        $school = School::query()->find($entry->school_id);
        $enrollment = $entry->student?->currentEnrollment;

        return [
            'entry' => $entry,
            'school' => $school,
            'letterhead' => Letterhead::lines($school),
            'letterheadImage' => Letterhead::for($school)['image'],
            'student' => (string) ($entry->student?->fullName() ?? ''),
            'admissionNo' => (string) ($entry->student?->admission_no ?? ''),
            'class' => trim((string) ($enrollment?->schoolClass?->name ?? '').(($enrollment?->section?->name ?? '') !== '' ? ' · '.$enrollment->section->name : '')),
            'mode' => (string) ($lookups->label($entry->payment_mode_id) ?? ''),
            'lines' => $entry->lines->map(fn (StockEntryLine $l) => [
                'item' => (string) ($l->variant->item?->name ?? ''),
                'size' => (string) $l->variant->size,
                'qty' => self::trim((string) $l->qty),
                'unit' => (string) $l->unit->code,
                'rate' => (string) $l->rate,
                'amount' => (string) $l->amount,
            ])->values()->all(),
        ];
    }

    private static function trim(string $qty): string
    {
        return str_contains($qty, '.') ? rtrim(rtrim($qty, '0'), '.') : $qty;
    }
}

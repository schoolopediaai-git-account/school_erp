<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\PurchaseOrderLine;
use App\Models\School;
use App\Services\Accounts\VendorService;
use App\Support\Printing\Letterhead;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;

/**
 * The printed order to a shop (M19-09, inventory-module.md §6): school,
 * order number and date, the shop (with its phone, address and GSTIN when
 * Accounts has them), where to deliver, by when, the lines (item, size, how
 * many, rate, amount), the total and a line to sign. A4. Easy English - an
 * "Order", never a "Purchase order" (§2.1).
 *
 * A draft or an order still waiting to be passed prints with that said across
 * it, so it is not sent by mistake; a cancelled one says so too.
 *
 * Read from the stored lines only. Found through the school scope, so
 * another school's order is a 404.
 */
class PurchaseOrderPdfController extends Controller
{
    public function __invoke(PurchaseOrder $order, VendorService $vendors): Response
    {
        abort_unless(auth()->user()?->can('inventory.view'), 403);

        return Pdf::loadView('pdf.inventory.order', self::data($order, $vendors))
            ->setPaper('a4')
            ->stream('order-'.str_replace('/', '-', $order->number).'.pdf');
    }

    /**
     * What the order prints.
     *
     * @return array{order: PurchaseOrder, school: ?School, letterhead: list<string>, shop: string, shopLines: list<string>, store: string, stamp: ?string, lines: list<array{item: string, size: string, qty: string, unit: string, rate: string, amount: string, notes: ?string}>}
     */
    public static function data(PurchaseOrder $order, VendorService $vendors): array
    {
        $order->loadMissing(['vendor', 'store', 'creator:id,name', 'approver:id,name', 'lines.variant.item', 'lines.unit']);
        $school = School::query()->find($order->school_id);
        $profile = $order->vendor !== null ? $vendors->profile($order->vendor) : null;

        return [
            'order' => $order,
            'school' => $school,
            'letterhead' => Letterhead::lines($school),
            'letterheadImage' => Letterhead::for($school)['image'],
            'shop' => (string) ($order->vendor?->name ?? ''),
            'shopLines' => array_values(array_filter([
                $profile?->address,
                $profile?->phone ? __('Phone: :phone', ['phone' => $profile->phone]) : null,
                $profile?->gstin ? __('GSTIN: :gstin', ['gstin' => $profile->gstin]) : null,
            ])),
            'store' => (string) ($order->store?->name ?? ''),
            'stamp' => match ($order->status) {
                PurchaseOrder::DRAFT, PurchaseOrder::REFUSED => __('Draft - not placed yet. Do not send.'),
                PurchaseOrder::WAITING => __('Waiting to be passed. Do not send yet.'),
                PurchaseOrder::CANCELLED => __('Cancelled'),
                default => null,
            },
            'lines' => $order->lines->map(fn (PurchaseOrderLine $l) => [
                'item' => (string) ($l->variant->item?->name ?? ''),
                'size' => (string) $l->variant->size,
                'qty' => self::trim((string) $l->qty),
                'unit' => (string) $l->unit->code,
                'rate' => (string) $l->rate,
                'amount' => (string) $l->amount,
                'notes' => $l->notes,
            ])->values()->all(),
        ];
    }

    private static function trim(string $qty): string
    {
        return str_contains($qty, '.') ? rtrim(rtrim($qty, '0'), '.') : $qty;
    }
}

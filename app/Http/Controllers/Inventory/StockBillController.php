<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Inventory\StockEntry;
use App\Support\Files\Attachment;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The bill photo or PDF attached to a Stock in entry (M19-22). Behind the
 * login, `can:inventory.view` and a short-lived signature; the entry is
 * looked up through the school scope, so another school's id is a 404.
 */
class StockBillController extends Controller
{
    public function __invoke(int $entry, Attachment $files): StreamedResponse
    {
        $row = StockEntry::query()->findOrFail($entry);

        return $files->download($row->attachment_disk, $row->attachment_path, $row->attachment_name, $row->attachment_mime, 'bill-'.str_replace('/', '-', $row->number));
    }

    /** A 30-minute address for the entry's file; null when it has none. */
    public static function urlFor(StockEntry $entry, int $minutes = 30): ?string
    {
        if ($entry->attachment_path === null) {
            return null;
        }

        return URL::temporarySignedRoute('inventory.bill', now()->addMinutes($minutes), ['entry' => $entry->id]);
    }
}

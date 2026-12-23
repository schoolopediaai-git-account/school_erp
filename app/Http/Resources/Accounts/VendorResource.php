<?php

namespace App\Http\Resources\Accounts;

use App\Models\Accounts\Ledger;
use App\Models\Accounts\VendorProfile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * A vendor with what is still owed on open items (M10-08). The figures are
 * VendorService::summaries()'s, handed in beside the ledger: `bills` left to
 * pay, `advances` paid ahead, `net` owed, and the oldest open bill with its
 * age in days from the bill's own date (a new financial year does not reset
 * it).
 *
 * The resource is `['vendor' => Ledger, 'summary' => array, 'profile' => ?VendorProfile]`.
 */
class VendorResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Ledger $vendor */
        $vendor = $this->resource['vendor'];
        /** @var array{bills: string, advances: string, net: string, oldest: ?string} $summary */
        $summary = $this->resource['summary'];
        /** @var ?VendorProfile $profile */
        $profile = $this->resource['profile'] ?? null;
        $oldest = $summary['oldest'];

        return [
            'id' => $vendor->id,
            'name' => $vendor->name,
            'phone' => $profile?->phone,
            'gstin' => $profile?->gstin,
            'outstanding' => [
                'bills' => $summary['bills'],
                'advances' => $summary['advances'],
                'net' => $summary['net'],
            ],
            'oldest_bill' => $oldest === null ? null : [
                'date' => $oldest,
                'age_days' => (int) Carbon::parse($oldest)->diffInDays(Carbon::today()),
            ],
        ];
    }
}

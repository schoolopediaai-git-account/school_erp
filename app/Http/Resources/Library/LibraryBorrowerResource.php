<?php

namespace App\Http\Resources\Library;

use App\Models\Library\LibraryIssue;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * One borrower on the app's "Library books" (L-18): a parent's child, or the
 * staff member themself, with every book they have out - none is an empty
 * list, so the app can say "No library books" under the child's name.
 *
 * @property array{type: string, id: int, name: string, member_id: ?string, class: ?string, is_member: bool, issues: Collection<int, LibraryIssue>} $resource
 */
class LibraryBorrowerResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $borrower = $this->resource;

        return [
            'type' => $borrower['type'],
            'id' => $borrower['id'],
            'name' => $borrower['name'],
            'member_id' => $borrower['member_id'],
            'class' => $borrower['class'],
            // The app shows its library button only for a member (or a book still out).
            'is_member' => $borrower['is_member'],
            'late_count' => $borrower['issues']->filter(fn (LibraryIssue $i) => $i->daysLate() > 0)->count(),
            'issues' => LibraryLoanResource::collection($borrower['issues'])->resolve($request),
        ];
    }
}

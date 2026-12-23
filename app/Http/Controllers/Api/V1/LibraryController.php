<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\LibraryCatalogueRequest;
use App\Http\Resources\Library\LibraryBorrowerResource;
use App\Http\Resources\Library\LibraryCatalogueBookResource;
use App\Models\User;
use App\Services\Library\LibraryReportService;
use App\Support\Access\Abilities;
use App\Support\Access\TeachingScope;
use App\Support\License\LicenseModules;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Insidedigit\ErpLicence\License;
use Laravel\Sanctum\Exceptions\MissingAbilityException;

/**
 * The library on the app (L-18, LIBRARY_PLAN.md §12): a parent sees the books
 * each child has out and when they are due back; staff see their own. Both
 * may search the catalogue of the library they borrow from.
 *
 * **No ability, on purpose** - like /payslips. A parent's role carries no
 * library page, and being the parent (ParentScope) or the member of staff is
 * the permission: every lookup is limited to the token's own children or own
 * staff record, so there is no id to tamper with. The librarian's pages stay
 * on the web behind library.*.
 *
 * A parent also needs the "Library books of my children" tick for the parent
 * role (library.child, Settings -> Permissions): without it
 * `403 missing_ability`. Staff reading their own books are not asked.
 *
 * With the library switched off in the licence the whole of it is a plain
 * 403 `forbidden`, as payslips do for payroll.
 */
class LibraryController extends Controller
{
    public function __construct(private readonly LibraryReportService $library) {}

    /** GET /library/my-issues - each child's (or one's own) books still out. */
    public function myIssues(Request $request): AnonymousResourceCollection
    {
        $user = $this->reader($request);
        $borrowers = $this->library->openIssuesFor($user);

        if ($borrowers === null) {
            throw new AuthorizationException(__('This account is not linked to a child or a staff record, so it has no library books.'));
        }

        return LibraryBorrowerResource::collection($borrowers);
    }

    /** GET /library/books?q= - the catalogue of the reader's libraries. */
    public function books(LibraryCatalogueRequest $request): AnonymousResourceCollection
    {
        $user = $this->reader($request);
        $libraries = $this->library->readerLibraries($user);

        if ($libraries === null) {
            throw new AuthorizationException(__('This account is not linked to a child or a staff record, so it has no library.'));
        }

        $ids = $libraries->modelKeys();
        $only = $request->integer('library_id');

        if ($only > 0) {
            // A library that is not theirs reads as an empty catalogue, not an error that confirms it exists.
            $ids = in_array($only, $ids, true) ? [$only] : [];
        }

        $books = $this->library->catalogueQuery($ids, $request->string('q')->trim()->value())
            ->paginate($request->integer('per_page', 20) ?: 20)
            ->withQueryString();

        return LibraryCatalogueBookResource::collection($books)->additional([
            'libraries' => $libraries->map(fn ($l) => ['id' => $l->id, 'name' => $l->name])->values(),
        ]);
    }

    private function reader(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        if (LicenseModules::isOff('library.counter', app(License::class)->current()->disabledModules())) {
            throw new AuthorizationException(__('The library is not part of this school’s licence.'));
        }

        if (app(TeachingScope::class)->isParent($user) && ! $user->tokenCan(Abilities::CHILD_LIBRARY)) {
            throw new MissingAbilityException([Abilities::CHILD_LIBRARY]);
        }

        return $user;
    }
}

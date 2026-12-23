<?php

namespace App\Http\Controllers\Api\V1\Reports;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\Reports\Reports;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The app's report screens (director view, docs/design/director-app-contract.md §2),
 * read only.
 *
 * GET /reports is what this login may open; GET /reports/{key} is one report
 * in the one shape the app's generic screen reads. Each key has its own
 * route and its own ability (routes/api/reports.php), so a token without it
 * gets the usual 403 missing_ability before this class runs.
 *
 * Every figure is the web report's own service's - the builders in
 * Support\Api\Reports only read the query and lay the answer out.
 */
class ReportsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json(['data' => Reports::for($user)]);
    }

    public function show(Request $request, string $report): JsonResponse
    {
        $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $builder = Reports::get($report);
        abort_if($builder === null, 404);

        return response()->json($builder->build($request));
    }
}

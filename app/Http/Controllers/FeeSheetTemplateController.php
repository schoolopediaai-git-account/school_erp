<?php

namespace App\Http\Controllers;

use App\Services\FeeChartService;
use App\Services\FeeSheetService;
use App\Support\Context\SchoolContext;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The class-wise fee sheet to fill in (M08-47): a row per class, a column per
 * instalment of every fee head, today's amounts filled in. The route carries
 * `can:fees.setup`.
 *
 * With several fee charts it is one chart's (`?chart=`, the first when not
 * given); with one, the whole school's as before.
 */
class FeeSheetTemplateController extends Controller
{
    public function __invoke(Request $request, FeeSheetService $sheets, FeeChartService $charts, SchoolContext $context): StreamedResponse
    {
        $session = $context->session();

        abort_if($session === null, 404);

        $chart = $charts->charts()->count() > 1
            ? $charts->find($request->integer('chart') ?: null)
            : null;

        return $sheets->template($session, $chart);
    }
}

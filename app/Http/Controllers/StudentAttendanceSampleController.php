<?php

namespace App\Http\Controllers;

use App\Services\StudentAttendanceSampleService;
use App\Support\Context\SchoolContext;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The sample Excel for Student attendance -> Import from Excel
 * (StudentAttendanceSampleService). The route carries `can:attendance.mark`.
 */
class StudentAttendanceSampleController extends Controller
{
    public function __invoke(StudentAttendanceSampleService $sample, SchoolContext $context): StreamedResponse
    {
        $session = $context->session();

        abort_if($session === null, 404);

        return $sample->download($session, request()->user());
    }
}

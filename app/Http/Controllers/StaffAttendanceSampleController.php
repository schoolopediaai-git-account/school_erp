<?php

namespace App\Http\Controllers;

use App\Services\StaffAttendanceSampleService;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The sample file for Staff attendance -> Import from Excel
 * (StaffAttendanceSampleService). The route carries `can:attendance.staff.mark`.
 */
class StaffAttendanceSampleController extends Controller
{
    public function __invoke(StaffAttendanceSampleService $sample): StreamedResponse
    {
        return $sample->download();
    }
}

<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\LocationEventsRequest;
use App\Http\Requests\Api\OwnAttendanceMonthRequest;
use App\Services\StaffLocation\StaffLocationEventService;
use App\Support\Access\StaffSelfScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Staff attendance by location on the app (staff-location-attendance-contract.md 4).
 *
 * config and events need **no ability**: any logged-in user with an on-roll
 * staff record is marked by location (owner, 2026-12-12). Whose events they
 * are comes from the token alone; the IP from the request. My attendance
 * (own) is attendance.own and only ever the token's own staff record.
 * Every rule is StaffLocationEventService's.
 */
class StaffLocationAttendanceController extends Controller
{
    public function config(Request $request, StaffLocationEventService $service): JsonResponse
    {
        return response()->json(['data' => $service->config($request->user())]);
    }

    public function events(LocationEventsRequest $request, StaffLocationEventService $service): JsonResponse
    {
        $user = $request->user();

        return response()->json(['data' => [
            'results' => $service->record($user, $request->events(), $request->ip()),
            'today' => $service->today($user->staff),
        ]]);
    }

    public function own(OwnAttendanceMonthRequest $request, StaffSelfScope $scope, StaffLocationEventService $service): JsonResponse
    {
        $staff = $scope->staffOf($request->user());

        return response()->json(['data' => $service->month($staff, $request->month())]);
    }
}

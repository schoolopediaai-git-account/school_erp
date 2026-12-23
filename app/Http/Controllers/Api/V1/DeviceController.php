<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\RegisterDeviceRequest;
use App\Services\DeviceService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * This phone, for push notifications: registered after sign-in (and when
 * Firebase hands the app a new token), forgotten when the app signs out.
 *
 * No ability, like one's own profile: any signed-in login may have its own
 * phones. A token in the address is only ever looked up among the caller's
 * own rows (DeviceService::forget).
 */
class DeviceController extends Controller
{
    public function __construct(private readonly DeviceService $devices) {}

    public function store(RegisterDeviceRequest $request): Response
    {
        /** @var array{token: string, platform: string, app_version?: ?string} $data */
        $data = $request->validated();
        $this->devices->register($request->user(), $data);

        return response()->noContent();
    }

    public function destroy(Request $request, string $token): Response
    {
        $this->devices->forget($request->user(), $token);

        return response()->noContent();
    }
}

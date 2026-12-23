<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The phone browser kiosk is switched off (staff-face-desk-contract.md 5):
 * staff face attendance now runs on Face Desk, the app on the office
 * computer. The menu's page says so; every other kiosk address answers 410
 * Gone, so a phone left open on the old page stops at its next call.
 */
class FaceKioskController extends Controller
{
    /** The menu's Face attendance page: where face attendance went. */
    public function index(): Response
    {
        return response()->view('face-kiosk.index');
    }

    /** Any other /face-kiosk address: 410 (JSON for the old page's calls). */
    public function gone(Request $request): Response|JsonResponse
    {
        $message = __('Face attendance now uses the Face Desk app on the office computer.');

        if ($request->expectsJson() || ! $request->isMethod('GET')) {
            return response()->json(['ok' => false, 'reason' => $message, 'message' => $message, 'code' => 'gone'], 410);
        }

        return response()->view('face-kiosk.index', [], 410);
    }
}

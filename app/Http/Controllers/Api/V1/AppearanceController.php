<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AppearanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * This person's look, for the app: their colour theme, font sizes and light or
 * dark. Everyone reads and sets their own - the same choices as Project
 * settings → Theme & fonts and the moon in the top bar, and like those, they
 * change nobody else's screen.
 */
class AppearanceController extends Controller
{
    public function show(Request $request, AppearanceService $look): JsonResponse
    {
        return response()->json(['data' => $this->present($request, $look)]);
    }

    /**
     * Set the theme, sizes and/or bold. What is not sent stays as it is:
     * `{"brand": "forest"}` keeps the sizes, `{"sizes": {"body": 17}}` keeps
     * the theme and the other sizes, `{"weights": {"label": true}}` makes
     * labels bold and keeps the rest.
     */
    public function update(Request $request, AppearanceService $look): JsonResponse
    {
        $current = $look->current($request->user());

        $look->save(
            $request->user(),
            (string) $request->input('brand', $current['brand']),
            array_merge($current['sizes'], (array) $request->input('sizes', [])),
            array_merge($current['weights'], (array) $request->input('weights', [])),
        );

        return response()->json(['message' => __('Saved.'), 'data' => $this->present($request, $look)]);
    }

    public function mode(Request $request, AppearanceService $look): JsonResponse
    {
        $mode = $look->setMode($request->user(), (string) $request->input('mode'));

        return response()->json(['message' => __('Saved.'), 'data' => ['mode' => $mode]]);
    }

    /**
     * Make one look the whole school's, replacing what each person chose.
     * What is not sent is taken from the caller's own look, as on the screen.
     * Needs `settings.appearance.everyone` (the route's ability).
     */
    public function everyone(Request $request, AppearanceService $look): JsonResponse
    {
        $user = $request->user();
        $current = $look->current($user);

        $reached = $look->applyToEveryone(
            $user,
            (string) $request->input('brand', $current['brand']),
            array_merge($current['sizes'], (array) $request->input('sizes', [])),
            (string) $request->input('mode', $look->modeFor($user)),
            array_merge($current['weights'], (array) $request->input('weights', [])),
        );

        return response()->json([
            'message' => trans_choice('Applied to :count person.|Applied to :count people.', $reached, ['count' => $reached]),
            'data' => [...$look->schoolLook(), 'users_updated' => $reached],
        ]);
    }

    /** @return array<string, mixed> */
    private function present(Request $request, AppearanceService $look): array
    {
        $current = $look->current($request->user());

        return [
            // copper, forest or royal - the app maps the key to its own palette.
            'brand' => $current['brand'],
            'brands' => array_keys(AppearanceService::brands()),
            'mode' => $look->modeFor($request->user()),
            // role => px: display, title, heading, lead, body, base, small,
            // label, button, input, nav, figure, card.
            'sizes' => $current['sizes'],
            // role => true when that kind of text is bold (700), false when it
            // is as built. Same roles as sizes.
            'weights' => $current['weights'],
        ];
    }
}

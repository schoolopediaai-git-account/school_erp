<?php

namespace App\Http\Controllers;

use App\Models\UiText;
use App\Support\Content\UiTextStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Saving a rewording from the page itself (M22-08).
 *
 * The in-place editor sends the string as the code wrote it and the words the
 * school wants instead. It is a plain endpoint rather than a Livewire call
 * because the editor is attached to the whole page - a heading in the layout,
 * a label inside a component - and belongs to no component in particular.
 *
 * Super admin only, checked here as well as on the route: this is the one door
 * that rewords the application from outside its own settings screen.
 */
class UiTextController extends Controller
{
    public function update(Request $request): JsonResponse
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);

        $data = $request->validate([
            'source' => ['required', 'string', 'max:2000'],
            'value' => ['required', 'string', 'max:2000'],
        ]);

        $text = UiText::where('key_hash', UiText::hash($data['source']))->first();

        if ($text === null) {
            // A string the scanner has not filed yet - somebody is editing a
            // screen built since the last `content:scan`. Take it anyway.
            $text = UiText::create([
                'key_hash' => UiText::hash($data['source']),
                'source' => $data['source'],
                'seen_on' => [],
                'has_placeholders' => (bool) preg_match('/:[a-zA-Z_]+/', $data['source']),
            ]);
        }

        $wanted = trim($data['value']);

        $text->update([
            'value' => $wanted === $text->source ? null : $wanted,
            'updated_by' => $request->user()->id,
        ]);

        app(UiTextStore::class)->forget();

        return response()->json([
            'text' => $text->text(),
            'changed' => $text->isChanged(),
        ]);
    }

    /** Back to the words the application ships with. */
    public function restore(Request $request): JsonResponse
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);

        $data = $request->validate(['source' => ['required', 'string', 'max:2000']]);

        $text = UiText::where('key_hash', UiText::hash($data['source']))->first();

        $text?->update(['value' => null, 'updated_by' => $request->user()->id]);

        app(UiTextStore::class)->forget();

        return response()->json(['text' => $data['source'], 'changed' => false]);
    }
}

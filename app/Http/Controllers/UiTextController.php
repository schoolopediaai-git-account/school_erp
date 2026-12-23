<?php

namespace App\Http\Controllers;

use App\Support\Content\UiTextStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Saving a rewording from the page itself, and downloading the words (M22-08).
 *
 * The in-place editor sends the key (the string as the code wrote it) and the
 * words the school wants instead; both land in the one JSON file, so every
 * screen that says the same key says the new words. It is a plain endpoint
 * rather than a Livewire call because the editor is attached to the whole
 * page and belongs to no component in particular.
 *
 * Super admin only, checked here as well as on the route: this is the one door
 * that rewords the application from outside its own settings screen.
 */
class UiTextController extends Controller
{
    public function update(Request $request, UiTextStore $store): JsonResponse
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);

        $data = $request->validate([
            'source' => ['required', 'string', 'max:2000'],
            'value' => ['required', 'string', 'max:2000'],
        ]);

        // A text the ERP fills in (a date, a number, a name) or data from the
        // database is never the school's to reword (owner, 2026-12-15).
        abort_unless($store->editable($data['source']), 422, __('This text has a part the ERP fills in, or comes from your records, so it cannot be changed here.'));

        $text = $store->set($data['source'], $data['value']);

        return response()->json([
            'text' => $text,
            'changed' => $text !== $data['source'],
        ]);
    }

    /** Back to the words the application ships with. */
    public function restore(Request $request, UiTextStore $store): JsonResponse
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);

        $data = $request->validate(['source' => ['required', 'string', 'max:2000']]);

        abort_unless($store->editable($data['source']), 422);

        $store->restore($data['source']);

        return response()->json(['text' => $data['source'], 'changed' => false]);
    }

    /**
     * The key => value file to download: every key, or one page's keys, or
     * only the changed ones. The same shape Import reads back.
     */
    public function export(Request $request, UiTextStore $store): StreamedResponse
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);

        $texts = $store->all();
        $page = (string) $request->query('page', '');

        if ($page !== '') {
            $texts = array_intersect_key($texts, array_flip($store->pages()[$page] ?? []));
        }

        if ($request->boolean('changed')) {
            $texts = array_filter($texts, fn ($value, $key) => $value !== $key, ARRAY_FILTER_USE_BOTH);
        }

        $name = 'screen-text'.($page !== '' ? '-'.str($page)->slug() : '').($request->boolean('changed') ? '-changed' : '').'-'.now()->format('Y-m-d').'.json';

        return response()->streamDownload(function () use ($texts) {
            echo json_encode(
                $texts === [] ? new \stdClass : $texts,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            );
        }, $name, ['Content-Type' => 'application/json']);
    }
}

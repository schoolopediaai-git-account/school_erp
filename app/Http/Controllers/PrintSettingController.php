<?php

namespace App\Http\Controllers;

use App\Models\PrintSetting;
use App\Support\Printing\PrintablePdf;
use App\Support\Printing\PrintLook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Saves a report's print settings for the school from its print view's
 * "Save for this report" (owner, 2026-12-06): paper, orientation, margins,
 * table lines and each section's text size and bold. Everyone who opens that
 * report afterwards starts from them (PrintablePdf::printView). Anyone who
 * can open a report's print view can save its settings; the school scope on
 * PrintSetting keeps each school's apart.
 */
class PrintSettingController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'report_key' => ['required', 'string', 'max:150'],
            'paper' => ['nullable', 'string', Rule::in(['original', ...array_keys(PrintablePdf::PAPERS)])],
            'orientation' => ['nullable', 'string', Rule::in(['portrait', 'landscape'])],
            'margin' => ['nullable', 'string', Rule::in(array_keys(PrintablePdf::MARGINS))],
            'lines' => ['nullable', 'string', Rule::in(array_map('strval', array_keys(PrintablePdf::LINE_WIDTHS)))],
            'look' => ['nullable', 'array'],
        ]);

        PrintSetting::query()->updateOrCreate(['report_key' => $data['report_key']], [
            'settings' => [
                'paper' => $data['paper'] ?? null,
                'orientation' => $data['orientation'] ?? null,
                'margin' => (string) ($data['margin'] ?? ''),
                'lines' => (string) ($data['lines'] ?? ''),
                'look' => PrintLook::clean($data['look'] ?? []),
            ],
            'saved_by' => $request->user()->id,
        ]);

        return response()->json(['saved' => true]);
    }
}

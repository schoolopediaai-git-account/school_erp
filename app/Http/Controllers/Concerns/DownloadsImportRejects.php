<?php

namespace App\Http\Controllers\Concerns;

use App\Support\Imports\Sheet;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * The "Not imported" workbook of an import (TracksSheetImport), behind a
 * signed, short-lived link (8.7) - it holds people's details, so it is never
 * on a public path.
 */
trait DownloadsImportRejects
{
    private function rejectsResponse(Model $import, string $fallbackName): Response
    {
        abort_unless($import->hasRejectsFile(), 404);

        $disk = Storage::disk($import->disk);

        abort_unless($disk->exists((string) $import->rejects_path), 404);

        $name = 'not-imported-'.Str::slug(pathinfo($import->original_name, PATHINFO_FILENAME) ?: $fallbackName).'.xlsx';

        return response($disk->get((string) $import->rejects_path), 200, [
            'Content-Type' => Sheet::MIME,
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}

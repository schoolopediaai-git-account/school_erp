<?php

namespace App\Http\Controllers;

use App\Services\ActivityLogger;
use App\Services\AutoBackupService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Download of a backup the ERP saved on this server (Auto backup on
 * Settings -> School details, owner 2026-12-22).
 *
 * Super admin only, checked here and not by a tick: the file holds every
 * record of the school. Only a name from the list is served, never a path.
 */
class AutoBackupController extends Controller
{
    public function download(Request $request, string $file, AutoBackupService $backups, ActivityLogger $activity): StreamedResponse
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);
        abort_unless($backups->exists($file), 404);

        $activity->log('database.auto-backup', "Downloaded backup {$file}");

        return Storage::disk('local')->download($backups->path($file), $file, [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'no-store',
        ]);
    }
}

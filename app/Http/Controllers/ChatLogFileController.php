<?php

namespace App\Http\Controllers;

use App\Services\Chat\ChatFiles;
use App\Services\Chat\ChatLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A chat file opened from Settings -> Chat log (staff-chat-plan.md 10.3):
 * the route's `can:chat.view_logs` is the guard - the reader is not in the
 * chat, so the Chat page's own file door (members only) would refuse them.
 * Opening the file is written to the activity log by ChatLog; a small
 * preview is not.
 */
class ChatLogFileController extends Controller
{
    public function __invoke(Request $request, ChatLog $log, int $file): StreamedResponse
    {
        $wantsThumb = $request->boolean('thumb');
        $row = $log->file($file, $wantsThumb);

        $thumb = $wantsThumb && $row->thumb_path !== null;
        $path = $thumb ? (string) $row->thumb_path : $row->disk_path;

        abort_unless(Storage::disk(ChatFiles::DISK)->exists($path), 404);

        $inline = $thumb || ($row->isImage() && in_array($row->mime, ChatFiles::IMAGE_MIMES, true) && ! $request->boolean('download'));
        $headers = [
            'Content-Type' => $thumb ? 'image/webp' : ($inline ? $row->mime : 'application/octet-stream'),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ];

        return $inline
            ? Storage::disk(ChatFiles::DISK)->response($path, $row->original_name, $headers)
            : Storage::disk(ChatFiles::DISK)->download($path, $row->original_name, $headers);
    }
}

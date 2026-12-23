<?php

namespace App\Http\Controllers;

use App\Exceptions\DomainRefusal;
use App\Http\Requests\Chat\ChatPollRequest;
use App\Http\Requests\Chat\SendChatFilesRequest;
use App\Services\Chat\ChatFeed;
use App\Services\Chat\ChatFiles;
use App\Services\Chat\ChatPeople;
use App\Services\Chat\GroupService;
use App\Support\Chat\ChatScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The Chat page's plain HTTP doors (docs/design/staff-chat-plan.md 8.1, 9):
 *
 *   - the poll, a JSON GET the page's script asks every 3 seconds (15 behind
 *     another tab) - not a Livewire round trip, which would send the whole
 *     component each time;
 *   - sending files, a multipart POST so the page can show each upload's
 *     progress;
 *   - downloading a file or its preview, and a group's photo - from the
 *     private disk, only for somebody who is or was in that chat;
 *   - a staff member's photo, for anybody with chat.use - the staff file
 *     route needs staff.view, which most chat users do not have.
 *
 * Every rule is in ChatFeed, ChatFiles and GroupService.
 */
class ChatController extends Controller
{
    public function poll(ChatPollRequest $request, ChatFeed $feed): JsonResponse
    {
        $answer = $feed->poll(
            $request->user(),
            (int) $request->integer('after'),
            $request->string('since')->toString() ?: null,
            (int) $request->integer('ev'),
            $request->filled('open') ? $request->integer('open') : null,
            $request->filled('typing') ? $request->integer('typing') : null,
        );

        return response()->json($answer)->header('Cache-Control', 'no-store');
    }

    /** Up to 10 files, each its own message; answers the messages as the page shows them. */
    public function sendFiles(SendChatFilesRequest $request, ChatFiles $files, ChatFeed $feed, ChatScope $scope, int $conversation): JsonResponse
    {
        $me = $request->user();

        try {
            $sent = $files->send(
                $me,
                $conversation,
                array_values($request->file('files', [])),
                array_values(array_map('strval', (array) $request->input('client_uuids', []))),
                $request->filled('reply_to_id') ? $request->integer('reply_to_id') : null,
            );
        } catch (DomainRefusal $refusal) {
            return response()->json([
                'message' => $refusal->getMessage(),
                'errors' => [$refusal->field ?? 'files' => [$refusal->getMessage()]],
            ], 422);
        }

        $member = $scope->authorize($me, $conversation);

        return response()->json([
            'messages' => $feed->present($me, collect($sent), collect([$conversation => $member])),
        ]);
    }

    /** A chat file: a picture (or its preview) is shown, anything else is downloaded. */
    public function file(Request $request, ChatFiles $files, int $file): StreamedResponse
    {
        $row = $files->forDownload($request->user(), $file);
        $thumb = $request->boolean('thumb') && $row->thumb_path !== null;
        $path = $thumb ? (string) $row->thumb_path : $row->disk_path;

        abort_unless(Storage::disk(ChatFiles::DISK)->exists($path), 404);

        $inline = $thumb || ($row->isImage() && in_array($row->mime, ChatFiles::IMAGE_MIMES, true) && ! $request->boolean('download'));
        $headers = [
            'Content-Type' => $thumb ? 'image/webp' : ($inline ? $row->mime : 'application/octet-stream'),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=86400',
        ];

        return $inline
            ? Storage::disk(ChatFiles::DISK)->response($path, $row->original_name, $headers)
            : Storage::disk(ChatFiles::DISK)->download($path, $row->original_name, $headers);
    }

    /** A group's photo, for anybody who is or was in the group. */
    public function groupPhoto(Request $request, GroupService $groups, int $conversation): StreamedResponse
    {
        $path = $groups->photoPath($request->user(), $conversation);

        abort_if($path === null || ! Storage::disk(ChatFiles::DISK)->exists($path), 404);

        return Storage::disk(ChatFiles::DISK)->response($path, 'group.webp', [
            'Content-Type' => 'image/webp',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=604800',
        ]);
    }

    /**
     * A staff member's photo for the chat (web and app). Only a staff
     * login's own profile photo: a parent, a student or no photo is a 404.
     */
    public function personPhoto(ChatPeople $people, int $user): StreamedResponse
    {
        $photo = $people->photoFile($user);

        abort_if($photo === null || ! Storage::disk($photo->disk)->exists($photo->path), 404);

        return Storage::disk($photo->disk)->response($photo->path, 'photo', [
            'Content-Type' => $photo->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }
}

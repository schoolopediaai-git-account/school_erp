<?php

namespace App\Services\Chat;

use App\Exceptions\DomainRefusal;
use App\Models\Chat\File;
use App\Models\Chat\Message;
use App\Models\User;
use App\Support\Chat\ChatScope;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\ImageManager;
use Throwable;

/**
 * Files in chat (docs/design/staff-chat-plan.md 9): checking, keeping and
 * handing back the photos, PDFs and documents staff send.
 *
 * The one place these happen - the Chat page now, /api/v1/chat too
 * (ADR-002). It takes the person and the uploaded files and returns
 * messages; nothing here knows about a screen.
 *
 * Rules:
 *   - sending files needs chat.send_files as well as chat.use; without it a
 *     person sends text only;
 *   - the type must be one the school allows (Chat settings, from the
 *     `chat_file_type` list) and program files (.exe, .php, .js ...) are
 *     refused always - by the name's extension and by what the bytes really
 *     are, so a renamed program is caught too;
 *   - each file at most the school's limit (default 5 MB), capped by the
 *     server's PHP upload limit; up to 10 files in one send, each its own
 *     message;
 *   - files are kept on the private disk at chat/<year>/<month>/<random>,
 *     never in public/, with no extension of their own; the same bytes sent
 *     again (sha256) share one copy on disk;
 *   - a picture gets a small preview (thumbnail) and its width and height;
 *   - a download is only for somebody who is, or was, in that chat and could
 *     see that message - and nobody, once the message is deleted for
 *     everyone (the file stays on disk for the log; files are kept forever).
 */
class ChatFiles
{
    /** The private disk (storage/app/private). */
    public const DISK = 'local';

    /** The most files one send may carry (plan 9). */
    public const MAX_PER_SEND = 10;

    /** A preview's longest side, in pixels. */
    public const THUMB_EDGE = 480;

    /** @var list<string> pictures that get a preview, by their bytes */
    public const IMAGE_MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    /** Extensions that are another name for one on the list. */
    private const ALIASES = ['jpeg' => 'jpg', 'jpe' => 'jpg'];

    /** @var list<string> extensions whose bytes must really be a picture */
    private const PICTURE_EXTENSIONS = ['jpg', 'png', 'webp', 'gif'];

    /** @var list<string> what the bytes must never be, whatever the name says */
    private const DANGEROUS_MIMES = [
        'application/x-dosexec', 'application/x-msdownload', 'application/x-executable', 'application/x-sharedlib',
        'application/x-mach-binary', 'application/x-msi', 'application/x-ms-installer', 'application/vnd.microsoft.portable-executable',
        'text/x-php', 'application/x-php', 'application/x-httpd-php', 'text/html', 'application/xhtml+xml',
        'application/javascript', 'text/javascript', 'application/x-javascript', 'image/svg+xml',
        'application/x-sh', 'text/x-shellscript', 'application/x-shellscript', 'application/x-bat',
        'application/java-archive', 'application/x-java-archive', 'application/vnd.android.package-archive',
    ];

    public function __construct(
        private readonly ChatScope $scope,
        private readonly ChatService $chat,
        private readonly ChatSettingsService $settings,
        private readonly ImageManager $images,
    ) {}

    /** Whether this login may send files: chat.use and chat.send_files. */
    public function canSendFiles(?User $me): bool
    {
        return $this->scope->canUseChat($me) && Gate::forUser($me)->allows('chat.send_files');
    }

    /**
     * What may be sent, for the attach button's words and the file picker.
     *
     * @return array{max_bytes: int, max_label: string, extensions: list<string>, max_per_send: int}
     */
    public function limits(): array
    {
        $max = $this->settings->effectiveMaxFileBytes();

        return [
            'max_bytes' => $max,
            'max_label' => self::sizeLabel($max),
            'extensions' => $this->settings->allowedFileTypes(),
            'max_per_send' => self::MAX_PER_SEND,
        ];
    }

    /**
     * Whether one file may be sent - type, program files, size. Says why
     * not, naming the file.
     *
     * @throws DomainRefusal
     */
    public function check(UploadedFile $file): void
    {
        $name = $file->getClientOriginalName();

        if (! $file->isValid()) {
            throw DomainRefusal::forField('files', __('“:name” did not upload. It may be bigger than this server takes. Try again or send a smaller file.', ['name' => $name]));
        }

        $extension = self::extension($name);
        $mime = (string) ($file->getMimeType() ?: 'application/octet-stream');

        if ($extension === '' || ChatSettingsService::isBlocked($extension) || in_array($mime, self::DANGEROUS_MIMES, true)) {
            throw DomainRefusal::forField('files', __('“:name” cannot be sent. Program and script files are never allowed in chat.', ['name' => $name]));
        }

        $allowed = $this->settings->allowedFileTypes();

        if (! in_array($extension, $allowed, true)) {
            throw DomainRefusal::forField('files', __('“:name” cannot be sent. Allowed file types: :types.', [
                'name' => $name,
                'types' => $allowed === [] ? __('none') : implode(', ', $allowed),
            ]));
        }

        if (in_array($extension, self::PICTURE_EXTENSIONS, true) && ! in_array($mime, self::IMAGE_MIMES, true)) {
            throw DomainRefusal::forField('files', __('“:name” is not really a picture, so it cannot be sent.', ['name' => $name]));
        }

        $size = (int) ($file->getSize() ?: 0);

        if ($size <= 0) {
            throw DomainRefusal::forField('files', __('“:name” is empty.', ['name' => $name]));
        }

        $max = $this->settings->effectiveMaxFileBytes();

        if ($size > $max) {
            throw DomainRefusal::forField('files', __('“:name” is :size. A file can be at most :max.', [
                'name' => $name, 'size' => self::sizeLabel($size), 'max' => self::sizeLabel($max),
            ]));
        }
    }

    /**
     * Send up to 10 files to a chat, each its own message, in the order
     * given. Every file is checked before any is kept, so a wrong one in the
     * set sends none. $clientUuids: one per file, made by the page or app -
     * the same uuid again returns the message already saved.
     *
     * @param  list<UploadedFile>  $files
     * @param  list<string>  $clientUuids
     * @return list<Message>
     */
    public function send(User $me, int $conversationId, array $files, array $clientUuids, ?int $replyToId = null): array
    {
        abort_unless($this->canSendFiles($me), 403, __('You are not allowed to send files in chat.'));

        if ($files === []) {
            throw DomainRefusal::forField('files', __('Choose a file first.'));
        }

        if (count($files) > self::MAX_PER_SEND) {
            throw DomainRefusal::forField('files', __('Up to :max files can be sent at once.', ['max' => self::MAX_PER_SEND]));
        }

        if (count($clientUuids) !== count($files)) {
            throw DomainRefusal::forField('client_uuids', __('The files could not be sent. Please reload the page.'));
        }

        $this->chat->assertCanSend($me, $conversationId);

        foreach ($files as $file) {
            $this->check($file);
        }

        $messages = [];

        foreach (array_values($files) as $i => $file) {
            // Only the first carries the reply: one answer, not ten.
            $messages[] = $this->sendOne($me, $conversationId, $file, (string) $clientUuids[$i], $i === 0 ? $replyToId : null);
        }

        return $messages;
    }

    /** Send one file as one message. */
    public function sendOne(User $me, int $conversationId, UploadedFile $file, string $clientUuid, ?int $replyToId = null): Message
    {
        abort_unless($this->canSendFiles($me), 403, __('You are not allowed to send files in chat.'));

        if (! Str::isUuid($clientUuid)) {
            throw DomainRefusal::forField('client_uuids', __('The files could not be sent. Please reload the page.'));
        }

        // The same send again: nothing more is kept on disk.
        $saved = Message::query()->where('sender_id', $me->id)->where('client_uuid', $clientUuid)->first();

        if ($saved !== null) {
            abort_unless($saved->conversation_id === $conversationId, 403);

            return $saved;
        }

        // Refused before a byte is kept: not in the chat, or may not send there.
        $this->chat->assertCanSend($me, $conversationId);
        $this->check($file);

        $stored = $this->store($me, $file);

        return $this->chat->sendFile($me, $conversationId, $stored, $clientUuid, $replyToId);
    }

    /**
     * The file, for somebody who may download it: in that chat now or
     * before, and the message is in their part of it (joining to leaving,
     * not cleared). 404 once it is deleted for everyone.
     */
    public function forDownload(User $me, int $fileId): File
    {
        $file = File::query()->findOrFail($fileId);
        $message = Message::query()->where('file_id', $file->id)->orderBy('id')->first();

        abort_if($message === null, 404);

        $member = $this->scope->authorize($me, $message->conversation_id);
        abort_unless($this->chat->canSee($member, $message), 403, __('You cannot open this file.'));
        abort_if($message->isDeleted(), 404, __('This file was deleted.'));

        return $file;
    }

    /** "48 KB", "1.2 MB". */
    public static function sizeLabel(int $bytes): string
    {
        return match (true) {
            $bytes >= 1024 * 1024 => rtrim(rtrim(number_format($bytes / 1048576, 1), '0'), '.').' MB',
            $bytes >= 1024 => number_format((int) ceil($bytes / 1024)).' KB',
            default => trans_choice('{1}1 byte|[0,*]:count bytes', $bytes, ['count' => $bytes]),
        };
    }

    /** The file name's extension as the list knows it: lower case, "jpeg" read as "jpg". */
    public static function extension(string $name): string
    {
        $extension = mb_strtolower(trim(pathinfo($name, PATHINFO_EXTENSION)));

        return self::ALIASES[$extension] ?? $extension;
    }

    /**
     * Keep the file: chat/<year>/<month>/<random> on the private disk, its
     * sha256, and for a picture a preview with the width and height. Bytes
     * already kept (same sha256 and size) are not written twice.
     */
    private function store(User $me, UploadedFile $file): File
    {
        $real = (string) $file->getRealPath();
        $mime = (string) ($file->getMimeType() ?: 'application/octet-stream');
        $size = (int) $file->getSize();
        $sha = (string) hash_file('sha256', $real);
        $name = Str::limit(str_replace(['/', '\\', "\0"], '_', $file->getClientOriginalName()), 200, '');

        $same = File::query()->where('sha256', $sha)->where('size_bytes', $size)->orderBy('id')->first();

        if ($same !== null && Storage::disk(self::DISK)->exists($same->disk_path)) {
            return File::create([
                'uploaded_by' => $me->id,
                'disk_path' => $same->disk_path,
                'original_name' => $name,
                'mime' => $same->mime,
                'size_bytes' => $size,
                'width' => $same->width,
                'height' => $same->height,
                'thumb_path' => $same->thumb_path,
                'sha256' => $sha,
            ]);
        }

        $folder = 'chat/'.now()->format('Y/m');
        $base = Str::random(40);
        $path = $folder.'/'.$base;

        $stream = fopen($real, 'rb');
        Storage::disk(self::DISK)->writeStream($path, $stream);

        if (is_resource($stream)) {
            fclose($stream);
        }

        [$width, $height, $thumb] = in_array($mime, self::IMAGE_MIMES, true)
            ? $this->thumbnail($real, $folder.'/'.$base.'_thumb.webp')
            : [null, null, null];

        return File::create([
            'uploaded_by' => $me->id,
            'disk_path' => $path,
            'original_name' => $name,
            'mime' => $mime,
            'size_bytes' => $size,
            'width' => $width,
            'height' => $height,
            'thumb_path' => $thumb,
            'sha256' => $sha,
        ]);
    }

    /**
     * A picture's preview: at most THUMB_EDGE on its longer side, WebP. A
     * picture that cannot be read is still sent - as a file, with no preview.
     *
     * @return array{0: ?int, 1: ?int, 2: ?string}
     */
    private function thumbnail(string $source, string $thumbPath): array
    {
        try {
            $image = $this->images->read($source);
            $width = $image->width();
            $height = $image->height();

            $image->scaleDown(width: self::THUMB_EDGE, height: self::THUMB_EDGE);
            Storage::disk(self::DISK)->put($thumbPath, (string) $image->toWebp(75));

            return [$width, $height, $thumbPath];
        } catch (Throwable) {
            return [null, null, null];
        }
    }
}

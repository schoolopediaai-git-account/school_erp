<?php

namespace App\Services\Gallery;

use App\Models\Gallery\GalleryMedia;
use App\Models\Gallery\GalleryPost;
use App\Models\Gallery\GallerySave;
use App\Models\MediaServerSetting;
use App\Models\User;
use App\Services\Media\MediaServer;
use App\Services\Media\MediaServerException;
use App\Support\Access\Abilities;
use App\Support\Gallery\Mp4Source;
use App\Support\Gallery\YoutubeLink;
use App\Support\Push\Audience;
use App\Support\Push\Push;
use App\Support\Push\PushMessage;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Intervention\Image\ImageManager;
use Throwable;

/**
 * Everything the Gallery does (docs/design/gallery-plan.md): making, changing
 * and removing posts, the save marks, and the feed. The web page and
 * /api/v1/gallery both go through here, so they check and store the same way.
 *
 * Who may do it is the caller's job (gallery.manage to post, gallery.view to
 * read and save); this checks only what is posted.
 *
 * Photos are resized in the same request - longest side 1600px, WebP - with a
 * 480px square thumbnail beside them, under gallery/YYYY/MM/ on this server
 * or the school's media server (MediaServer). A video is a YouTube link, a
 * link to an MP4, or an uploaded MP4 kept as it is. The biggest
 * photo and video are set on School details (MediaServerSetting). No
 * queue: the live host is FTP only.
 *
 * Rows go to the `gallery` connection (its own database). A new post sends
 * "New in Gallery" to every app user who may see the feed; a push never fails
 * the post.
 */
class GalleryService
{
    /** What the feed lists: posts that show today, only the Lifetime ones, or only the ended ones. */
    public const SHOWING = 'showing';

    public const LIFETIME = 'lifetime';

    public const ENDED = 'ended';

    public const MAX_PHOTOS = 10;

    public const MAX_CAPTION = 2000;

    public const PHOTO_MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    public const PHOTO_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

    /** An optional title for the post, e.g. the event the photos are from. */
    public const MAX_TITLE = 150;

    public const MAX_EDGE = 1600;

    public const THUMB_EDGE = 480;

    public const STILL_EDGE = 960;

    public const WEBP_QUALITY = 80;

    public const THUMB_QUALITY = 75;

    /** What the app routes on when the push is tapped; `id` is the post. */
    public const PUSH_ROUTE = '/more/gallery';

    public const PUSH_TYPE = 'gallery.post';

    public function __construct(
        private readonly ImageManager $images,
        private readonly Push $push,
        private readonly MediaServer $server,
    ) {}

    /**
     * A photos post: one photo, or a slider of up to MAX_PHOTOS.
     *
     * @param  array<int, UploadedFile>  $files
     */
    public function createPhotos(User $by, array $files, ?string $caption, string $postedAt, ?string $title = null, ?string $showUntil = null): GalleryPost
    {
        $caption = $this->checkCaption($caption);
        $title = $this->checkTitle($title);
        $date = $this->checkDate($postedAt);
        $until = $this->checkShowUntil($showUntil);
        $files = array_values($files);
        $this->checkPhotoCount(count($files));
        $this->checkPhotos($files);

        $stored = $this->storePhotos($files);

        try {
            $post = DB::connection('gallery')->transaction(function () use ($by, $title, $caption, $date, $until, $stored) {
                $post = GalleryPost::query()->create([
                    'kind' => GalleryPost::KIND_PHOTOS,
                    'position' => $this->nextPosition(),
                    'title' => $title,
                    'caption' => $caption,
                    'posted_by' => $by->id,
                    'posted_at' => $date,
                    'show_until' => $until,
                ]);

                foreach ($stored as $i => $photo) {
                    $post->media()->create([...$photo, 'sort' => $i, 'type' => GalleryMedia::TYPE_IMAGE]);
                }

                return $post;
            });
        } catch (Throwable $e) {
            $this->deleteFiles($stored);

            throw $e;
        }

        $post->load('media');
        $this->notifyNewPost($post);

        return $post;
    }

    /** A YouTube video post. Throws on `youtube_url` when the link has no video id. */
    public function createVideo(User $by, string $youtubeUrl, ?string $caption, string $postedAt, ?string $title = null, ?string $showUntil = null): GalleryPost
    {
        $caption = $this->checkCaption($caption);
        $title = $this->checkTitle($title);
        $date = $this->checkDate($postedAt);
        $until = $this->checkShowUntil($showUntil);
        [$id, $url, $width, $height] = $this->checkYoutube($youtubeUrl);

        $post = DB::connection('gallery')->transaction(function () use ($by, $title, $caption, $date, $until, $id, $url, $width, $height) {
            $post = GalleryPost::query()->create([
                'kind' => GalleryPost::KIND_VIDEO,
                'position' => $this->nextPosition(),
                'title' => $title,
                'caption' => $caption,
                'posted_by' => $by->id,
                'posted_at' => $date,
                'show_until' => $until,
            ]);

            $post->media()->create([
                'sort' => 0,
                'type' => GalleryMedia::TYPE_YOUTUBE,
                'youtube_id' => $id,
                'youtube_url' => $url,
                'width' => $width,
                'height' => $height,
            ]);

            return $post;
        });

        $post->load('media');
        $this->notifyNewPost($post);

        return $post;
    }

    /** An MP4 video post: an uploaded file, or a link to one. Throws on `mp4` or `mp4_url`. */
    public function createMp4(User $by, Mp4Source $mp4, ?string $caption, string $postedAt, ?string $title = null, ?string $showUntil = null): GalleryPost
    {
        $values = [
            'kind' => GalleryPost::KIND_VIDEO,
            'title' => $this->checkTitle($title),
            'caption' => $this->checkCaption($caption),
            'posted_by' => $by->id,
            'posted_at' => $this->checkDate($postedAt),
            'show_until' => $this->checkShowUntil($showUntil),
        ];
        $stored = $this->storeMp4($mp4);

        try {
            $post = DB::connection('gallery')->transaction(function () use ($values, $stored) {
                $post = GalleryPost::query()->create([...$values, 'position' => $this->nextPosition()]);
                $post->media()->create([...$stored, 'sort' => 0]);

                return $post;
            });
        } catch (Throwable $e) {
            $this->deleteFiles([$stored]);

            throw $e;
        }

        $post->load('media');
        $this->notifyNewPost($post);

        return $post;
    }

    /**
     * Change a post. Its kind never changes.
     *
     * Photos: $keepMediaIdsInOrder is the photos to keep, in their new
     * order (null keeps them all as they are); a photo left out is deleted
     * with its files; $newFiles go after them. 1 to MAX_PHOTOS in all.
     * Video: $youtubeUrl or $mp4, when given, replaces the video - also one
     * kind of video by the other; the old file is deleted.
     * $title: the new title (null or '' clears it); false leaves it as it is.
     * $showUntil: the last day it shows (null: Lifetime); false leaves it as it is.
     *
     * @param  list<int>|null  $keepMediaIdsInOrder
     * @param  array<int, UploadedFile>  $newFiles
     */
    public function updatePost(
        GalleryPost $post,
        ?string $caption,
        string $postedAt,
        ?array $keepMediaIdsInOrder = null,
        array $newFiles = [],
        ?string $youtubeUrl = null,
        string|false|null $title = false,
        string|false|null $showUntil = false,
        ?Mp4Source $mp4 = null,
    ): GalleryPost {
        $values = ['caption' => $this->checkCaption($caption), 'posted_at' => $this->checkDate($postedAt)];

        if ($title !== false) {
            $values['title'] = $this->checkTitle($title);
        }

        if ($showUntil !== false) {
            $values['show_until'] = $this->checkShowUntil($showUntil, $post->show_until?->toDateString());
        }

        if ($post->isVideo()) {
            return $this->updateVideo($post, $values, $youtubeUrl, $mp4);
        }

        /** @var Collection<int, GalleryMedia> $current */
        $current = $post->media()->get()->keyBy('id');
        $keep = $keepMediaIdsInOrder === null
            ? $current->keys()->map(fn ($id) => (int) $id)->all()
            : array_values(array_unique(array_map('intval', $keepMediaIdsInOrder)));

        foreach ($keep as $id) {
            if (! $current->has($id)) {
                throw ValidationException::withMessages(['media' => __('A photo of this post was not found. Open the post again.')]);
            }
        }

        $newFiles = array_values($newFiles);
        $this->checkPhotoCount(count($keep) + count($newFiles));
        $this->checkPhotos($newFiles);

        $dropped = $current->except($keep)->values();
        $stored = $this->storePhotos($newFiles);

        try {
            DB::connection('gallery')->transaction(function () use ($post, $values, $keep, $dropped, $stored) {
                $post->update($values);

                if ($dropped->isNotEmpty()) {
                    GalleryMedia::query()->whereKey($dropped->modelKeys())->delete();
                }

                foreach ($keep as $sort => $id) {
                    GalleryMedia::query()->whereKey($id)->update(['sort' => $sort]);
                }

                foreach ($stored as $i => $photo) {
                    $post->media()->create([...$photo, 'sort' => count($keep) + $i, 'type' => GalleryMedia::TYPE_IMAGE]);
                }
            });
        } catch (Throwable $e) {
            $this->deleteFiles($stored);

            throw $e;
        }

        $this->deleteFiles($dropped->map(fn (GalleryMedia $m) => $m->only(['store', 'path', 'thumb_path']))->all());

        return $post->refresh()->load('media');
    }

    /** @param  array<string, mixed>  $values */
    private function updateVideo(GalleryPost $post, array $values, ?string $youtubeUrl, ?Mp4Source $mp4): GalleryPost
    {
        $new = null;

        if ($mp4 !== null) {
            $new = $this->storeMp4($mp4);
        } elseif ($youtubeUrl !== null) {
            [$id, $url, $width, $height] = $this->checkYoutube($youtubeUrl);
            $new = ['type' => GalleryMedia::TYPE_YOUTUBE, 'youtube_id' => $id, 'youtube_url' => $url, 'width' => $width, 'height' => $height];
        }

        $media = $post->media()->first();
        $old = $new !== null && $media !== null ? $media->only(['store', 'path', 'thumb_path']) : null;

        try {
            DB::connection('gallery')->transaction(function () use ($post, $values, $new, $media) {
                $post->update($values);

                if ($new !== null) {
                    $empty = ['store' => MediaServerSetting::LOCAL, 'path' => null, 'thumb_path' => null, 'file_url' => null, 'thumb_url' => null, 'youtube_id' => null, 'youtube_url' => null];

                    $media !== null
                        ? $media->update([...$empty, ...$new])
                        : $post->media()->create([...$new, 'sort' => 0]);
                }
            });
        } catch (Throwable $e) {
            $this->deleteFiles($new !== null ? [$new] : []);

            throw $e;
        }

        $this->deleteFiles($old !== null ? [$old] : []);

        return $post->refresh()->load('media');
    }

    /**
     * Put posts in a new order: $idsInOrder is the posts as the person
     * arranged them, top first - the ones on the screen, which may be one
     * date range or page. They share out the positions they already had, so
     * every post not in the list keeps its place.
     *
     * @param  list<int>  $idsInOrder
     */
    public function reorderPosts(array $idsInOrder): void
    {
        $ids = array_values(array_unique(array_map('intval', $idsInOrder)));

        if (count($ids) < 2) {
            return;
        }

        DB::connection('gallery')->transaction(function () use ($ids) {
            $posts = GalleryPost::query()->whereKey($ids)->lockForUpdate()->get(['id', 'position'])->keyBy('id');

            if ($posts->count() !== count($ids)) {
                throw ValidationException::withMessages(['order' => __('A post in this list was removed meanwhile. The page has been refreshed; please try again.')]);
            }

            $positions = $posts->pluck('position')->map(fn ($p) => (int) $p)->sortDesc()->values();

            // Two posts on one position (made at the same moment) would tie;
            // spread such a list out above the highest one instead.
            if ($positions->unique()->count() !== $positions->count()) {
                $top = $this->nextPosition() + count($ids);
                $positions = collect(range($top, $top - count($ids) + 1));
            }

            foreach ($ids as $i => $id) {
                if ((int) $posts[$id]->position !== $positions[$i]) {
                    GalleryPost::query()->whereKey($id)->update(['position' => $positions[$i]]);
                }
            }
        });
    }

    /** The position a new post takes: above every other, removed ones too. */
    private function nextPosition(): int
    {
        return (int) GalleryPost::withTrashed()->max('position') + 1;
    }

    /** Remove a post: a soft delete - the row and its photos stay, out of every list. */
    public function remove(GalleryPost $post): void
    {
        $post->delete();
    }

    /** Mark a post saved for this user. Saving twice is the same as once. */
    public function save(GalleryPost $post, User $user): void
    {
        try {
            GallerySave::query()->firstOrCreate(
                ['post_id' => $post->id, 'user_id' => $user->id],
                ['saved_at' => now()],
            );
        } catch (UniqueConstraintViolationException) {
            // Saved at the same moment by another request: saved either way.
        }
    }

    /** Take the save mark off. Nothing to take off is fine. */
    public function unsave(GalleryPost $post, User $user): void
    {
        GallerySave::query()->where('post_id', $post->id)->where('user_id', $user->id)->delete();
    }

    /**
     * The feed, newest first, a page at a time - each post with its media
     * and `is_saved` for this user. $savedOnly: only this user's saved posts.
     * $show: a post whose last day is over is left out, unless ENDED is asked
     * for (the website's list for who may post).
     *
     * @return LengthAwarePaginator<int, GalleryPost>
     */
    public function feed(User $user, ?string $from, ?string $to, ?string $search = null, bool $savedOnly = false, int $perPage = 12, string $show = self::SHOWING): LengthAwarePaginator
    {
        $userId = (int) $user->id;
        $search = $search !== null ? trim($search) : '';

        $page = GalleryPost::query()
            ->with('media')
            ->withExists(['saves as is_saved' => fn (Builder $q) => $q->where('user_id', $userId)])
            ->betweenDates($this->dateOrNull($from), $this->dateOrNull($to))
            ->when($search !== '', function (Builder $q) use ($search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(fn (Builder $w) => $w->where('title', 'like', $like)->orWhere('caption', 'like', $like));
            })
            ->when(true, fn (Builder $q) => match ($show) {
                self::LIFETIME => $q->lifetime(),
                self::ENDED => $q->ended(),
                default => $q->showing(),
            })
            ->when($savedOnly, fn (Builder $q) => $q->whereHas('saves', fn (Builder $s) => $s->where('user_id', $userId)))
            ->newestFirst()
            ->paginate(max(1, min(50, $perPage)));

        $page->getCollection()->each(fn (GalleryPost $post) => $post->setAttribute('is_saved', (bool) $post->getAttribute('is_saved')));

        return $page;
    }

    /**
     * "New in Gallery" to every app user who may see the feed, the poster
     * left out. Push only (no bell): a post is not something to act on.
     * Never throws.
     *
     * @return int how many people a push was handed out for
     */
    public function notifyNewPost(GalleryPost $post): int
    {
        try {
            if (! $this->push->enabled()) {
                return 0;
            }

            $to = $this->pushRecipients((int) $post->posted_by);

            if ($to === []) {
                return 0;
            }

            $caption = trim((string) ($post->title ?: $post->caption));
            $body = $caption !== ''
                ? Str::limit(preg_replace('/\s+/u', ' ', $caption) ?? $caption, 80)
                : ($post->isVideo() ? __('New video') : __('New photos'));

            // For everybody: a parent's login is told as a parent, staff as staff.
            $parents = User::query()->whereKey($to)->with(['staff', 'guardian'])->get()
                ->filter(fn (User $user) => Audience::ofRecipient($user) === Audience::PARENT)
                ->map(fn (User $user) => (int) $user->id)->flip();

            $this->push->queue(array_map(fn (int $userId) => new PushMessage(
                $userId,
                __('New in Gallery'),
                $body,
                self::PUSH_ROUTE,
                self::PUSH_TYPE,
                (string) $post->id,
                [],
                $parents->has($userId) ? Audience::PARENT : Audience::STAFF,
            ), $to));

            return count($to);
        } catch (Throwable $e) {
            // The post is made; a push is never worth failing that.
            report($e);

            return 0;
        }
    }

    /**
     * Logins with the app on a phone, not blocked, that hold gallery.view
     * (the licence included - Abilities::for).
     *
     * @return list<int>
     */
    public function pushRecipients(int $exceptUserId = 0): array
    {
        return User::query()
            ->with('role')
            ->whereNull('blocked_at')
            ->whereHas('devices')
            ->when($exceptUserId > 0, fn (Builder $q) => $q->whereKeyNot($exceptUserId))
            ->get()
            ->filter(fn (User $user) => Abilities::allows($user, 'gallery.view'))
            ->map(fn (User $user) => (int) $user->id)
            ->values()
            ->all();
    }

    private function checkTitle(?string $title): ?string
    {
        $title = $title !== null ? trim(preg_replace('/\s+/u', ' ', $title) ?? $title) : null;

        if ($title === null || $title === '') {
            return null;
        }

        if (mb_strlen($title) > self::MAX_TITLE) {
            throw ValidationException::withMessages(['title' => __('The title can be up to :max characters.', ['max' => self::MAX_TITLE])]);
        }

        return $title;
    }

    private function checkCaption(?string $caption): ?string
    {
        $caption = $caption !== null ? trim($caption) : null;

        if ($caption === null || $caption === '') {
            return null;
        }

        if (mb_strlen($caption) > self::MAX_CAPTION) {
            throw ValidationException::withMessages(['caption' => __('The description can be up to :max characters.', ['max' => self::MAX_CAPTION])]);
        }

        return $caption;
    }

    private function checkDate(string $postedAt): string
    {
        $postedAt = trim($postedAt);

        try {
            $date = Carbon::createFromFormat('!Y-m-d', $postedAt);
        } catch (Throwable) {
            $date = false;
        }

        if ($date === false || $date === null || $date->format('Y-m-d') !== $postedAt) {
            throw ValidationException::withMessages(['posted_at' => __('Choose a valid post date.')]);
        }

        return $postedAt;
    }

    /**
     * The last day a post shows; empty is Lifetime. Today or later, unless
     * it is the day the post already had.
     */
    private function checkShowUntil(?string $showUntil, ?string $had = null): ?string
    {
        if ($showUntil === null || trim($showUntil) === '') {
            return null;
        }

        try {
            $date = $this->checkDate($showUntil);
        } catch (ValidationException) {
            throw ValidationException::withMessages(['show_until' => __('Choose the last day this post shows.')]);
        }

        if ($date !== $had && $date < now()->toDateString()) {
            throw ValidationException::withMessages(['show_until' => __('The last day must be today or later.')]);
        }

        return $date;
    }

    private function dateOrNull(?string $date): ?string
    {
        if ($date === null || trim($date) === '') {
            return null;
        }

        try {
            return $this->checkDate($date);
        } catch (ValidationException) {
            return null;
        }
    }

    private function checkPhotoCount(int $count): void
    {
        if ($count < 1) {
            throw ValidationException::withMessages(['photos' => __('Add at least one photo.')]);
        }

        if ($count > self::MAX_PHOTOS) {
            throw ValidationException::withMessages(['photos' => __('A post can have up to :max photos.', ['max' => self::MAX_PHOTOS])]);
        }
    }

    /** @param  list<mixed>  $files */
    private function checkPhotos(array $files): void
    {
        $maxMb = MediaServerSetting::current()->photoMb();

        foreach ($files as $i => $file) {
            $key = 'photos.'.$i;

            if (! $file instanceof UploadedFile || ! $file->isValid()) {
                throw ValidationException::withMessages([$key => __('A photo could not be uploaded. Try again.')]);
            }

            $mime = (string) $file->getMimeType();
            $extension = strtolower($file->getClientOriginalExtension() ?: (string) $file->guessExtension());

            if (! in_array($mime, self::PHOTO_MIMES, true) || ! in_array($extension, self::PHOTO_EXTENSIONS, true)) {
                throw ValidationException::withMessages([$key => __('Each photo must be a JPG, PNG or WebP picture.')]);
            }

            if (($file->getSize() ?: 0) > $maxMb * 1048576) {
                throw ValidationException::withMessages([$key => __('Each photo must be :size MB or smaller.', ['size' => $maxMb])]);
            }
        }
    }

    /**
     * Resize and store each photo with its thumbnail. All or nothing: every
     * photo is read before the first is stored, and MediaServer takes back
     * what it stored when one fails.
     *
     * @param  list<UploadedFile>  $files
     * @return list<array<string, mixed>> the media columns of each
     */
    private function storePhotos(array $files): array
    {
        if ($files === []) {
            return [];
        }

        $rows = [];
        $send = [];

        foreach ($files as $i => $file) {
            try {
                $image = $this->images->read((string) $file->getRealPath());
                $image->scaleDown(width: self::MAX_EDGE, height: self::MAX_EDGE);
                $full = (string) $image->toWebp(self::WEBP_QUALITY);
                $rows[$i] = ['width' => $image->width(), 'height' => $image->height()];
                $thumb = $this->thumbnail($file);
            } catch (Throwable) {
                throw ValidationException::withMessages(['photos.'.$i => __('This picture could not be read. Try another one.')]);
            }

            $base = $this->newPath();
            $send["{$i}-file"] = ['path' => $base.'.webp', 'bytes' => $full, 'mime' => 'image/webp'];
            $send["{$i}-thumb"] = ['path' => $base.'_thumb.webp', 'bytes' => $thumb, 'mime' => 'image/webp'];
        }

        $kept = $this->keep($send, 'photos');

        return array_map(fn (int $i) => [...$rows[$i], ...$this->columns($kept["{$i}-file"], $kept["{$i}-thumb"])], array_keys($rows));
    }

    /**
     * Check the MP4 and store what is ours to keep: the uploaded file and
     * the frame the browser took of it.
     *
     * @return array<string, mixed> the media columns
     */
    private function storeMp4(Mp4Source $mp4): array
    {
        $file = $mp4->file;
        $field = $file !== null ? 'mp4' : 'mp4_url';

        if ($file !== null) {
            $this->checkMp4($file);
        } elseif (! Mp4Source::isLink((string) $mp4->link)) {
            throw ValidationException::withMessages(['mp4_url' => __('Paste a link that starts with https:// and ends with .mp4')]);
        }

        $base = $this->newPath();
        $send = $file !== null ? ['file' => ['path' => $base.'.mp4', 'bytes' => (string) $file->get(), 'mime' => 'video/mp4']] : [];

        if ($mp4->poster !== null) {
            try {
                $send['thumb'] = ['path' => $base.'_thumb.webp', 'bytes' => $this->still($mp4->poster), 'mime' => 'image/webp'];
            } catch (Throwable) {
                // Only the still before it plays; the video goes without.
            }
        }

        $kept = $send !== [] ? $this->keep($send, $field) : [];
        $size = fn (?int $n): ?int => $n !== null && $n > 0 && $n <= 10000 ? $n : null;

        return [
            ...$this->columns($kept['file'] ?? null, $kept['thumb'] ?? null),
            ...($file === null ? ['file_url' => $mp4->link] : []),
            'type' => GalleryMedia::TYPE_MP4,
            'width' => $size($mp4->width),
            'height' => $size($mp4->height),
        ];
    }

    private function checkMp4(UploadedFile $file): void
    {
        $problem = null;
        $maxMb = MediaServerSetting::current()->videoMb();

        if (! $file->isValid()) {
            $problem = __('The video could not be uploaded. Try again.');
        } elseif (($file->getSize() ?: 0) > $maxMb * 1048576) {
            $problem = __('The video must be :size MB or smaller.', ['size' => $maxMb]);
        } elseif (strtolower($file->getClientOriginalExtension()) !== 'mp4'
            // Every MP4 has "ftyp" at its 5th byte, whatever it is named.
            || file_get_contents((string) $file->getRealPath(), false, null, 4, 4) !== 'ftyp') {
            $problem = __('Pick an MP4 video.');
        }

        if ($problem !== null) {
            throw ValidationException::withMessages(['mp4' => $problem]);
        }
    }

    private function thumbnail(UploadedFile $picture): string
    {
        return (string) $this->images->read((string) $picture->getRealPath())
            ->cover(self::THUMB_EDGE, self::THUMB_EDGE)
            ->toWebp(self::THUMB_QUALITY);
    }

    /** A video's picture, in the video's own shape: it covers the player until it plays. */
    private function still(UploadedFile $picture): string
    {
        return (string) $this->images->read((string) $picture->getRealPath())
            ->scaleDown(width: self::STILL_EDGE, height: self::STILL_EDGE)
            ->toWebp(self::THUMB_QUALITY);
    }

    private function newPath(): string
    {
        return 'gallery/'.now()->format('Y/m').'/'.Str::uuid();
    }

    /**
     * @param  array<array-key, array{path: string, bytes: string, mime: string}>  $files
     * @return array<array-key, array{store: string, path: string, url: ?string}>
     */
    private function keep(array $files, string $field): array
    {
        try {
            return $this->server->putMany($files);
        } catch (MediaServerException $e) {
            report($e);

            throw ValidationException::withMessages([$field => $e->getMessage()]);
        }
    }

    /**
     * @param  array{store: string, path: string, url: ?string}|null  $file
     * @param  array{store: string, path: string, url: ?string}|null  $thumb
     * @return array<string, ?string>
     */
    private function columns(?array $file, ?array $thumb): array
    {
        return [
            'store' => $file['store'] ?? $thumb['store'] ?? MediaServerSetting::LOCAL,
            'path' => $file['path'] ?? null,
            'thumb_path' => $thumb['path'] ?? null,
            'file_url' => $file['url'] ?? null,
            'thumb_url' => $thumb['url'] ?? null,
        ];
    }

    /** @param  iterable<array<string, mixed>>  $rows media columns: store, path, thumb_path */
    private function deleteFiles(iterable $rows): void
    {
        $files = [];

        foreach ($rows as $row) {
            foreach (array_filter([$row['path'] ?? null, $row['thumb_path'] ?? null]) as $path) {
                $files[] = ['store' => (string) ($row['store'] ?? MediaServerSetting::LOCAL), 'path' => (string) $path];
            }
        }

        $this->server->delete($files);
    }

    /** @return array{0: string, 1: string, 2: int, 3: int} video id, the link as pasted, its width and height */
    private function checkYoutube(string $url): array
    {
        $url = trim($url);
        $id = YoutubeLink::videoId($url);

        if ($id === null) {
            throw ValidationException::withMessages(['youtube_url' => __('Paste a YouTube video link, like https://www.youtube.com/watch?v=… or https://youtu.be/…')]);
        }

        return [$id, $url, ...$this->videoSize($id, $url)];
    }

    /**
     * The video's shape, so the app shows a Short tall and a normal video
     * wide: YouTube's public oEmbed answer (no key, the video's own width
     * and height). When YouTube cannot be reached in a few seconds, a
     * /shorts/ link is taken as 9:16 and anything else as 16:9.
     *
     * @return array{0: int, 1: int}
     */
    private function videoSize(string $id, string $url): array
    {
        $short = (bool) preg_match('#/shorts/#i', $url);

        try {
            $answer = Http::timeout(4)->connectTimeout(3)->acceptJson()->get('https://www.youtube.com/oembed', [
                'format' => 'json',
                // Asked as a Short: YouTube then answers a Short's own
                // portrait shape (as a watch link it says 16:9 for every
                // video), and a normal video still comes back wide.
                'url' => 'https://www.youtube.com/shorts/'.rawurlencode($id),
            ]);
            $width = (int) $answer->json('width');
            $height = (int) $answer->json('height');

            if ($answer->successful() && $width > 0 && $height > 0) {
                return [$width, $height];
            }
        } catch (Throwable) {
            // No answer: the shape from the link below.
        }

        return $short ? [1080, 1920] : [1920, 1080];
    }
}

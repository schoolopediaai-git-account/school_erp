<?php

namespace App\Services\Gallery;

use App\Models\Gallery\GalleryMedia;
use App\Models\Gallery\GalleryPost;
use App\Models\Gallery\GallerySave;
use App\Models\User;
use App\Support\Access\Abilities;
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
use Illuminate\Support\Facades\Storage;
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
 * 480px square thumbnail beside them, on the public disk under
 * gallery/YYYY/MM/. No queue: the live host is FTP only.
 *
 * Rows go to the `gallery` connection (its own database). A new post sends
 * "New in Gallery" to every app user who may see the feed; a push never fails
 * the post.
 */
class GalleryService
{
    public const MAX_PHOTOS = 10;

    public const MAX_CAPTION = 2000;

    /** Biggest photo accepted, before the resize. */
    public const MAX_PHOTO_KB = 2048;

    public const PHOTO_MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    public const PHOTO_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

    /** An optional title for the post, e.g. the event the photos are from. */
    public const MAX_TITLE = 150;

    public const MAX_EDGE = 1600;

    public const THUMB_EDGE = 480;

    public const WEBP_QUALITY = 80;

    public const THUMB_QUALITY = 75;

    /** What the app routes on when the push is tapped; `id` is the post. */
    public const PUSH_ROUTE = '/more/gallery';

    public const PUSH_TYPE = 'gallery.post';

    public function __construct(
        private readonly ImageManager $images,
        private readonly Push $push,
    ) {}

    /**
     * A photos post: one photo, or a slider of up to MAX_PHOTOS.
     *
     * @param  array<int, UploadedFile>  $files
     */
    public function createPhotos(User $by, array $files, ?string $caption, string $postedAt, ?string $title = null): GalleryPost
    {
        $caption = $this->checkCaption($caption);
        $title = $this->checkTitle($title);
        $date = $this->checkDate($postedAt);
        $files = array_values($files);
        $this->checkPhotoCount(count($files));
        $this->checkPhotos($files);

        $stored = $this->storePhotos($files);

        try {
            $post = DB::connection('gallery')->transaction(function () use ($by, $title, $caption, $date, $stored) {
                $post = GalleryPost::query()->create([
                    'kind' => GalleryPost::KIND_PHOTOS,
                    'position' => $this->nextPosition(),
                    'title' => $title,
                    'caption' => $caption,
                    'posted_by' => $by->id,
                    'posted_at' => $date,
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
    public function createVideo(User $by, string $youtubeUrl, ?string $caption, string $postedAt, ?string $title = null): GalleryPost
    {
        $caption = $this->checkCaption($caption);
        $title = $this->checkTitle($title);
        $date = $this->checkDate($postedAt);
        [$id, $url, $width, $height] = $this->checkYoutube($youtubeUrl);

        $post = DB::connection('gallery')->transaction(function () use ($by, $title, $caption, $date, $id, $url, $width, $height) {
            $post = GalleryPost::query()->create([
                'kind' => GalleryPost::KIND_VIDEO,
                'position' => $this->nextPosition(),
                'title' => $title,
                'caption' => $caption,
                'posted_by' => $by->id,
                'posted_at' => $date,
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

    /**
     * Change a post. Its kind never changes.
     *
     * Photos: $keepMediaIdsInOrder is the photos to keep, in their new
     * order (null keeps them all as they are); a photo left out is deleted
     * with its files; $newFiles go after them. 1 to MAX_PHOTOS in all.
     * Video: $youtubeUrl, when given, replaces the link.
     * $title: the new title (null or '' clears it); false leaves it as it is.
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
    ): GalleryPost {
        $values = ['caption' => $this->checkCaption($caption), 'posted_at' => $this->checkDate($postedAt)];

        if ($title !== false) {
            $values['title'] = $this->checkTitle($title);
        }

        if ($post->isVideo()) {
            $youtube = $youtubeUrl !== null ? $this->checkYoutube($youtubeUrl) : null;

            DB::connection('gallery')->transaction(function () use ($post, $values, $youtube) {
                $post->update($values);

                if ($youtube !== null) {
                    $media = $post->media()->first();
                    $link = ['youtube_id' => $youtube[0], 'youtube_url' => $youtube[1], 'width' => $youtube[2], 'height' => $youtube[3]];

                    $media !== null
                        ? $media->update($link)
                        : $post->media()->create([...$link, 'sort' => 0, 'type' => GalleryMedia::TYPE_YOUTUBE]);
                }
            });

            return $post->refresh()->load('media');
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

        $this->deleteFiles($dropped->map(fn (GalleryMedia $m) => ['path' => $m->path, 'thumb_path' => $m->thumb_path])->all());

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
     *
     * @return LengthAwarePaginator<int, GalleryPost>
     */
    public function feed(User $user, ?string $from, ?string $to, ?string $search = null, bool $savedOnly = false, int $perPage = 12): LengthAwarePaginator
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

            if (($file->getSize() ?: 0) > self::MAX_PHOTO_KB * 1024) {
                throw ValidationException::withMessages([$key => __('Each photo must be smaller than :size MB.', ['size' => intdiv(self::MAX_PHOTO_KB, 1024)])]);
            }
        }
    }

    /**
     * Resize and store each photo with its thumbnail. All or nothing: if one
     * cannot be read, the ones already written are deleted again.
     *
     * @param  list<UploadedFile>  $files
     * @return list<array{path: string, thumb_path: string, width: int, height: int}>
     */
    private function storePhotos(array $files): array
    {
        $stored = [];
        $disk = Storage::disk(GalleryMedia::DISK);

        try {
            foreach ($files as $i => $file) {
                try {
                    $image = $this->images->read((string) $file->getRealPath());
                    $image->scaleDown(width: self::MAX_EDGE, height: self::MAX_EDGE);
                    $full = (string) $image->toWebp(self::WEBP_QUALITY);
                    $width = $image->width();
                    $height = $image->height();

                    $thumb = (string) $this->images->read((string) $file->getRealPath())
                        ->cover(self::THUMB_EDGE, self::THUMB_EDGE)
                        ->toWebp(self::THUMB_QUALITY);
                } catch (Throwable) {
                    throw ValidationException::withMessages(['photos.'.$i => __('This picture could not be read. Try another one.')]);
                }

                $base = 'gallery/'.now()->format('Y/m').'/'.Str::uuid();
                $photo = ['path' => $base.'.webp', 'thumb_path' => $base.'_thumb.webp', 'width' => $width, 'height' => $height];

                $disk->put($photo['path'], $full);
                $disk->put($photo['thumb_path'], $thumb);
                $stored[] = $photo;
            }
        } catch (Throwable $e) {
            $this->deleteFiles($stored);

            throw $e;
        }

        return $stored;
    }

    /** @param  iterable<array{path: ?string, thumb_path: ?string}>  $photos */
    private function deleteFiles(iterable $photos): void
    {
        $paths = [];

        foreach ($photos as $photo) {
            array_push($paths, ...array_filter([$photo['path'] ?? null, $photo['thumb_path'] ?? null]));
        }

        if ($paths === []) {
            return;
        }

        try {
            Storage::disk(GalleryMedia::DISK)->delete($paths);
        } catch (Throwable $e) {
            report($e);
        }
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

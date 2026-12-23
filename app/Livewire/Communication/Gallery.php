<?php

namespace App\Livewire\Communication;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Gallery\GalleryMedia;
use App\Models\Gallery\GalleryPost;
use App\Models\User;
use App\Services\Gallery\GalleryService;
use App\Support\Gallery\YoutubeLink;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use RuntimeException;

/**
 * Communication -> Gallery (docs/design/gallery-plan.md 3, 7).
 *
 * An Instagram-style grid of the school's posts: photos (1 to 10, a slider
 * when more than one) and YouTube videos. Everybody with gallery.view reads
 * the feed and saves posts; gallery.manage adds New post, Edit and Remove.
 *
 * Thin by ADR-002: storing, resizing, the YouTube check, removing and saving
 * are GalleryService's. This screen keeps the form and the order of the
 * photos while they are being picked.
 */
class Gallery extends Component
{
    use InteractsWithToasts, WithFileUploads;

    /** Posts shown at first and added by each "Load more". */
    private const PAGE = 12;

    /** Posts asked of the service in one call (it gives at most 50). */
    private const FEED_CHUNK = 48;

    // ------------------------------------------------------------ filters

    #[Url(as: 'from')]
    public ?string $from = null;

    #[Url(as: 'to')]
    public ?string $to = null;

    #[Url(as: 'q')]
    public string $search = '';

    /** Only the posts this person saved. */
    #[Url(as: 'saved')]
    public bool $savedOnly = false;

    /** How many posts the grid shows; grows by PAGE on Load more. */
    public int $limit = self::PAGE;

    // ------------------------------------------------------------ drawers

    /** The post open in the viewer. */
    #[Url(as: 'post')]
    public ?int $viewingId = null;

    /** The post in the form; 0 while writing a new one, null when closed. */
    #[Locked]
    public ?int $editingId = null;

    /** The post waiting on the Remove question. */
    #[Locked]
    public ?int $removingId = null;

    /** @var array{kind: string, title: string, caption: string, posted_at: string, youtube_url: string} */
    public array $form = [];

    /** The photos just picked in the file box; moved into $newPhotos at once. */
    public array $uploads = [];

    /**
     * Photos picked in this form, keyed by a token ("n1", "n2" ...) that
     * stays the same while they are moved about.
     *
     * @var array<string, TemporaryUploadedFile>
     */
    public array $newPhotos = [];

    /**
     * The photos in the order they will be shown: "m<id>" for one already
     * saved on the post, "n<k>" for one picked now.
     *
     * @var list<string>
     */
    public array $order = [];

    /** The next "n<k>" token. */
    #[Locked]
    public int $nextToken = 1;

    /** The video id the server found in the typed link, for the preview. */
    #[Locked]
    public ?string $youtubeId = null;

    public function mount(): void
    {
        abort_unless(auth()->check() && Gate::allows('gallery.view'), 403);

        // A shared ?post= link to a post that is gone just opens the grid.
        if ($this->viewingId && ! GalleryPost::query()->whereKey($this->viewingId)->exists()) {
            $this->viewingId = null;
        }
    }

    // ------------------------------------------------------------ filters

    public function updatedFrom(): void
    {
        $this->limit = self::PAGE;
    }

    public function updatedTo(): void
    {
        $this->limit = self::PAGE;
    }

    public function updatedSearch(): void
    {
        $this->limit = self::PAGE;
    }

    public function updatedSavedOnly(): void
    {
        $this->limit = self::PAGE;
    }

    public function showSaved(bool $saved): void
    {
        $this->savedOnly = $saved;
        $this->limit = self::PAGE;
    }

    public function clearFilters(): void
    {
        $this->from = null;
        $this->to = null;
        $this->search = '';
        $this->limit = self::PAGE;
    }

    public function loadMore(): void
    {
        $this->limit += self::PAGE;
    }

    // ------------------------------------------------------------- viewer

    public function view(int $id): void
    {
        $this->editingId = null;
        $this->viewingId = GalleryPost::query()->whereKey($id)->exists() ? $id : null;
    }

    public function closeViewer(): void
    {
        $this->viewingId = null;
        $this->removingId = null;
    }

    /** Save or unsave the post for this person - private to them. */
    public function toggleSave(int $id, GalleryService $gallery): void
    {
        abort_unless(Gate::allows('gallery.view'), 403);

        $post = GalleryPost::query()->find($id);

        if (! $post) {
            $this->toastError(__('This post is not there any more.'));

            return;
        }

        $saved = $post->saves()->where('user_id', auth()->id())->exists();

        $this->attempt(fn () => $saved
            ? $gallery->unsave($post, auth()->user())
            : $gallery->save($post, auth()->user()), manage: false);
    }

    // --------------------------------------------------------------- form

    public function create(): void
    {
        $this->mayManage();

        $this->viewingId = null;
        $this->editingId = 0;
        $this->form = self::blank();
        $this->forgetPhotos();
        $this->youtubeId = null;
        $this->resetErrorBag();
    }

    public function edit(int $id): void
    {
        $this->mayManage();

        $post = GalleryPost::query()->with('media')->find($id);

        if (! $post) {
            $this->toastError(__('This post is not there any more.'));

            return;
        }

        $video = $post->media->firstWhere('type', 'youtube');

        $this->viewingId = null;
        $this->editingId = $post->id;
        $this->form = [
            'kind' => $post->kind,
            'title' => (string) $post->title,
            'caption' => (string) $post->caption,
            'posted_at' => $post->posted_at ? Carbon::parse($post->posted_at)->toDateString() : now()->toDateString(),
            'youtube_url' => (string) ($video?->youtube_url ?? ''),
        ];
        $this->forgetPhotos();
        $this->order = $post->kind === 'photos'
            ? $post->media->where('type', 'image')->map(fn (GalleryMedia $m) => 'm'.$m->id)->values()->all()
            : [];
        $this->youtubeId = $video?->youtube_id;
        $this->resetErrorBag();
    }

    /** Cancel: back to the post when it was being changed, else the grid. */
    public function closeForm(): void
    {
        $back = $this->editingId ?: null;

        $this->editingId = null;
        $this->form = [];
        $this->forgetPhotos();
        $this->youtubeId = null;
        $this->resetErrorBag();
        $this->viewingId = $back;
    }

    public function setKind(string $kind): void
    {
        // A post keeps its kind once made; only a new one may switch.
        if ($this->editingId === 0 && in_array($kind, ['photos', 'video'], true)) {
            $this->form['kind'] = $kind;
            $this->resetErrorBag();
        }
    }

    /** Photos picked: checked one by one, then added after those already there. */
    public function updatedUploads(): void
    {
        $this->mayManage();

        $this->validate(
            ['uploads.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:'.self::maxKb()]],
            [
                'uploads.*.image' => __('Pick photos only (JPG, PNG or WebP).'),
                'uploads.*.mimes' => __('Pick photos only (JPG, PNG or WebP).'),
                'uploads.*.max' => __('A photo can be at most :size MB.', ['size' => (int) (self::maxKb() / 1024)]),
            ],
        );

        $room = GalleryService::MAX_PHOTOS - count($this->order);
        $picked = array_values(array_filter($this->uploads, fn ($file) => $file instanceof TemporaryUploadedFile));

        foreach (array_slice($picked, 0, max(0, $room)) as $file) {
            $token = 'n'.$this->nextToken++;
            $this->newPhotos[$token] = $file;
            $this->order[] = $token;
        }

        $this->uploads = [];
        $this->resetErrorBag('photos');

        if (count($picked) > $room) {
            $this->addError('photos', __('A post can have at most :max photos. The first :room were added.', [
                'max' => GalleryService::MAX_PHOTOS,
                'room' => max(0, $room),
            ]));
        }
    }

    /**
     * The order after a drag: only the same tokens, in a new order, are taken.
     *
     * @param  list<string>  $tokens
     */
    public function reorder(array $tokens): void
    {
        $tokens = array_values(array_map('strval', $tokens));

        $same = $tokens;
        $now = $this->order;
        sort($same);
        sort($now);

        if ($same === $now) {
            $this->order = $tokens;
        }
    }

    /** Move one photo a place earlier (-1) or later (+1): the keyboard's and the phone's way. */
    public function move(string $token, int $step): void
    {
        $at = array_search($token, $this->order, true);
        $to = $at === false ? false : $at + ($step < 0 ? -1 : 1);

        if ($at === false || $to < 0 || $to >= count($this->order)) {
            return;
        }

        [$this->order[$at], $this->order[$to]] = [$this->order[$to], $this->order[$at]];
    }

    /** Take a photo out of the post - on Save, so Cancel still keeps it. */
    public function dropPhoto(string $token): void
    {
        $this->order = array_values(array_filter($this->order, fn (string $t) => $t !== $token));
        unset($this->newPhotos[$token]);
    }

    /** The link checked as it is typed, so the preview shows the right video. */
    public function updatedFormYoutubeUrl(): void
    {
        $url = trim((string) ($this->form['youtube_url'] ?? ''));
        $this->resetErrorBag('form.youtube_url');

        $this->youtubeId = $url === '' ? null : YoutubeLink::videoId($url);

        if ($url !== '' && ! $this->youtubeId) {
            $this->addError('form.youtube_url', __('This is not a YouTube video link. Copy the link from YouTube’s Share button.'));
        }
    }

    public function savePost(GalleryService $gallery): void
    {
        $this->mayManage();

        if ($this->editingId === null) {
            return;
        }

        $photos = ($this->form['kind'] ?? 'photos') === 'photos';

        $this->validate([
            'form.kind' => ['required', 'in:photos,video'],
            'form.title' => ['nullable', 'string', 'max:'.GalleryService::MAX_TITLE],
            'form.caption' => ['nullable', 'string', 'max:'.GalleryService::MAX_CAPTION],
            'form.posted_at' => ['required', 'date_format:Y-m-d'],
            'form.youtube_url' => $photos ? ['nullable'] : ['required', 'string', 'max:500'],
        ], [
            'form.title.max' => __('The title can be at most :max characters.', ['max' => GalleryService::MAX_TITLE]),
            'form.caption.max' => __('The description can be at most :max characters.', ['max' => number_format(GalleryService::MAX_CAPTION)]),
            'form.posted_at.required' => __('Pick the post date.'),
            'form.posted_at.date_format' => __('Pick the post date.'),
            'form.youtube_url.required' => __('Paste the YouTube video link.'),
        ]);

        if ($photos && count($this->order) === 0) {
            $this->addError('photos', __('Add at least one photo.'));

            return;
        }

        if ($photos && count($this->order) > GalleryService::MAX_PHOTOS) {
            $this->addError('photos', __('A post can have at most :max photos.', ['max' => GalleryService::MAX_PHOTOS]));

            return;
        }

        if (! $photos) {
            $this->updatedFormYoutubeUrl();

            if (! $this->youtubeId) {
                return;
            }
        }

        $title = trim((string) ($this->form['title'] ?? '')) ?: null;
        $caption = trim((string) ($this->form['caption'] ?? '')) ?: null;
        $postedAt = (string) $this->form['posted_at'];
        $user = auth()->user();
        $editing = $this->editingId;

        $saved = $this->attempt(function () use ($gallery, $photos, $title, $caption, $postedAt, $user, $editing) {
            if (! $editing) {
                return $photos
                    ? $gallery->createPhotos($user, $this->filesInOrder(), $caption, $postedAt, $title)
                    : $gallery->createVideo($user, trim($this->form['youtube_url']), $caption, $postedAt, $title);
            }

            $post = GalleryPost::query()->findOrFail($editing);

            if (! $photos) {
                return $gallery->updatePost($post, $caption, $postedAt, null, [], trim($this->form['youtube_url']), $title);
            }

            return $this->updatePhotos($gallery, $post, $title, $caption, $postedAt);
        });

        if (! $saved) {
            return;
        }

        $this->editingId = null;
        $this->form = [];
        $this->forgetPhotos();
        $this->youtubeId = null;
        $this->viewingId = $editing ? $saved->id : null;
        $this->toast($editing ? __('Post saved.') : __('Posted. Everybody on the app has been told.'));
    }

    /**
     * Change a photo post. The service keeps the listed photos in order and
     * puts new ones after them; when a new photo was dragged in between,
     * a second call puts every photo where it was dragged.
     */
    private function updatePhotos(GalleryService $gallery, GalleryPost $post, ?string $title, ?string $caption, string $postedAt): GalleryPost
    {
        $kept = [];
        $new = [];

        foreach ($this->order as $token) {
            if (str_starts_with($token, 'm')) {
                $kept[] = (int) substr($token, 1);
            } elseif (isset($this->newPhotos[$token])) {
                $new[$token] = $this->newPhotos[$token];
            }
        }

        $post = $gallery->updatePost($post, $caption, $postedAt, $kept, array_values($new), title: $title);

        $wanted = array_values(array_filter($this->order, fn (string $t) => str_starts_with($t, 'm') || isset($new[$t])));
        $asSaved = [...array_map(fn (int $id) => 'm'.$id, $kept), ...array_keys($new)];

        if ($new === [] || $wanted === $asSaved) {
            return $post;
        }

        // The new photos are the last ones on the post, in the order sent.
        $ids = $post->media()->where('type', 'image')->pluck('id')->all();
        $added = array_values(array_slice($ids, count($kept)));
        $idOf = [];

        foreach (array_keys($new) as $i => $token) {
            $idOf[$token] = (int) ($added[$i] ?? 0);
        }

        $inOrder = array_map(fn (string $t) => str_starts_with($t, 'm') ? (int) substr($t, 1) : $idOf[$t], $wanted);

        return $gallery->updatePost($post, $caption, $postedAt, array_values(array_filter($inOrder)));
    }

    /** @return list<TemporaryUploadedFile> */
    private function filesInOrder(): array
    {
        return array_values(array_filter(array_map(fn (string $t) => $this->newPhotos[$t] ?? null, $this->order)));
    }

    // ------------------------------------------------------------- remove

    /**
     * The grid dragged into a new order (post ids, top first). Only the
     * posts on the screen move among themselves; see GalleryService.
     *
     * @param  list<int|string>  $ids
     */
    public function movePosts(array $ids, GalleryService $gallery): void
    {
        $this->mayManage();

        if ($this->attempt(fn () => $gallery->reorderPosts(array_map('intval', $ids))) !== null) {
            $this->toast(__('Order saved.'));
        }
    }

    public function askRemove(int $id): void
    {
        $this->mayManage();

        $this->removingId = GalleryPost::query()->whereKey($id)->exists() ? $id : null;
    }

    public function cancelRemove(): void
    {
        $this->removingId = null;
    }

    public function confirmRemove(GalleryService $gallery): void
    {
        $this->mayManage();

        $post = $this->removingId ? GalleryPost::query()->find($this->removingId) : null;
        $this->removingId = null;

        if (! $post) {
            return;
        }

        if ($this->attempt(fn () => $gallery->remove($post)) !== null) {
            $this->viewingId = null;
            $this->toast(__('Post removed.'));
        }
    }

    // ------------------------------------------------------------ helpers

    /**
     * Run a service call; a refusal shows under its field and as a toast.
     */
    private function attempt(callable $work, bool $manage = true): mixed
    {
        if ($manage) {
            $this->mayManage();
        }

        try {
            return $work() ?? true;
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError(match (true) {
                    $field === 'youtube_url', $field === 'title', $field === 'caption', $field === 'posted_at' => 'form.'.$field,
                    str_starts_with($field, 'photos'), str_starts_with($field, 'media'), str_starts_with($field, 'files') => 'photos',
                    default => $field,
                }, $messages[0]);
            }

            return null;
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return null;
        } catch (RuntimeException $e) {
            report($e);
            $this->toastError(__('The post could not be saved. Please try again.'));

            return null;
        }
    }

    /**
     * Writing is gallery.manage's, checked on every action - mount runs once,
     * and a Livewire call is a fresh request.
     */
    private function mayManage(): void
    {
        abort_unless(auth()->check() && Gate::allows('gallery.manage'), 403);
    }

    private function forgetPhotos(): void
    {
        $this->uploads = [];
        $this->newPhotos = [];
        $this->order = [];
        $this->nextToken = 1;
    }

    private static function maxKb(): int
    {
        return GalleryService::MAX_PHOTO_KB;
    }

    /** @return array{kind: string, title: string, caption: string, posted_at: string, youtube_url: string} */
    private static function blank(): array
    {
        return ['kind' => 'photos', 'title' => '', 'caption' => '', 'posted_at' => now()->toDateString(), 'youtube_url' => ''];
    }

    /**
     * The first $limit posts of the feed. The service hands out pages of at
     * most 50, so a long grid is read FEED_CHUNK at a time.
     *
     * @return array{0: Collection<int, GalleryPost>, 1: int}
     */
    private function feed(GalleryService $gallery, User $user): array
    {
        $posts = collect();
        $total = 0;

        try {
            for ($page = 1; $posts->count() < $this->limit; $page++) {
                Paginator::currentPageResolver(fn () => $page);

                $chunk = $gallery->feed(
                    $user,
                    $this->from ?: null,
                    $this->to ?: null,
                    trim($this->search) ?: null,
                    $this->savedOnly,
                    self::FEED_CHUNK,
                );

                $total = $chunk->total();
                $posts = $posts->concat($chunk->getCollection());

                if ($page >= $chunk->lastPage()) {
                    break;
                }
            }
        } finally {
            // Back to the request's own page for anything else on it.
            Paginator::currentPageResolver(function ($pageName = 'page') {
                $page = request()->input($pageName);

                return filter_var($page, FILTER_VALIDATE_INT) !== false && (int) $page >= 1 ? (int) $page : 1;
            });
        }

        return [$posts->take($this->limit)->values(), $total];
    }

    #[Layout('components.layouts.app')]
    public function render(GalleryService $gallery)
    {
        $user = auth()->user();

        [$posts, $total] = $this->feed($gallery, $user);

        $viewing = $this->viewingId
            ? GalleryPost::query()->with('media')->find($this->viewingId)
            : null;

        $editing = $this->editingId ? GalleryPost::query()->with('media')->find($this->editingId) : null;

        return view('livewire.communication.gallery', [
            'posts' => $posts,
            'total' => $total,
            'hasMore' => $total > $posts->count(),
            'viewing' => $viewing,
            'viewingSaved' => $viewing ? $viewing->saves()->where('user_id', $user->id)->exists() : false,
            'canManage' => Gate::allows('gallery.manage'),
            'editingMedia' => $editing ? $editing->media->keyBy(fn (GalleryMedia $m) => 'm'.$m->id) : collect(),
            'filtered' => $this->from || $this->to || trim($this->search) !== '',
            'maxPhotos' => GalleryService::MAX_PHOTOS,
            'maxTitle' => GalleryService::MAX_TITLE,
            'maxCaption' => GalleryService::MAX_CAPTION,
            'maxPhotoBytes' => self::maxKb() * 1024,
        ])->title(__('Gallery'));
    }
}

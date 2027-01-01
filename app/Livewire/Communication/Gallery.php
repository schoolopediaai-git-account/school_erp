<?php

namespace App\Livewire\Communication;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Gallery\GalleryMedia;
use App\Models\Gallery\GalleryPost;
use App\Models\MediaServerSetting;
use App\Models\User;
use App\Services\Gallery\GalleryService;
use App\Support\Gallery\Mp4Source;
use App\Support\Gallery\YoutubeLink;
use Illuminate\Database\Eloquent\Builder;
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
 * Front desk -> Gallery (docs/design/gallery-plan.md 3, 7).
 *
 * An Instagram-style grid of the school's posts: photos (1 to 10, a slider
 * when more than one) and videos (a YouTube link, an MP4 link or an MP4 file). Everybody with gallery.view reads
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

    /** Which posts: '' all that show today, 'lifetime' or 'ended' - the two are for who may post. */
    #[Url(as: 'show')]
    public string $show = '';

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

    /** @var array{kind: string, title: string, caption: string, posted_at: string, keep: string, show_until: string, video_from: string, youtube_url: string, mp4_url: string} */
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

    /** The MP4 picked in the form (resources/js/mp4-picker.js sends it). */
    public $mp4 = null;

    /** A frame of the MP4 - picked or linked - taken by the browser. */
    public $mp4Poster = null;

    /** @var list<int|float> the MP4's width and height, read by the browser */
    public array $mp4Size = [];

    public function mount(): void
    {
        abort_unless(auth()->check() && Gate::allows('gallery.view'), 403);

        // A shared ?post= link to a post that is gone just opens the grid.
        if ($this->viewingId && ! $this->readable()->whereKey($this->viewingId)->exists()) {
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
        $this->show = '';
        $this->limit = self::PAGE;
    }

    /** The Lifetime or the Ended posts: a list for who may post. */
    public function showOnly(string $show): void
    {
        $this->mayManage();

        $this->savedOnly = false;
        $this->show = in_array($show, [GalleryService::LIFETIME, GalleryService::ENDED], true) ? $show : '';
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
        $this->viewingId = $this->readable()->whereKey($id)->exists() ? $id : null;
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

        $post = $this->readable()->find($id);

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
        $this->forgetFiles();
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

        $video = $post->isVideo() ? $post->media->first() : null;

        $this->viewingId = null;
        $this->editingId = $post->id;
        $this->form = [
            'kind' => $post->kind,
            'title' => (string) $post->title,
            'caption' => (string) $post->caption,
            'posted_at' => $post->posted_at ? Carbon::parse($post->posted_at)->toDateString() : now()->toDateString(),
            'keep' => $post->show_until ? 'date' : 'lifetime',
            'show_until' => (string) $post->show_until?->toDateString(),
            'video_from' => match (true) {
                $video?->isLink() => 'link',
                $video?->isMp4() => 'upload',
                default => 'youtube',
            },
            'youtube_url' => (string) ($video?->youtube_url ?? ''),
            'mp4_url' => $video?->isLink() ? (string) $video->file_url : '',
        ];
        $this->forgetFiles();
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
        $this->forgetFiles();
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

    /** Where the video is: a YouTube link, a link to an MP4, or an MP4 file. */
    public function setVideoFrom(string $from): void
    {
        $this->mayManage();

        if ($this->editingId !== null && in_array($from, ['youtube', 'link', 'upload'], true)) {
            $this->form['video_from'] = $from;
            $this->forgetMp4();
            $this->resetErrorBag(['form.youtube_url', 'form.mp4_url', 'mp4', 'mp4Poster']);
        }
    }

    /** The MP4 checked as soon as it is here. */
    public function updatedMp4(): void
    {
        $this->mayManage();
        $this->resetErrorBag('mp4');

        $mb = MediaServerSetting::current()->videoMb();
        $this->validate(['mp4' => ['nullable', 'file', 'extensions:mp4', 'max:'.$mb * 1024]], [
            'mp4.extensions' => __('Pick an MP4 video.'),
            'mp4.max' => __('The video must be :size MB or smaller.', ['size' => $mb]),
        ]);
    }

    /** The link checked as it is typed; the picture and size taken of the old one go. */
    public function updatedFormMp4Url(): void
    {
        $url = trim((string) ($this->form['mp4_url'] ?? ''));
        $this->resetErrorBag('form.mp4_url');
        $this->forgetMp4();

        if ($url !== '' && ! Mp4Source::isLink($url)) {
            $this->addError('form.mp4_url', __('Paste a link that starts with https:// and ends with .mp4'));
        }
    }

    /** Lifetime, or until a date. The date typed is kept while switching. */
    public function setKeep(string $keep): void
    {
        $this->mayManage();

        if ($this->editingId !== null && in_array($keep, ['lifetime', 'date'], true)) {
            $this->form['keep'] = $keep;
            $this->resetErrorBag('form.show_until');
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
        $from = $photos ? null : ($this->form['video_from'] ?? 'youtube');

        $this->validate([
            'form.kind' => ['required', 'in:photos,video'],
            'form.title' => ['nullable', 'string', 'max:'.GalleryService::MAX_TITLE],
            'form.caption' => ['nullable', 'string', 'max:'.GalleryService::MAX_CAPTION],
            'form.posted_at' => ['required', 'date_format:Y-m-d'],
            'form.keep' => ['required', 'in:lifetime,date'],
            'form.show_until' => ['exclude_unless:form.keep,date', 'required', 'date_format:Y-m-d'],
            'form.video_from' => ['required', 'in:youtube,link,upload'],
            'form.youtube_url' => $from === 'youtube' ? ['required', 'string', 'max:500'] : ['nullable'],
            'form.mp4_url' => $from === 'link' ? ['required', 'string', 'max:500'] : ['nullable'],
            'mp4Poster' => ['nullable', 'image', 'max:1024'],
            'mp4Size' => ['array', 'max:2'],
            'mp4Size.*' => ['numeric'],
        ], [
            'form.title.max' => __('The title can be at most :max characters.', ['max' => GalleryService::MAX_TITLE]),
            'form.caption.max' => __('The description can be at most :max characters.', ['max' => number_format(GalleryService::MAX_CAPTION)]),
            'form.posted_at.required' => __('Pick the post date.'),
            'form.posted_at.date_format' => __('Pick the post date.'),
            'form.show_until.required' => __('Choose the last day this post shows.'),
            'form.show_until.date_format' => __('Choose the last day this post shows.'),
            'form.youtube_url.required' => __('Paste the YouTube video link.'),
            'form.mp4_url.required' => __('Paste the link of the MP4 video.'),
        ]);

        if ($photos && count($this->order) === 0) {
            $this->addError('photos', __('Add at least one photo.'));

            return;
        }

        if ($photos && count($this->order) > GalleryService::MAX_PHOTOS) {
            $this->addError('photos', __('A post can have at most :max photos.', ['max' => GalleryService::MAX_PHOTOS]));

            return;
        }

        if ($from === 'youtube') {
            $this->updatedFormYoutubeUrl();

            if (! $this->youtubeId) {
                return;
            }
        }

        $post = $this->editingId ? GalleryPost::query()->with('media')->find($this->editingId) : null;
        $mp4 = $photos ? null : $this->mp4Source($from, $post);

        if ($from === 'upload' && $mp4 === null && ! ($post?->media->first()?->isMp4() && ! $post->media->first()->isLink())) {
            $this->addError('mp4', __('Choose the MP4 video.'));

            return;
        }

        $title = trim((string) ($this->form['title'] ?? '')) ?: null;
        $caption = trim((string) ($this->form['caption'] ?? '')) ?: null;
        $postedAt = (string) $this->form['posted_at'];
        $until = $this->form['keep'] === 'date' ? (string) $this->form['show_until'] : null;
        $user = auth()->user();
        $editing = $this->editingId;

        $saved = $this->attempt(function () use ($gallery, $photos, $from, $mp4, $title, $caption, $postedAt, $until, $user, $editing) {
            if (! $editing) {
                return match (true) {
                    $photos => $gallery->createPhotos($user, $this->filesInOrder(), $caption, $postedAt, $title, $until),
                    $mp4 !== null => $gallery->createMp4($user, $mp4, $caption, $postedAt, $title, $until),
                    default => $gallery->createVideo($user, trim($this->form['youtube_url']), $caption, $postedAt, $title, $until),
                };
            }

            $post = GalleryPost::query()->findOrFail($editing);

            if (! $photos) {
                return $gallery->updatePost($post, $caption, $postedAt, null, [], $from === 'youtube' ? trim($this->form['youtube_url']) : null, $title, $until, $mp4);
            }

            return $this->updatePhotos($gallery, $post, $title, $caption, $postedAt, $until);
        });

        if (! $saved) {
            return;
        }

        $this->editingId = null;
        $this->form = [];
        $this->forgetFiles();
        $this->youtubeId = null;
        $this->viewingId = $editing ? $saved->id : null;
        $this->toast($editing ? __('Post saved.') : __('Posted. Everybody on the app has been told.'));
    }

    /**
     * The MP4 to save; null when there is none new - a post being changed
     * keeps the file or the link it has.
     */
    private function mp4Source(string $from, ?GalleryPost $post): ?Mp4Source
    {
        $poster = $this->mp4Poster instanceof TemporaryUploadedFile ? $this->mp4Poster : null;
        [$width, $height] = [(int) ($this->mp4Size[0] ?? 0), (int) ($this->mp4Size[1] ?? 0)];

        if ($from === 'upload') {
            return $this->mp4 instanceof TemporaryUploadedFile ? Mp4Source::upload($this->mp4, $poster, $width, $height) : null;
        }

        $url = trim((string) ($this->form['mp4_url'] ?? ''));

        return $from === 'link' && $url !== (string) ($post?->media->first()?->isLink() ? $post->media->first()->file_url : '')
            ? Mp4Source::link($url, $poster, $width, $height)
            : null;
    }

    /**
     * Change a photo post. The service keeps the listed photos in order and
     * puts new ones after them; when a new photo was dragged in between,
     * a second call puts every photo where it was dragged.
     */
    private function updatePhotos(GalleryService $gallery, GalleryPost $post, ?string $title, ?string $caption, string $postedAt, ?string $until): GalleryPost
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

        $post = $gallery->updatePost($post, $caption, $postedAt, $kept, array_values($new), title: $title, showUntil: $until);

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
                    $field === 'youtube_url', $field === 'mp4_url', $field === 'title', $field === 'caption', $field === 'posted_at', $field === 'show_until' => 'form.'.$field,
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

    /** Which list the grid shows. The address may ask for more than this person may see. */
    private function showing(): string
    {
        return Gate::allows('gallery.manage') && in_array($this->show, [GalleryService::LIFETIME, GalleryService::ENDED], true)
            ? $this->show
            : GalleryService::SHOWING;
    }

    /** The posts this person may open: an ended one only with gallery.manage. */
    private function readable(): Builder
    {
        return GalleryPost::query()->unless(Gate::allows('gallery.manage'), fn (Builder $q) => $q->showing());
    }

    private function forgetMp4(): void
    {
        $this->mp4 = null;
        $this->mp4Poster = null;
        $this->mp4Size = [];
    }

    private function forgetFiles(): void
    {
        $this->forgetMp4();
        $this->uploads = [];
        $this->newPhotos = [];
        $this->order = [];
        $this->nextToken = 1;
    }

    private static function maxKb(): int
    {
        return MediaServerSetting::current()->photoMb() * 1024;
    }

    /** @return array{kind: string, title: string, caption: string, posted_at: string, keep: string, show_until: string, video_from: string, youtube_url: string, mp4_url: string} */
    private static function blank(): array
    {
        return ['kind' => 'photos', 'title' => '', 'caption' => '', 'posted_at' => now()->toDateString(), 'keep' => 'lifetime', 'show_until' => '', 'video_from' => 'youtube', 'youtube_url' => '', 'mp4_url' => ''];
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
                    $this->showing(),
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
            ? $this->readable()->with('media')->find($this->viewingId)
            : null;

        $editing = $this->editingId ? GalleryPost::query()->with('media')->find($this->editingId) : null;

        return view('livewire.communication.gallery', [
            'posts' => $posts,
            'total' => $total,
            'hasMore' => $total > $posts->count(),
            'viewing' => $viewing,
            'viewingSaved' => $viewing ? $viewing->saves()->where('user_id', $user->id)->exists() : false,
            'canManage' => Gate::allows('gallery.manage'),
            'showing' => $this->showing(),
            'editingMedia' => $editing ? $editing->media->keyBy(fn (GalleryMedia $m) => 'm'.$m->id) : collect(),
            'filtered' => $this->from || $this->to || trim($this->search) !== '',
            'maxPhotos' => GalleryService::MAX_PHOTOS,
            'maxTitle' => GalleryService::MAX_TITLE,
            'maxCaption' => GalleryService::MAX_CAPTION,
            'maxPhotoBytes' => self::maxKb() * 1024,
            'maxVideoBytes' => MediaServerSetting::current()->videoMb() * 1048576,
            'editingVideo' => $editing?->isVideo() ? $editing->media->first() : null,
            'mp4LinkOk' => Mp4Source::isLink((string) ($this->form['mp4_url'] ?? '')),
        ])->title(__('Gallery'));
    }
}

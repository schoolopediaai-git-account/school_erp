<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\GalleryPostResource;
use App\Models\Gallery\GalleryPost;
use App\Services\Gallery\GalleryService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The app's Gallery tab (docs/design/gallery-plan.md 4): the school's photo
 * and YouTube posts, newest first, and each person's own saved posts.
 *
 * Read and save only. Posting, editing and removing are the website's
 * (gallery.manage), where the photos are picked and resized.
 *
 * Every post goes to everyone (plan 7.3), so there is no audience filter
 * here; what one person saved is theirs alone, and GalleryService::feed()
 * answers `is_saved` for the person asking. The licence (`gallery` module,
 * 403 module_disabled) and `gallery.view` are asked by the routes.
 */
class GalleryController extends Controller
{
    /** Posts on one page unless the app asks for another size. */
    private const PER_PAGE = 12;

    private const MAX_PER_PAGE = 50;

    public function __construct(private readonly GalleryService $gallery) {}

    /** The feed: newest first, optionally between two dates (both included). */
    public function index(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
        ]);

        return GalleryPostResource::collection($this->gallery->feed(
            $request->user(),
            $data['from'] ?? null,
            $data['to'] ?? null,
            perPage: (int) ($data['per_page'] ?? self::PER_PAGE),
        ));
    }

    /** Only the posts this person saved - nobody else's - optionally between two dates. */
    public function saved(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
        ]);

        return GalleryPostResource::collection($this->gallery->feed(
            $request->user(),
            $data['from'] ?? null,
            $data['to'] ?? null,
            savedOnly: true,
            perPage: (int) ($data['per_page'] ?? self::PER_PAGE),
        ));
    }

    /** Mark a post saved. Saving it twice is not an error. */
    public function save(Request $request, int $post): JsonResource
    {
        $model = $this->post($post);
        $this->gallery->save($model, $request->user());

        return $this->answer($model, true);
    }

    /** Take the save mark off. Unsaving one never saved is not an error. */
    public function unsave(Request $request, int $post): JsonResource
    {
        $model = $this->post($post);
        $this->gallery->unsave($model, $request->user());

        return $this->answer($model, false);
    }

    /** A removed (soft-deleted), ended or unknown post is 404 not_found. */
    private function post(int $id): GalleryPost
    {
        return GalleryPost::query()->showing()->with('media')->findOrFail($id);
    }

    private function answer(GalleryPost $post, bool $saved): JsonResource
    {
        $post->setAttribute('is_saved', $saved);

        return new GalleryPostResource($post);
    }
}

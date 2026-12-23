<?php

namespace App\Http\Resources;

use App\Models\Gallery\GalleryPost;
use App\Support\Auth\SignInScreen;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One Gallery post, as the app's feed card draws it (docs/design/gallery-
 * plan.md 4-5): the card header (school name and logo, the date), the media
 * in their order, the caption and this person's own save mark.
 *
 * `school` is the same name and logo the app's sign-in screen shows
 * (SignInScreen::school), worked out once per request, not once per post.
 * `logo_url` is null when the school has no logo; the app then draws the
 * school's initial.
 *
 * @mixin GalleryPost
 */
class GalleryPostResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $postedAt = $this->posted_at;

        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'title' => $this->title,
            'caption' => $this->caption,
            'posted_at' => $postedAt instanceof \DateTimeInterface ? $postedAt->format('Y-m-d') : ($postedAt ? substr((string) $postedAt, 0, 10) : null),
            'is_saved' => (bool) $this->getAttribute('is_saved'),
            // More than one photo: the app shows a slider with dots and "2/5".
            'is_group' => $this->isGroup(),
            'school' => self::school($request),
            'media' => GalleryMediaResource::collection($this->media),
        ];
    }

    /** @return array{name: string, logo_url: string|null} */
    private static function school(Request $request): array
    {
        if (! $request->attributes->has('gallery.school')) {
            $school = app(SignInScreen::class)->school();
            $request->attributes->set('gallery.school', [
                'name' => $school['name'],
                'logo_url' => $school['logo_url'],
            ]);
        }

        return $request->attributes->get('gallery.school');
    }
}

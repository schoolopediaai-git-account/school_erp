<?php

namespace App\Services\Chatbot\Data\Topics;

use App\Models\Gallery\GalleryPost;
use App\Services\Chatbot\Access;
use App\Services\Chatbot\Data\Ask;
use App\Services\Chatbot\Data\Topic;
use App\Support\Chatbot\ChatReply;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Gallery for the chatbot (docs/design/gallery-plan.md): what the school
 * posted lately, and how many posts the asking person saved.
 *
 * Every post goes to everyone (plan 7, Q3), so staff, parents and students
 * all ask the same questions - anybody holding gallery.view, which the
 * licence takes away with the module. A person's saves are their own: only
 * their own count ever comes back. Someone who can post (gallery.manage)
 * also hears how many posts went up this month.
 *
 * Read only. The "how do I post" side is the help pages'; none of the word
 * groups below holds "how", "add" or "post a", so "how do I add photos to the
 * gallery?" stays a help question.
 */
final class Gallery extends Topic
{
    private const GALLERY = ['gallery', 'photo gallery', 'school gallery', 'gallery post', 'gallery posts'];

    /** How many posts the "latest" answer lists. */
    private const LATEST = 5;

    public function __construct(private readonly Access $access) {}

    public function questions(): array
    {
        return [
            'gallery_saved' => [
                'label' => 'How many Gallery posts have I saved?',
                'audience' => 'all',
                'abilities' => ['gallery.view'],
                'words' => [
                    self::GALLERY,
                    ['saved', 'save', 'saves', 'bookmark', 'bookmarked', 'bookmarks'],
                ],
                'examples' => ['How many Gallery posts have I saved?', 'My saved gallery posts', 'Show my gallery bookmarks'],
                'description' => 'How many Gallery posts the asking person saved, and the latest few of them. Saves are private: only the asking person\'s own.',
                'properties' => [],
            ],
            'gallery_latest' => [
                'label' => 'What is new in the Gallery?',
                'audience' => 'all',
                'abilities' => ['gallery.view'],
                'words' => [
                    self::GALLERY,
                    ['new', 'latest', 'recent', 'today', 'week', 'month', 'photos', 'photo', 'pictures', 'videos', 'video', 'show', 'list', 'count', 'any', 'what'],
                ],
                'examples' => ['What is new in the Gallery?', 'Latest photos in the gallery', 'Any new gallery videos this week?'],
                'description' => 'The school\'s latest Gallery posts (photos and YouTube videos), newest first, with how many went up in the last 30 days.',
                'properties' => [],
            ],
        ];
    }

    public function answer(Ask $ask): ChatReply
    {
        return $ask->question === 'gallery_saved' ? $this->saved($ask) : $this->latest($ask);
    }

    private function latest(Ask $ask): ChatReply
    {
        $link = $this->link($ask->user, 'Open Gallery', 'communication.gallery', [], 'gallery.view');
        $since = CarbonImmutable::today()->subDays(30)->toDateString();
        $recent = GalleryPost::query()->showing()->whereDate('posted_at', '>=', $since)->count();
        $posts = GalleryPost::query()->showing()->withCount('media')->newestFirst()->limit(self::LATEST)->get();

        if ($posts->isEmpty()) {
            return $this->answered($ask, 'Nothing has been posted in the Gallery yet.', [$link]);
        }

        $text = $recent === 0
            ? 'Nothing new in the Gallery in the last 30 days. The latest posts:'
            : $recent.' '.($recent === 1 ? 'post' : 'posts').' in the Gallery in the last 30 days. The latest:';

        $text .= "\n".$posts->map(fn (GalleryPost $post) => '- '.$this->line($post))->implode("\n");

        if ($this->access->allows($ask->user, 'gallery.manage')) {
            $month = GalleryPost::query()
                ->whereDate('posted_at', '>=', CarbonImmutable::today()->startOfMonth()->toDateString())
                ->count();
            $text .= "\n".'Posted this month: '.$month.'.';
        }

        return $this->answered($ask, $text, [$link]);
    }

    private function saved(Ask $ask): ChatReply
    {
        $link = $this->link($ask->user, 'Open Gallery', 'communication.gallery', [], 'gallery.view');

        // Saves of posts still up - a removed or ended post leaves every list.
        $posts = GalleryPost::query()
            ->showing()
            ->withCount('media')
            ->whereHas('saves', fn ($q) => $q->where('user_id', $ask->user->id))
            ->newestFirst()
            ->get();

        if ($posts->isEmpty()) {
            return $this->answered($ask, 'You have not saved any Gallery post yet. Tap the bookmark under a post to save it.', [$link]);
        }

        $count = $posts->count();
        $text = 'You have saved '.$count.' Gallery '.($count === 1 ? 'post' : 'posts').'. The latest:'."\n"
            .$posts->take(self::LATEST)->map(fn (GalleryPost $post) => '- '.$this->line($post))->implode("\n");

        return $this->answered($ask, $text, [$link]);
    }

    /** "12/11/2026 - 4 photos - Annual day rehearsal" */
    private function line(GalleryPost $post): string
    {
        $what = $post->isVideo()
            ? 'video'
            : ((int) $post->media_count === 1 ? '1 photo' : (int) $post->media_count.' photos');
        $caption = trim((string) ($post->title ?: $post->caption));

        return $post->posted_at->format('d/m/Y').' - '.$what.($caption !== '' ? ' - '.Str::limit(preg_replace('/\s+/u', ' ', $caption) ?? $caption, 60) : '');
    }
}

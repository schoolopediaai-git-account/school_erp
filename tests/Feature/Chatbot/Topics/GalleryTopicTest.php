<?php

use App\Models\Role;
use App\Models\User;
use App\Services\Chatbot\Ai\AnswerTools;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\Data\DataTopics;
use App\Services\Gallery\GalleryService;
use App\Support\Access\RoleAbilities;
use App\Support\Chatbot\ChatReply;

require_once __DIR__.'/../fixture.php';

/*
| The Gallery questions (Data/Topics/Gallery.php): what is new in the Gallery,
| and how many posts the asking person saved - only their own saves.
|
| Wednesday 9 September 2026 (the chatbot fixture).
*/

beforeEach(function () {
    chatbotSchool($this);
    app(DataTopics::class)->forget();

    $this->ask = function (User $user, string $text): ChatReply {
        $this->actingAs($user);

        return app(ChatbotService::class)->ask($user, $text, null);
    };

    $gallery = app(GalleryService::class);
    $this->old = $gallery->createVideo($this->admin, 'https://youtu.be/dQw4w9WgXcQ', 'Science fair', '2026-07-01');
    $this->new = $gallery->createVideo($this->admin, 'https://youtu.be/dQw4w9WgXcQ', 'Sports day', '2026-09-05');
});

it('lists the latest posts, with the month count only for someone who can post', function () {
    $reply = ($this->ask)($this->teacher, 'what is new in the gallery');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:gallery_latest')
        ->and($reply->text)->toContain('1 post in the Gallery in the last 30 days')
        ->and($reply->text)->toContain('05/09/2026 - video - Sports day')
        ->and($reply->text)->toContain('Science fair')
        ->and($reply->text)->not->toContain('Posted this month');

    expect(($this->ask)($this->admin, 'latest photos in the gallery')->text)->toContain('Posted this month: 1.');
});

it('counts only my own saved posts', function () {
    app(GalleryService::class)->save($this->new, $this->teacher);
    app(GalleryService::class)->save($this->old, $this->admin);

    $reply = ($this->ask)($this->teacher, 'my saved gallery posts');

    expect($reply->matchedKey)->toBe('intent:gallery_saved')
        ->and($reply->text)->toContain('You have saved 1 Gallery post')
        ->and($reply->text)->toContain('Sports day')
        ->and($reply->text)->not->toContain('Science fair');

    $parent = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'parent'], ['name' => 'Parent', 'scope' => 'parent'])->id]);
    app(RoleAbilities::class)->forget();

    $run = app(AnswerTools::class)->run($parent, true, 'gallery_saved', []);
    expect($run['ok'])->toBeTrue();
});

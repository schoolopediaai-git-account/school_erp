<?php

namespace App\Services\Chatbot;

use App\Models\User;
use App\Support\Chatbot\ChatReply;
use App\Support\Navigation\Menu;

/**
 * Written answers: a help article as a step-by-step guide, and "where is
 * this screen" from the menu.
 *
 * A step that is somebody else's job (`step-ability`), or that opens a
 * screen the person cannot open, keeps its text - so the whole process still
 * makes sense - but loses its link and says who does it (plan §3.2): the
 * roles that hold the ability, or, when no role does, the permission.
 *
 * A parent reads only parent articles, and staff only staff ones.
 */
final class HelpAnswers
{
    /** At most this many roles are named on a step that is someone else's job. */
    private const MAX_ROLES = 4;

    public function __construct(
        private readonly HelpLibrary $library,
        private readonly Access $access,
    ) {}

    /**
     * Every "where is" entry.
     *
     * @return list<array{key: string, label: string, path: string, route: string, ability: string}>
     */
    public function menuEntries(): array
    {
        $entries = [];

        foreach (Menu::sections() as $heading => $items) {
            foreach ($items as $item) {
                // A page once: the Accounts dropdowns open pages listed
                // above them in the same group.
                if ($item['route'] !== null && $item['ready'] && ! isset($entries['menu:'.$item['route']])) {
                    $entries['menu:'.$item['route']] = [
                        'key' => 'menu:'.$item['route'],
                        'label' => $item['label'],
                        'path' => $heading.' → '.$item['label'],
                        'route' => $item['route'],
                        'ability' => $item['ability'],
                    ];
                }
            }
        }

        return array_values($entries);
    }

    /** @return array{key: string, label: string, path: string, route: string, ability: string}|null */
    public function menuEntry(string $key): ?array
    {
        foreach ($this->menuEntries() as $entry) {
            if ($entry['key'] === $key) {
                return $entry;
            }
        }

        return null;
    }

    /** Whether the person may read this answer at all. */
    public function allows(User $user, string $key): bool
    {
        if (str_starts_with($key, 'menu:')) {
            $entry = $this->menuEntry($key);

            return $entry !== null && $this->access->allows($user, $entry['ability']);
        }

        $article = $this->library->find($key);

        return $article !== null && $this->visible($user, $article);
    }

    /**
     * An article is for this person when it is written for their audience
     * (parent or staff) and they hold its ability.
     *
     * @param  array{audience?: string, ability: string}  $article
     */
    private function visible(User $user, array $article): bool
    {
        $forParents = ($article['audience'] ?? 'staff') === 'parent';

        return $forParents === $this->access->isParent($user) && $this->access->allows($user, $article['ability']);
    }

    public function answer(User $user, string $key, string $language): ?ChatReply
    {
        if (str_starts_with($key, 'menu:')) {
            $entry = $this->menuEntry($key);

            if ($entry === null || ! $this->access->allows($user, $entry['ability'])) {
                return null;
            }

            return new ChatReply(
                ChatReply::ANSWERED,
                $language,
                Phrases::get('where_is', $language, ['label' => $entry['label'], 'path' => $entry['path']]),
                links: [['label' => Phrases::get('open_screen', $language, ['screen' => $entry['label']]), 'url' => route($entry['route'])]],
                matchedKey: $key,
            );
        }

        $article = $this->library->find($key);

        if ($article === null || ! $this->visible($user, $article)) {
            return null;
        }

        $steps = $this->steps($user, $key, $language);
        $lines = [];

        if ($steps !== []) {
            $lines[] = Phrases::get(count($steps) === 1 ? 'help_intro_one' : 'help_intro', $language, [
                'title' => $article['title'],
                'count' => count($steps),
            ]);

            // A short note after the steps ("Linked children share one Parent ID") is worth keeping.
            $note = trim(explode("\n\n", $article['body'])[0] ?? '');

            if ($note !== '' && mb_strlen($note) <= 400) {
                $lines[] = $note;
            }
        } else {
            $lines[] = Phrases::get('help_text', $language, ['title' => $article['title']]);

            $lines[] = $this->clip($article['body'], 1500);
        }

        // Sent apart from the text, so the chat can put them after the steps.
        $tips = array_map(fn (string $tip) => $this->clip($tip, 260), $article['tips']);

        $links = [];

        if ($article['route'] !== null && $this->access->allows($user, $article['routeAbility'])) {
            $links[] = ['label' => Phrases::get('open_screen', $language, ['screen' => $this->screenLabel($article['route'])]), 'url' => route($article['route'])];
        }

        return new ChatReply(ChatReply::ANSWERED, $language, implode("\n\n", $lines), steps: $steps, links: $links, matchedKey: $key, tips: array_values($tips));
    }

    /**
     * An article's steps as this person sees them.
     *
     * @return list<array{text: string, url: ?string}>
     */
    public function steps(User $user, string $key, string $language = 'en'): array
    {
        $article = $this->library->find($key);

        if ($article === null || ! $this->visible($user, $article)) {
            return [];
        }

        $out = [];

        foreach ($article['steps'] as $step) {
            $blocker = null;

            if ($step['ability'] !== null && ! $this->access->allows($user, $step['ability'])) {
                $blocker = $step['ability'];
            } elseif ($step['route'] !== null && ! $this->access->allows($user, $step['routeAbility'])) {
                $blocker = $step['routeAbility'];
            }

            $out[] = $blocker !== null
                ? ['text' => $this->doneBy((string) $blocker, $language).$step['text'], 'url' => null]
                : ['text' => $step['text'], 'url' => $step['route'] !== null ? route($step['route']) : null];
        }

        return $out;
    }

    /**
     * "(Done by Accountant, Admin) " - the roles that hold the ability; the
     * permission's own name when no role holds it, so the person still knows
     * what to ask for.
     */
    private function doneBy(string $ability, string $language): string
    {
        $roles = $this->access->rolesWith($ability);

        // A page most roles have would name a dozen; the first few (the
        // roles' own order puts the senior ones first) and how many more.
        $named = count($roles) > self::MAX_ROLES
            ? implode(', ', array_slice($roles, 0, self::MAX_ROLES)).' +'.(count($roles) - self::MAX_ROLES)
            : implode(', ', $roles);

        return $roles !== []
            ? Phrases::get('step_by_role', $language, ['roles' => $named])
            : Phrases::get('step_by_other', $language, ['permission' => $this->access->label($ability)]);
    }

    private function screenLabel(string $route): string
    {
        foreach (Menu::sections() as $items) {
            foreach ($items as $item) {
                if ($item['route'] === $route) {
                    return $item['label'];
                }
            }
        }

        return $route;
    }

    private function clip(string $text, int $max): string
    {
        return mb_strlen($text) <= $max ? $text : rtrim(mb_substr($text, 0, $max - 1)).'…';
    }
}

<?php

namespace App\Services\Chatbot;

use App\Support\Navigation\Menu;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * The "how do I" answers, read straight from docs/help/*.md.
 *
 * Each `## ` section of a help doc is one article (key
 * `help:<file>#<slug>`), its numbered lines are the steps, and a bold
 * "Academics → Students" path in a step is the screen that step opens. The
 * help doc is the guide - nobody writes the chatbot's answers a second time,
 * and a corrected help doc is a corrected answer on the next request (the
 * cache is keyed on the files' modification times).
 *
 * Who may read an article: the `<!-- ability: x -->` marker under its
 * heading; else the screen its first menu path names, when that screen
 * belongs to the doc (front-matter `abilities` or `screens`); else the doc's
 * first ability. A step marked `<!-- step-ability: x -->` is somebody else's
 * job - the engine still shows it, without its link, saying who does it.
 *
 * "Things that go wrong" is not an answer of its own: its bullets ride along
 * with the doc's other articles as tips.
 *
 * English only (owner, 2026-10-22): the chatbot no longer reads the Hinglish
 * translations in docs/help/hinglish/.
 * Who an article is for: front-matter `audience: parent` makes the doc's
 * articles parents' only; every other doc is staff's.
 */
#[Scoped]
final class HelpLibrary
{
    /** @var list<array<string, mixed>>|null */
    private ?array $articles = null;

    /**
     * Every article, parsed.
     *
     * @return list<array{key: string, file: string, title: string, audience: string, ability: string, steps: list<array{text: string, ability: ?string, route: ?string, routeAbility: ?string}>, body: string, tips: list<string>, route: ?string, routeAbility: ?string, keywords: list<string>, screens: list<string>}>
     */
    public function articles(): array
    {
        if ($this->articles !== null) {
            return $this->articles;
        }

        $dir = rtrim((string) (config('chatbot.help_path') ?: base_path('docs/help')), '/\\');
        $files = [];
        $names = (array) config('chatbot.help_docs', []);

        // '*': every guide in docs/help, so a new module's doc is read the day
        // it is written.
        if (in_array('*', $names, true)) {
            $names = array_map(fn (string $path) => basename($path, '.md'), glob($dir.'/*.md') ?: []);
        }

        foreach ($names as $name) {
            $path = $dir.'/'.$name.'.md';

            if (is_file($path)) {
                $files[(string) $name] = $path;
            }
        }

        // One cache entry per doc, keyed on its modification time: a corrected
        // doc is a corrected answer on the next request. Per doc, not one
        // entry for all, so no row outgrows a database cache packet
        // (max_allowed_packet). "v3": the article's shape changed (English
        // only), so no older entry is reused.
        $keys = [];

        foreach ($files as $name => $path) {
            $keys[$name] = 'chatbot.help.v3.'.md5($name.'|'.filemtime($path));
        }

        // One read for every doc.
        $cached = $keys === [] ? [] : Cache::many(array_values($keys));
        $all = [];

        foreach ($files as $name => $path) {
            $articles = $cached[$keys[$name]] ?? null;

            if (! is_array($articles)) {
                $articles = $this->parse((string) $name, (string) file_get_contents($path));
                Cache::forever($keys[$name], $articles);
            }

            array_push($all, ...$articles);
        }

        /** @var list<array{key: string, file: string, title: string, audience: string, ability: string, steps: list<array{text: string, ability: ?string, route: ?string, routeAbility: ?string}>, body: string, tips: list<string>, route: ?string, routeAbility: ?string, keywords: list<string>, screens: list<string>}> $all */
        return $this->articles = $all;
    }

    /**
     * One article.
     *
     * @return array{key: string, file: string, title: string, audience: string, ability: string, steps: list<array{text: string, ability: ?string, route: ?string, routeAbility: ?string}>, body: string, tips: list<string>, route: ?string, routeAbility: ?string, keywords: list<string>, screens: list<string>}|null
     */
    public function find(string $key): ?array
    {
        foreach ($this->articles() as $article) {
            if ($article['key'] === $key) {
                return $article;
            }
        }

        return null;
    }

    /**
     * One doc's articles.
     *
     * @return list<array<string, mixed>>
     */
    private function parse(string $file, string $markdown): array
    {
        [$front, $parts] = $this->split($markdown);

        $abilities = $front['abilities'] ?? [];
        $screenRoutes = array_values(array_filter(array_map(fn (string $uri) => $this->routeForUri($uri), $front['screens'] ?? [])));
        $keywords = $front['keywords'] ?? [];

        // A parent article is one written for parents alone; a doc for
        // "teacher, principal, parent" is a staff doc that mentions parents.
        $audience = array_values(array_filter(array_map(
            fn (string $a) => mb_strtolower(trim($a)),
            explode(',', implode(',', $front['audience'] ?? [])),
        )));
        $audience = $audience !== [] && array_diff($audience, ['parent', 'parents']) === [] ? 'parent' : 'staff';

        $sections = [];

        /** @var list<string> $tips */
        $tips = [];

        foreach ($parts as [$heading, $body]) {
            // A tip section is known by its heading.
            if (in_array(mb_strtolower($heading), (array) config('chatbot.tip_sections', []), true)) {
                array_push($tips, ...$this->tipLines($body));

                continue;
            }

            $sections[] = [$heading, $body];
        }

        $articles = [];

        foreach ($sections as [$heading, $body]) {
            $marker = $this->abilityMarker($body);
            [$steps, $paragraphs] = $this->steps($body);
            $firstPath = $this->firstMenuPath($body);

            $pathAbility = null;

            if ($firstPath !== null && (in_array($firstPath['ability'], $abilities, true) || in_array($firstPath['route'], $screenRoutes, true))) {
                $pathAbility = $firstPath['ability'];
            }

            $route = $firstPath['route'] ?? null;
            $routeAbility = $firstPath['ability'] ?? null;

            if ($route === null && $screenRoutes !== []) {
                $route = $screenRoutes[0];
                $routeAbility = $this->abilityForRoute($route);
            }

            $articles[] = [
                'key' => 'help:'.$file.'#'.Str::slug($heading),
                'file' => $file,
                'title' => $this->plain($heading),
                'audience' => $audience,
                'ability' => $marker ?? $pathAbility ?? ($abilities[0] ?? 'dashboard.view'),
                'steps' => $steps,
                'body' => $paragraphs,
                'tips' => [],
                'route' => $route,
                'routeAbility' => $routeAbility,
                'keywords' => [],
                'screens' => $screenRoutes,
            ];
        }

        // Each keyword phrase goes to the article it overlaps most (title
        // first), so "add student" lifts "Add a new student" and not every
        // article of the doc. One that overlaps none goes to all of them.
        foreach ($keywords as $phrase) {
            $words = array_filter(explode(' ', mb_strtolower($phrase)));
            $best = [];
            $bestScore = 0;

            foreach ($articles as $i => $article) {
                $title = mb_strtolower($article['title']);
                $score = 0;

                foreach ($words as $w) {
                    if (mb_strlen($w) > 2 && str_contains($title, rtrim($w, 's'))) {
                        $score += 2;
                    }
                }

                if ($score > $bestScore) {
                    $best = [$i];
                    $bestScore = $score;
                } elseif ($score === $bestScore && $score > 0) {
                    $best[] = $i;
                }
            }

            foreach ($best === [] ? array_keys($articles) : $best as $i) {
                $articles[$i]['keywords'][] = $phrase;
            }
        }

        // Tips: those that share words with the article, at most three.
        foreach ($articles as $i => $article) {
            $own = $this->wordSet($article['title'].' '.implode(' ', array_column($article['steps'], 'text')));
            $scored = [];

            foreach ($tips as $tip) {
                $overlap = count(array_intersect_key($own, $this->wordSet($tip)));

                if ($overlap >= 2) {
                    $scored[] = [$overlap, $tip];
                }
            }

            usort($scored, fn ($a, $b) => $b[0] <=> $a[0]);
            $scored = array_slice($scored, 0, 3);
            $articles[$i]['tips'] = array_column($scored, 1);
        }

        return $articles;
    }

    /**
     * A doc's front matter, and its `## ` sections as [heading, body]. The
     * text above the first one is the doc's intro, not an answer.
     *
     * @return array{0: array<string, list<string>>, 1: list<array{0: string, 1: string}>}
     */
    private function split(string $markdown): array
    {
        $markdown = str_replace("\r\n", "\n", $markdown);
        $front = [];

        if (preg_match('/^---\n(.*?)\n---\n/s', $markdown, $m)) {
            $front = $this->frontMatter($m[1]);
            $markdown = substr($markdown, strlen($m[0]));
        }

        $parts = preg_split('/^## +/m', $markdown) ?: [];
        array_shift($parts);

        $sections = [];

        foreach ($parts as $part) {
            [$heading, $body] = array_pad(explode("\n", $part, 2), 2, '');
            $sections[] = [trim($heading), $body];
        }

        return [$front, $sections];
    }

    private function abilityMarker(string $body): ?string
    {
        return preg_match('/<!--\s*ability:\s*([\w.:\-]+)\s*-->/', $body, $m) ? $m[1] : null;
    }

    /**
     * The numbered steps, and the remaining text as plain paragraphs.
     *
     * @return array{0: list<array{text: string, ability: ?string, route: ?string, routeAbility: ?string}>, 1: string}
     */
    private function steps(string $body): array
    {
        $steps = [];
        $other = [];
        $current = null;

        foreach (explode("\n", $body) as $line) {
            if (preg_match('/^\s{0,3}\d+\.\s+(.*)$/', $line, $m)) {
                if ($current !== null) {
                    $steps[] = $current;
                }

                $current = $m[1];

                continue;
            }

            if ($current !== null && $line !== '' && preg_match('/^\s+\S/', $line)) {
                $current .= "\n".trim($line);

                continue;
            }

            if ($current !== null) {
                $steps[] = $current;
                $current = null;
            }

            $other[] = $line;
        }

        if ($current !== null) {
            $steps[] = $current;
        }

        $parsed = array_map(function (string $raw) {
            $ability = preg_match('/<!--\s*step-ability:\s*([\w.:\-]+)\s*-->/', $raw, $m) ? $m[1] : null;
            $path = $this->firstMenuPath($raw);

            return [
                'text' => $this->plain($raw),
                'ability' => $ability,
                'route' => $path['route'] ?? null,
                'routeAbility' => $path['ability'] ?? null,
            ];
        }, $steps);

        return [$parsed, $this->plain(implode("\n", $other))];
    }

    /** @return list<string> one plain line per bullet or table row */
    private function tipLines(string $body): array
    {
        $lines = [];
        $current = null;
        $all = explode("\n", $body);

        foreach ($all as $n => $line) {
            // A table's header row - the row right above its |---| rule - is
            // not a tip, in whatever language it is written.
            if (preg_match('/^\|.*\|\s*$/', $line) && preg_match('/^\|[-:\s|]+\|\s*$/', $all[$n + 1] ?? '')) {
                if ($current !== null) {
                    $lines[] = $current;
                    $current = null;
                }

                continue;
            }

            if (preg_match('/^\s*[-*]\s+(.*)$/', $line, $m)) {
                if ($current !== null) {
                    $lines[] = $current;
                }
                $current = $m[1];

                continue;
            }

            if (preg_match('/^\|(.*)\|\s*$/', $line, $m)) {
                if ($current !== null) {
                    $lines[] = $current;
                    $current = null;
                }
                $cells = array_map('trim', explode('|', $m[1]));

                // The header and the |---| rule are not tips.
                if (! preg_match('/^[-:\s|]+$/', $m[1]) && ! in_array('What you see', $cells, true)) {
                    $lines[] = implode(' — ', $cells);
                }

                continue;
            }

            if ($current !== null && trim($line) !== '') {
                $current .= ' '.trim($line);
            } elseif ($current !== null) {
                $lines[] = $current;
                $current = null;
            }
        }

        if ($current !== null) {
            $lines[] = $current;
        }

        return array_map(fn (string $l) => $this->plain($l), $lines);
    }

    /**
     * The first bold "Group → Page" path that is a real menu entry.
     *
     * @return array{route: string, ability: string}|null
     */
    private function firstMenuPath(string $text): ?array
    {
        if (! preg_match_all('/\*\*([^*]+?→[^*]+?)\*\*/u', $text, $matches)) {
            return null;
        }

        foreach ($matches[1] as $path) {
            $parts = array_map(fn ($p) => trim($p, " \t.:,"), explode('→', $path));
            $found = $this->menuEntry($parts[0], (string) end($parts));

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /** @return array{route: string, ability: string}|null */
    private function menuEntry(string $group, string $label): ?array
    {
        $byLabel = null;

        foreach (Menu::sections() as $heading => $items) {
            foreach ($items as $item) {
                if (! $item['ready'] || $item['route'] === null) {
                    continue;
                }

                if (mb_strtolower($item['label']) === mb_strtolower($label)) {
                    $hit = ['route' => $item['route'], 'ability' => $item['ability']];

                    if (mb_strtolower((string) $heading) === mb_strtolower($group)) {
                        return $hit;
                    }

                    $byLabel ??= $hit;
                }
            }
        }

        return $byLabel;
    }

    private function abilityForRoute(string $route): ?string
    {
        foreach (Menu::sections() as $items) {
            foreach ($items as $item) {
                if ($item['route'] === $route) {
                    return $item['ability'];
                }
            }
        }

        return null;
    }

    /** A front-matter screen ("/students") to its route name; one with a parameter or a query is skipped. */
    private function routeForUri(string $uri): ?string
    {
        if (str_contains($uri, '{') || str_contains($uri, '?')) {
            return null;
        }

        $uri = trim($uri, '/');

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (trim($route->uri(), '/') === $uri && in_array('GET', $route->methods(), true) && $route->getName()) {
                return $route->getName();
            }
        }

        return null;
    }

    /**
     * The tiny YAML the help docs use: scalars, [inline, lists] and "- item" lists.
     *
     * @return array<string, list<string>>
     */
    private function frontMatter(string $yaml): array
    {
        $out = [];
        $key = null;

        foreach (explode("\n", $yaml) as $line) {
            if (preg_match('/^(\w+):\s*(.*)$/', $line, $m)) {
                $key = $m[1];
                $value = trim($m[2]);
                $out[$key] = [];

                if (preg_match('/^\[(.*)\]$/', $value, $l)) {
                    $out[$key] = array_values(array_filter(array_map('trim', explode(',', $l[1]))));
                } elseif ($value !== '') {
                    $out[$key] = [$value];
                }

                continue;
            }

            if ($key !== null && preg_match('/^\s*-\s+(.*)$/', $line, $m)) {
                $out[$key][] = trim($m[1]);
            }
        }

        return $out;
    }

    /** Markdown to plain text: no bold, no comments, tables as dashes. */
    private function plain(string $text): string
    {
        $text = (string) preg_replace('/<!--.*?-->/s', '', $text);
        $text = str_replace(['**', '`'], '', $text);
        $text = (string) preg_replace('/(?<![\w*])\*([^*\n]+)\*(?![\w*])/u', '$1', $text);

        $lines = [];

        foreach (explode("\n", $text) as $line) {
            if (preg_match('/^\|(.*)\|\s*$/', $line, $m)) {
                if (preg_match('/^[-:\s|]+$/', $m[1])) {
                    continue;
                }
                $line = implode(' — ', array_map('trim', explode('|', $m[1])));
            }

            $lines[] = rtrim($line);
        }

        $text = trim(implode("\n", $lines));

        return (string) preg_replace("/\n{3,}/", "\n\n", $text);
    }

    /** @return array<string, true> lowercase words of four letters or more */
    private function wordSet(string $text): array
    {
        preg_match_all('/[a-z]{4,}/', mb_strtolower($text), $m);

        return array_fill_keys(array_diff($m[0], ['that', 'this', 'with', 'from', 'they', 'their', 'there', 'have', 'only', 'when', 'what', 'press', 'pick']), true);
    }
}

<?php

namespace App\Support\SmartClass;

use App\Models\User;
use App\Services\SmartClass\GameCatalogue;
use App\Support\License\LicenseModules;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Gate;
use Insidedigit\ErpLicence\License;

/**
 * The Smart class sub-modules one person may use, and whether each is open
 * or still "Coming soon" (docs/design/smart-class-elibrary-plan.md 11.0).
 *
 * One answer for the sidebar, the Coming soon page and the app's
 * `GET /api/v1/smart-class/modules`, so the three cannot disagree:
 *
 *  - A sub-module whose licence code is off (smart_class, or its own code)
 *    or whose ability the person lacks is not in the list at all.
 *  - E-library is `ready`: its own pages say when nothing is uploaded yet.
 *  - Games is `ready` once the person has at least one game they may play
 *    (GameCatalogue::countFor, smart-class-games-plan.md 9.2), `coming_soon`
 *    before that.
 *  - Quiz has no content table yet, so it is always Coming soon.
 *
 * Every word (label, badge, message) comes from __() and so from hi.json -
 * the app shows them as they come (plan 10B).
 */
class SmartClassModules
{
    public const READY = 'ready';

    public const COMING_SOON = 'coming_soon';

    /**
     * code => [licence code, abilities that open it (staff/student, parent), route name].
     *
     * @var array<string, array{licence: string, abilities: list<string>, route: string}>
     */
    private const MODULES = [
        'elibrary' => ['licence' => 'smart_elibrary', 'abilities' => ['elibrary.view', 'elibrary.child'], 'route' => 'smartclass.elibrary'],
        'games' => ['licence' => 'smart_games', 'abilities' => ['games.view', 'games.child'], 'route' => 'smartclass.games'],
        'quiz' => ['licence' => 'smart_quiz', 'abilities' => ['quiz.view', 'quiz.child'], 'route' => 'smartclass.quiz'],
    ];

    /**
     * The sub-modules this person may use, in menu order.
     *
     * @return list<array{code: string, label: string, status: string, badge: ?string, message: ?string, route: string}>
     */
    public function forUser(?User $user): array
    {
        if ($user === null) {
            return [];
        }

        $disabled = app(License::class)->current()->disabledModules();
        $gate = Gate::forUser($user);
        $out = [];

        foreach (self::MODULES as $code => $module) {
            if (in_array('smart_class', $disabled, true) || in_array($module['licence'], $disabled, true)) {
                continue;
            }

            $abilities = array_values(array_filter($module['abilities'],
                fn (string $ability) => ! LicenseModules::isOff($ability, $disabled)));

            if ($abilities === [] || ! $gate->any($abilities)) {
                continue;
            }

            $ready = $this->hasContent($code, $user);

            $out[] = [
                'code' => $code,
                'label' => $this->label($code),
                'status' => $ready ? self::READY : self::COMING_SOON,
                'badge' => $ready ? null : __('Coming soon'),
                'message' => $ready ? null : $this->message($code),
                'route' => $module['route'],
            ];
        }

        return $out;
    }

    /**
     * One sub-module for this person, or null when it is not theirs to use.
     *
     * @return array{code: string, label: string, status: string, badge: ?string, message: ?string, route: string}|null
     */
    public function find(?User $user, string $code): ?array
    {
        foreach ($this->forUser($user) as $module) {
            if ($module['code'] === $code) {
                return $module;
            }
        }

        return null;
    }

    /** Whether the sidebar draws this sub-module's entry with the Coming soon badge. */
    public function isComingSoon(?User $user, string $code): bool
    {
        return ($this->find($user, $code)['status'] ?? null) === self::COMING_SOON;
    }

    /** @var array<int, bool> games ready or not, per login, for this request */
    private array $games = [];

    /**
     * Whether there is something this person may open: E-library always (its
     * pages say when it is empty), Games when one game is playable for them
     * (one count, kept for the request), Quiz never yet.
     */
    private function hasContent(string $code, User $user): bool
    {
        return match ($code) {
            'elibrary' => true,
            'games' => $this->games[$user->id] ??= $this->hasGames($user),
            default => false,
        };
    }

    /** A smart class database that cannot be reached leaves Games "Coming soon" rather than breaking the menu. */
    private function hasGames(User $user): bool
    {
        try {
            return app(GameCatalogue::class)->countFor($user) > 0;
        } catch (QueryException $e) {
            report($e);

            return false;
        }
    }

    private function label(string $code): string
    {
        return match ($code) {
            'elibrary' => __('E-library'),
            'games' => __('Games'),
            default => __('Quiz'),
        };
    }

    private function message(string $code): string
    {
        return match ($code) {
            'games' => __('Games are coming soon. Your school will be told when the first game is added.'),
            'quiz' => __('Quiz is coming soon. Your school will be told when the first quiz is added.'),
            default => __('E-library is coming soon.'),
        };
    }
}

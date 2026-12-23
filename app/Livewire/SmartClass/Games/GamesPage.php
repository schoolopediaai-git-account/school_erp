<?php

namespace App\Livewire\SmartClass\Games;

use App\Models\SmartClass\Game;
use App\Models\User;
use App\Support\Access\GamesScope;
use App\Support\SmartClass\SmartClassModules;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Smart class -> Games on the website (docs/design/smart-class-games-plan.md
 * 7 Q1, 9.3). Games are played only in the phone app, so this page never
 * plays one:
 *
 *  - while SmartClassModules says Games is "Coming soon" for this person (no
 *    game they may play yet), it is the same Coming soon message as before;
 *  - once there is one, it says games play in the app, with a short list of
 *    the games this person may play, book by book (read only).
 *
 * Whoever may manage games also gets a link to Manage Games. A person
 * without Games at all (licence off, no tick) gets a 403, as before.
 */
class GamesPage extends Component
{
    /** At most this many games are listed: the page is a pointer to the app, not a catalogue. */
    public const LIMIT = 200;

    public function mount(): void
    {
        abort_unless(app(SmartClassModules::class)->find(auth()->user(), 'games') !== null, 403);
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        $module = app(SmartClassModules::class)->find($user, 'games');
        abort_if($module === null, 403);

        $scope = app(GamesScope::class);
        $canManage = $scope->canManageAny($user);

        if ($module['status'] !== SmartClassModules::READY) {
            return view('livewire.smart-class.games.games-page', [
                'item' => $module,
                'ready' => false,
                'canManage' => $canManage,
                'books' => collect(),
                'more' => false,
            ])->title(__('Games'));
        }

        $games = $scope->readableGames(Game::query(), $user)
            ->with(['subject.elibraryClass', 'chapter', 'topic'])
            ->join('sc_subjects', 'sc_subjects.id', '=', 'sc_games.subject_id')
            ->leftJoin('sc_classes', 'sc_classes.id', '=', 'sc_subjects.sc_class_id')
            ->select('sc_games.*')
            // Class books first, in the school's class order, then general books.
            ->orderByRaw('sc_subjects.sc_class_id IS NULL')
            ->orderBy('sc_classes.sort_order')
            ->orderBy('sc_subjects.sort_order')
            ->orderBy('sc_subjects.id')
            ->tap(fn (Builder $q) => $q->ordered())
            ->limit(self::LIMIT + 1)
            ->get();

        $more = $games->count() > self::LIMIT;

        return view('livewire.smart-class.games.games-page', [
            'item' => $module,
            'ready' => true,
            'canManage' => $canManage,
            'books' => $games->take(self::LIMIT)->groupBy('subject_id'),
            'more' => $more,
        ])->title(__('Games'));
    }
}

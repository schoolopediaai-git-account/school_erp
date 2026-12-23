<?php

namespace App\Livewire\Settings;

use App\Http\Requests\SmartClass\GameSettingsRequest;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Services\Chat\ChatFiles;
use App\Support\SmartClass\GameSettings as Settings;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Settings -> Games settings (docs/design/smart-class-games-plan.md 7a,
 * 7 Q10): the biggest game zip that can be uploaded, with this server's own
 * upload limit beside it, and never saved above it.
 *
 * Thin (ADR-002): the rules are GameSettingsRequest's, the reading and saving
 * Support\SmartClass\GameSettings'. The route's `can:games.settings` guards
 * the page and every click on it.
 */
class GameSettings extends Component
{
    use InteractsWithToasts;

    /** A string, as the browser sends it: an emptied box is refused as missing. */
    public string $max_game_mb = '2';

    public function mount(Settings $settings): void
    {
        $this->authorize('games.settings');

        $this->max_game_mb = (string) $settings->maxGameMb();
    }

    #[Can('games.settings')]
    public function save(Settings $settings): void
    {
        $data = $this->validate(
            GameSettingsRequest::rulesFor(),
            GameSettingsRequest::messagesFor(),
            GameSettingsRequest::attributesFor(),
        );

        $settings->save($data, auth()->id());
        $this->max_game_mb = (string) $settings->maxGameMb();

        $this->toast(__('Games settings saved.'));
    }

    #[Layout('components.layouts.app')]
    public function render(Settings $settings)
    {
        $server = $settings->serverUploadLimitBytes();

        return view('livewire.settings.game-settings', [
            'serverLimit' => $server === null ? null : ChatFiles::sizeLabel($server),
            'highest' => $settings->highestAllowedMb(),
            'minGameMb' => Settings::MIN_GAME_MB,
        ])->title(__('Games settings'));
    }
}

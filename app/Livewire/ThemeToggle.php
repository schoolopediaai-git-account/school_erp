<?php

namespace App\Livewire;

use App\Exceptions\DomainRefusal;
use App\Services\AppearanceService;
use Livewire\Attributes\Renderless;
use Livewire\Component;

/**
 * The moon in the top bar: this person's light or dark.
 *
 * The page flips the moment it is pressed (the button sets data-mode on
 * <html> itself); saving goes after it, so the choice follows the person to
 * their next page and their next device.
 */
class ThemeToggle extends Component
{
    public string $mode = 'light';

    /** Drawn as a row of the account menu (top bar below lg) instead of an icon button. */
    public bool $menu = false;

    public function mount(AppearanceService $look): void
    {
        $this->mode = $look->modeFor(auth()->user());
    }

    #[Renderless]
    public function save(string $mode, AppearanceService $look): void
    {
        if (! auth()->user()) {
            return;
        }

        try {
            $this->mode = $look->setMode(auth()->user(), $mode);
        } catch (DomainRefusal) {
            // Only light or dark can be sent from the button.
        }
    }

    public function render()
    {
        return view('livewire.theme-toggle');
    }
}

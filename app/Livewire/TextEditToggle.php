<?php

namespace App\Livewire;

use Livewire\Attributes\Renderless;
use Livewire\Component;

/**
 * The pencil in the top bar: turn the words on this screen into things you
 * can click and reword (M22-08).
 *
 * Super admin's alone, and the component renders nothing for anybody else -
 * not a disabled button, not a hidden one. Whether it is on is kept in the
 * session rather than on the person, because it is a mode somebody is in for
 * ten minutes, not a preference.
 *
 * Turning it on reloads the page. That is not laziness: the list of strings
 * this page says is collected while the page renders, so a page rendered
 * before the mode was on has nothing to offer the editor.
 */
class TextEditToggle extends Component
{
    public const SESSION_KEY = 'ui.text-edit';

    public bool $on = false;

    /** Drawn as a row of the account menu (top bar below lg) instead of an icon button. */
    public bool $menu = false;

    public function mount(): void
    {
        $this->on = (bool) session(self::SESSION_KEY, false);
    }

    #[Renderless]
    public function toggle(): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            return;
        }

        session([self::SESSION_KEY => ! $this->on]);

        $this->redirect(url()->previous(), navigate: false);
    }

    public function render()
    {
        return view('livewire.text-edit-toggle', [
            'allowed' => (bool) auth()->user()?->isSuperAdmin(),
        ]);
    }
}

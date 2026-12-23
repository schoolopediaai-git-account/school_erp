<?php

namespace App\Livewire\Library;

use App\Models\Library\Library;
use App\Support\Access\LibraryScope;
use Livewire\Component;

/**
 * "Library: Primary ▾" at the top of each library page (LIBRARY_PLAN.md §3),
 * for a login that works in two libraries. With one library - most schools -
 * it draws nothing at all, so a single-library school never reads the word
 * "Primary".
 *
 * Put it in a page header's actions:
 *
 *     <livewire:library.library-switcher />
 *
 * Choosing writes the session (LibraryScope::choose) and reloads the page,
 * because everything on it is that library's.
 */
class LibrarySwitcher extends Component
{
    public function switchTo(int $id, LibraryScope $scope): void
    {
        $library = Library::query()->findOrFail($id);

        $scope->choose($library);

        session()->flash('status', __('You are now working in :name.', ['name' => $library->name]));

        $this->redirect(request()->header('Referer') ?? route('library.counter'), navigate: true);
    }

    public function render()
    {
        $scope = app(LibraryScope::class);

        return view('livewire.library.library-switcher', [
            'libraries' => $scope->libraries(),
            'current' => $scope->current(),
        ]);
    }
}

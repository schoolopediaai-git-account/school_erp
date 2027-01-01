<?php

namespace App\Livewire\Library;

use App\Services\Library\LibraryMembershipService;
use App\Services\Library\LibraryReportService;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Library -> My library books (owner, 2026-12-31): the books the signed-in
 * member of staff has out, the same list as the mobile app (library.own).
 * Read only, and only ever their own staff record. The menu shows it to
 * library members alone; anybody else who opens the address is told why it
 * is empty.
 */
class MyBooks extends Component
{
    public const ABILITY = 'library.own';

    public function mount(): void
    {
        $this->authorize(self::ABILITY);
    }

    #[Layout('components.layouts.app')]
    public function render(LibraryReportService $reports, LibraryMembershipService $membership)
    {
        $user = auth()->user();

        return view('livewire.library.my-books', [
            'staff' => $user?->staff,
            'isMember' => $membership->userIsMember($user),
            'issues' => $user?->staff ? $reports->openIssuesFor($user)->first()['issues'] : collect(),
        ])->title(__('My library books'));
    }
}

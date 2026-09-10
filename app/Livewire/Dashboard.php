<?php

namespace App\Livewire;

use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Dashboard shell.
 *
 * The component stays thin (ADR-002): properties, an action, render(). When the
 * real modules land, the figures below come from their services - never from a
 * query builder in here.
 *
 * The numbers are placeholders and are labelled as such on screen. Nothing here
 * pretends to be real data.
 */
class Dashboard extends Component
{
    /** Range filter lives in the URL so back button and bookmarks work. */
    #[Url]
    public string $range = 'today';

    /** @var list<string> */
    public array $ranges = ['today', 'week', 'month'];

    public function mount(): void
    {
        // Every component authorises in mount(). There is no ability catalogue
        // yet (M01-09), so for now authentication is the only gate.
        abort_unless(auth()->check(), 403);

        if (! in_array($this->range, $this->ranges, true)) {
            $this->range = 'today';
        }
    }

    public function setRange(string $range): void
    {
        if (in_array($range, $this->ranges, true)) {
            $this->range = $range;
        }
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        return view('livewire.dashboard');
    }
}

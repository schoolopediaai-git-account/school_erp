<?php

namespace App\Livewire\Concerns;

use Livewire\Attributes\Url;

/**
 * Figure tiles that narrow the list below them (owner, 2026-12-13): a click
 * on a tile shows only what that tile counts, the tile gets an outline, and
 * the list carries a "Showing: <tile> · Show all" label (x-card-filter-chip).
 * A second click on the same tile, or "Show all", shows everything again.
 *
 * The page lists its tiles in cardLabels() (key => label) and reads
 * $this->card in its own query. Keys not in the list are dropped, so an old
 * link can never leave the list filtered by something that no longer exists.
 *
 * Blade: <x-stat ... :click="'pickCard(\'late\')'" :picked="$card === 'late'" />
 * and <x-card-filter-chip :label="$cardLabel" /> at the head of the list,
 * which should carry id="card-list" so a pick scrolls to it.
 */
trait PicksACard
{
    #[Url(as: 'card', except: '')]
    public string $card = '';

    /**
     * The tiles that narrow the list: key => the label shown on the chip.
     *
     * @return array<string, string>
     */
    abstract protected function cardLabels(): array;

    public function pickCard(string $card): void
    {
        $card = array_key_exists($card, $this->cardLabels()) ? $card : '';
        $this->card = $this->card === $card ? '' : $card;
        $this->afterCardPicked();

        if ($this->card !== '') {
            $this->js("document.getElementById('card-list')?.scrollIntoView({ behavior: 'smooth', block: 'start' })");
        }
    }

    public function clearCard(): void
    {
        $this->card = '';
        $this->afterCardPicked();
    }

    /** The chip's label for the picked tile, null when none is picked. */
    public function cardLabel(): ?string
    {
        return $this->cardLabels()[$this->card] ?? null;
    }

    /** Drop a key that is not a tile any more (e.g. from an old link). */
    public function mountPicksACard(): void
    {
        if ($this->card !== '' && ! array_key_exists($this->card, $this->cardLabels())) {
            $this->card = '';
        }
    }

    private function afterCardPicked(): void
    {
        if (method_exists($this, 'resetPage')) {
            $this->resetPage();
        }
    }
}

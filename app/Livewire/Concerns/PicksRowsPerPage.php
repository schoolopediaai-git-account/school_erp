<?php

namespace App\Livewire\Concerns;

use App\Support\Lists\PageSizes;
use Livewire\Attributes\Url;

/**
 * "Rows a page" on a list, as on every list in the app (PageSizes): the
 * size sits in the address, a size the dropdown does not offer falls back
 * to the default, and a new size starts again at page 1. The screen shows
 * <x-rows-per-page> over its list and paginates with rowsPerPage().
 */
trait PicksRowsPerPage
{
    #[Url]
    public int $perPage = PageSizes::DEFAULT;

    public function mountPicksRowsPerPage(): void
    {
        $this->perPage = PageSizes::valid($this->perPage);
    }

    public function updatedPerPage(): void
    {
        $this->perPage = PageSizes::valid($this->perPage);
        $this->resetPage();
    }

    protected function rowsPerPage(): int
    {
        return PageSizes::valid($this->perPage);
    }
}

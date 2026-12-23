<?php

namespace App\Http\Resources\Library;

use App\Models\Library\LibraryBook;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A book of the catalogue on the app (L-18). Book numbers and racks are the
 * librarian's business and stay off the phone; what a reader needs is
 * whether a copy is on the shelf.
 *
 * @mixin LibraryBook
 */
class LibraryCatalogueBookResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'author' => $this->author,
            'publisher' => $this->publisher,
            'published_year' => $this->published_year,
            'category' => $this->category_code ? ['code' => $this->category_code, 'name' => $this->lookupLabel('category_id')] : null,
            'language' => $this->language_code ? ['code' => $this->language_code, 'name' => $this->lookupLabel('language_id')] : null,
            'library' => ['id' => $this->library_id, 'name' => (string) $this->library?->name],
            'copies' => (int) $this->getAttribute('copies_held'),
            'available' => (int) $this->getAttribute('copies_available'),
        ];
    }

    private function lookupLabel(string $column): ?string
    {
        return app(LookupCatalogue::class)->label($this->resource->getAttribute($column));
    }
}

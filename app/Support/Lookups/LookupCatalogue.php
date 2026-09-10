<?php

namespace App\Support\Lookups;

use App\Models\Lookup;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Reads the whole vocabulary once and answers from memory (ADR-017).
 *
 * The catalogue is ~100 rows. Loading it once per request means a list of 50
 * students resolves 250 codes without a single extra query, and a school's own
 * additions show up the moment they are saved - no cache to invalidate.
 *
 * **Codes in, codes out.** Callers never see an id. `category_id = 4` is stable
 * only inside one database; a rule about EWS students has to keep meaning what
 * it means after a restore, and a code does that where an id quietly does not.
 */
class LookupCatalogue
{
    /** @var Collection<int, Lookup>|null */
    private ?Collection $rows = null;

    public function __construct(private readonly SchoolContext $context) {}

    /**
     * Every code and label of one type, in display order, active only.
     *
     * @return array<string, string>
     */
    public function options(string $type): array
    {
        return $this->rows()
            ->filter(fn (Lookup $row) => $row->type === $type && $row->is_active)
            ->mapWithKeys(fn (Lookup $row) => [$row->code => $row->name])
            ->all();
    }

    /**
     * Codes of one type, including retired ones - what validation accepts, so
     * that editing an old record does not fail on a value it already holds.
     *
     * @return list<string>
     */
    public function codes(string $type, bool $activeOnly = false): array
    {
        return $this->rows()
            ->filter(fn (Lookup $row) => $row->type === $type && (! $activeOnly || $row->is_active))
            ->pluck('code')
            ->values()
            ->all();
    }

    /** The id a column stores for this code. */
    public function id(string $type, ?string $code): ?int
    {
        if ($code === null || $code === '') {
            return null;
        }

        $row = $this->rows()->first(fn (Lookup $r) => $r->type === $type && $r->code === $code);

        if ($row === null) {
            // Loudly. A missing code that resolves to NULL is how a student
            // silently loses their category between one save and the next.
            throw new RuntimeException("Unknown lookup [{$type}.{$code}].");
        }

        return $row->id;
    }

    /** The code a column's id stands for. */
    public function code(?int $id): ?string
    {
        return $id === null ? null : $this->rows()->firstWhere('id', $id)?->code;
    }

    /** What a person should read instead of the code. */
    public function label(?int $id): ?string
    {
        return $id === null ? null : $this->rows()->firstWhere('id', $id)?->name;
    }

    /** The label for a code, for screens that only ever held the code. */
    public function labelFor(string $type, ?string $code): ?string
    {
        return $code === null || $code === ''
            ? null
            : $this->rows()->first(fn (Lookup $r) => $r->type === $type && $r->code === $code)?->name;
    }

    /** @return list<string> every type in the catalogue */
    public function types(): array
    {
        return $this->rows()->pluck('type')->unique()->sort()->values()->all();
    }

    public function forget(): void
    {
        $this->rows = null;
    }

    /** @return Collection<int, Lookup> */
    private function rows(): Collection
    {
        return $this->rows ??= Lookup::query()
            ->visibleTo($this->context->schoolId())
            ->get();
    }
}

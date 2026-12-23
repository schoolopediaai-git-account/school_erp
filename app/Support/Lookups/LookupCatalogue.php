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
        $options = [];

        foreach ($this->ofType($type) as $row) {
            if ($row->is_active) {
                $options[$row->code] = $row->name;
            }
        }

        return $options;
    }

    /**
     * Codes of one type, including retired ones - what validation accepts, so
     * that editing an old record does not fail on a value it already holds.
     *
     * @return list<string>
     */
    public function codes(string $type, bool $activeOnly = false): array
    {
        $codes = [];

        foreach ($this->ofType($type) as $row) {
            if (! $activeOnly || $row->is_active) {
                $codes[] = $row->code;
            }
        }

        return $codes;
    }

    /** The id a column stores for this code. */
    public function id(string $type, ?string $code): ?int
    {
        if ($code === null || $code === '') {
            return null;
        }

        $row = $this->byCode($type, $code);

        if ($row === null) {
            // Loudly. A missing code that resolves to NULL is how a student
            // silently loses their category between one save and the next.
            throw new RuntimeException("Unknown lookup [{$type}.{$code}].");
        }

        return $row->id;
    }

    /** @return list<int> ids of every value of a type, retired ones included */
    public function idsOf(string $type): array
    {
        return array_map(fn (Lookup $row) => $row->id, $this->ofType($type));
    }

    /** The id for a code, or null when the list has no such code - for filters. */
    public function find(string $type, ?string $code): ?int
    {
        return $code === null || $code === '' ? null : $this->byCode($type, $code)?->id;
    }

    /** The code a column's id stands for. */
    public function code(?int $id): ?string
    {
        return $id === null ? null : $this->index()['id'][$id]?->code ?? null;
    }

    /** What a person should read instead of the code. */
    public function label(?int $id): ?string
    {
        return $id === null ? null : $this->index()['id'][$id]?->name ?? null;
    }

    /** The label for a code, for screens that only ever held the code. */
    public function labelFor(string $type, ?string $code): ?string
    {
        return $code === null || $code === '' ? null : $this->byCode($type, $code)?->name;
    }

    /**
     * For a list whose values drive behaviour: the built-in value this code
     * behaves like (lookups.maps_to) - "LANGUAGE" is SCHOLASTIC, say.
     */
    public function mapsTo(string $type, ?string $code): ?string
    {
        return $code === null || $code === '' ? null : $this->byCode($type, $code)?->maps_to;
    }

    /**
     * The value to use when a caller names only a behaviour ("SCHOLASTIC",
     * "MARKS"): the one whose code is that behaviour, else the first active
     * one that behaves like it.
     */
    public function firstMappedTo(string $type, string $behaviour): ?string
    {
        $rows = collect($this->mappedTo($type, $behaviour));

        return $rows->first(fn (Lookup $r) => $r->code === $behaviour)?->code
            ?? $rows->first(fn (Lookup $r) => $r->is_active)?->code
            ?? $rows->first()?->code;
    }

    /**
     * Ids of every value that behaves like $behaviour, retired ones included -
     * for a query over records that already hold them.
     *
     * @return list<int>
     */
    public function idsMappedTo(string $type, string $behaviour): array
    {
        return array_map(fn (Lookup $row) => $row->id, $this->mappedTo($type, $behaviour));
    }

    /**
     * Codes of every value that behaves like $behaviour.
     *
     * @return list<string>
     */
    public function codesMappedTo(string $type, string $behaviour): array
    {
        return array_map(fn (Lookup $row) => $row->code, $this->mappedTo($type, $behaviour));
    }

    /** @return list<string> every type in the catalogue */
    public function types(): array
    {
        $types = array_keys($this->index()['type']);
        sort($types);

        return $types;
    }

    public function forget(): void
    {
        $this->rows = null;
        $this->index = null;
    }

    /** @return Collection<int, Lookup> */
    private function rows(): Collection
    {
        return $this->rows ??= Lookup::query()
            ->visibleTo($this->context->schoolId())
            ->get();
    }

    /**
     * The rows looked up by id, and by type and code, built once per request.
     *
     * A page of fifty students asks for a label a few hundred times; searching
     * the ~300 rows one by one for each was two milliseconds a label and made
     * lists visibly slow. Where two rows share a type and code (a school's own
     * beside the national one) the first in load order wins, as it did when
     * the rows were searched in order.
     *
     * @var array{id: array<int, Lookup>, code: array<string, array<string, Lookup>>, type: array<string, list<Lookup>>}|null
     */
    private ?array $index = null;

    /** @return array{id: array<int, Lookup>, code: array<string, array<string, Lookup>>, type: array<string, list<Lookup>>} */
    private function index(): array
    {
        if ($this->index !== null) {
            return $this->index;
        }

        $index = ['id' => [], 'code' => [], 'type' => []];

        foreach ($this->rows() as $row) {
            $index['id'][$row->id] ??= $row;
            $index['code'][$row->type][$row->code] ??= $row;
            $index['type'][$row->type][] = $row;
        }

        return $this->index = $index;
    }

    private function byCode(string $type, string $code): ?Lookup
    {
        return $this->index()['code'][$type][$code] ?? null;
    }

    /** @return list<Lookup> one type's rows, in load order */
    private function ofType(string $type): array
    {
        return $this->index()['type'][$type] ?? [];
    }

    /** @return list<Lookup> */
    private function mappedTo(string $type, string $behaviour): array
    {
        return array_values(array_filter($this->ofType($type), fn (Lookup $row) => $row->maps_to === $behaviour));
    }
}

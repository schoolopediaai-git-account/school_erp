<?php

namespace App\Support\Imports;

use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Who a sheet row is when its code cell (Employee code, Admission no) is
 * blank: somebody already on the register with the same name, or nobody.
 *
 * A school that fills in a sheet by hand, uploads it, and uploads it again
 * after a correction must not end up with everybody twice. So a row without
 * a code first looks for the person by name, and only adds somebody new when
 * nobody fits. The steps, in the order the importers use them:
 *
 * 1. **Same name.** First, middle and last name read as one, in any case and
 *    with any spacing ("NEHA  kulkarni" is "Neha Kulkarni"). A row with no
 *    name at all matches nobody.
 * 2. **Nothing that disagrees.** A candidate whose date of birth, father's
 *    name (or, for a student, gender) is filled in on both sides and is
 *    different is somebody else with the same name, and is dropped.
 * 3. **Several still fit?** The importer's tie-breakers are tried in turn -
 *    the same mobile, the same email, the same class... Each one that leaves
 *    anybody narrows the list to them; one that leaves nobody (or whose cell
 *    is blank on the row) is skipped. The moment one person is left, that is
 *    the row's person.
 *
 * Mobile alone never decides who: two members of one school's staff really do
 * share a phone, and plenty of people have none on file. It only ever picks
 * between people who already have the same name.
 *
 * This only answers "who"; what to do when several people are still left
 * (keep the row out and ask for the code) is the importer's.
 */
final class SameNameMatch
{
    /** A full name as the matching reads it, or '' for no name at all. */
    public static function name(?string ...$parts): string
    {
        return Sheet::normal(implode(' ', array_filter($parts, fn (?string $part) => $part !== null && trim($part) !== '')));
    }

    /**
     * The people on $query whose full name is $name. The database narrows by
     * the first word of the name (a name lookup per row, not the whole
     * register read into memory); the exact comparison is made here, where
     * spacing and case are evened out the same way on both sides.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query  already pinned to the school; removed people are left out by the model
     * @param  Closure(TModel): string  $fullNameOf
     * @return Collection<int, TModel>
     */
    public static function candidates(Builder $query, string $name, Closure $fullNameOf): Collection
    {
        if ($name === '') {
            return new Collection;
        }

        $firstWord = explode(' ', $name)[0];
        $like = addcslashes($firstWord, '\\%_').'%';

        return $query
            ->where(fn (Builder $q) => $q->where('first_name', 'like', $like)->orWhere('first_name', '')->orWhereNull('first_name'))
            ->get()
            ->filter(fn (Model $person) => self::name($fullNameOf($person)) === $name)
            ->values();
    }

    /** Whether two cells disagree: both filled in, and not the same once case and spacing are evened out. */
    public static function differs(mixed $row, mixed $record): bool
    {
        $a = self::text($row);
        $b = self::text($record);

        return $a !== null && $b !== null && $a !== $b;
    }

    /** Whether two cells agree: both filled in, and the same once case and spacing are evened out. */
    public static function same(mixed $row, mixed $record): bool
    {
        $a = self::text($row);

        return $a !== null && $a === self::text($record);
    }

    /**
     * The one person the tie-breakers leave, or null when none of them could
     * tell the candidates apart. Each tie-breaker says whether a candidate
     * agrees with the row; see the class note for how they are applied.
     *
     * @template TModel of Model
     *
     * @param  Collection<int, TModel>  $candidates  two or more
     * @param  list<Closure(TModel): bool>  $tieBreakers
     * @return TModel|null
     */
    public static function pick(Collection $candidates, array $tieBreakers): ?Model
    {
        foreach ($tieBreakers as $agrees) {
            $narrowed = $candidates->filter($agrees)->values();

            if ($narrowed->isNotEmpty()) {
                $candidates = $narrowed;
            }

            if ($candidates->count() === 1) {
                return $candidates->first();
            }
        }

        return null;
    }

    /** A cell or a model value as text to compare: a date as Y-m-d, a name evened out, blank as null. */
    private static function text(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if ($value === null || is_array($value) || is_object($value)) {
            return null;
        }

        $text = Sheet::normal((string) $value);

        return $text === '' ? null : $text;
    }
}

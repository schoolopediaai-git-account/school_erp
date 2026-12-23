<?php

namespace App\Services;

use App\Models\Staff;
use App\Models\StaffListOrder;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The school's staff order (Staff -> Staff order, owner 2026-12-07): its
 * departments in order, and its designations in order. The Staff directory
 * lists people by department in this order, then by designation in this
 * order, then by name.
 *
 * Kept a row per value in staff_list_orders (StaffListOrder); a value the
 * school has not placed yet comes after the placed ones, in the list's own
 * order (lookups.sort_order) - so a department added on Settings -> Lists
 * simply shows at the end until somebody moves it.
 */
class StaffOrderService
{
    /** The two lists that can be ordered. */
    public const TYPES = ['department', 'designation'];

    /** Added to a list's sort_order so an unplaced value sorts after every placed one. */
    private const UNPLACED = 100000;

    public function __construct(private LookupCatalogue $catalogue) {}

    /**
     * One list's active values in the school's order, numbered from 1.
     *
     * @return list<array{id: int, code: string, name: string, number: int}>
     */
    public function list(string $type): array
    {
        $this->check($type);

        $rows = [];

        foreach ($this->catalogue->options($type) as $code => $name) {
            $id = $this->catalogue->find($type, (string) $code);

            if ($id !== null) {
                $rows[] = ['id' => $id, 'code' => (string) $code, 'name' => $name];
            }
        }

        $positions = StaffListOrder::query()
            ->whereIn('lookup_id', array_column($rows, 'id'))
            ->pluck('position', 'lookup_id');

        // The catalogue gives the list's own order: a stable sort keeps it
        // among the unplaced values.
        $listOrder = array_flip(array_column($rows, 'id'));
        usort($rows, fn (array $a, array $b) => [isset($positions[$a['id']]) ? 0 : 1, $positions[$a['id']] ?? 0, $listOrder[$a['id']]]
            <=> [isset($positions[$b['id']]) ? 0 : 1, $positions[$b['id']] ?? 0, $listOrder[$b['id']]]);

        foreach ($rows as $i => &$row) {
            $row['number'] = $i + 1;
        }

        return $rows;
    }

    /**
     * Put one value at a number in its list (1 is first); the rest move up
     * or down one place. A number past the end puts it last.
     */
    public function move(string $type, int $lookupId, int $number): void
    {
        $ids = array_column($this->list($type), 'id');

        if (! in_array($lookupId, $ids, true)) {
            throw new InvalidArgumentException("Not a {$type} of this school: {$lookupId}.");
        }

        $ids = array_values(array_diff($ids, [$lookupId]));
        array_splice($ids, max(0, min($number, count($ids) + 1) - 1), 0, [$lookupId]);

        $this->save($ids);
    }

    /**
     * The order the rows were dragged into, first first. An id that is not
     * in the list is dropped; one left out keeps its place after the rest.
     *
     * @param  list<int|string>  $lookupIds
     */
    public function reorder(string $type, array $lookupIds): void
    {
        $known = array_column($this->list($type), 'id');
        $given = array_values(array_unique(array_intersect(array_map('intval', $lookupIds), $known)));

        $this->save([...$given, ...array_values(array_diff($known, $given))]);
    }

    /** Forget the school's order of one list: back to the list's own order. */
    public function reset(string $type): void
    {
        StaffListOrder::query()
            ->whereIn('lookup_id', DB::table('lookups')->where('type', $this->check($type))->select('id'))
            ->delete();
    }

    /**
     * Sort a staff query in the school's order: department, then
     * designation. Nobody without a department or designation goes last in
     * it. The caller adds the name after.
     *
     * @param  Builder<Staff>  $query
     * @return Builder<Staff>
     */
    public function applyTo(Builder $query): Builder
    {
        foreach (['staff.department_id', 'staff.designation_id'] as $column) {
            // The staff's own school, so it holds without a school in context too.
            $rank = '(SELECT COALESCE(o.position, '.self::UNPLACED." + l.sort_order) FROM lookups l
                LEFT JOIN staff_list_orders o ON o.lookup_id = l.id AND o.school_id = staff.school_id
                WHERE l.id = {$column})";

            $query->orderByRaw("{$column} IS NULL")
                ->orderByRaw($rank)
                // Two values on the same place never interleave their people.
                ->orderBy($column);
        }

        return $query;
    }

    /** @param  list<int>  $ids  in order, first first */
    private function save(array $ids): void
    {
        DB::transaction(function () use ($ids) {
            foreach ($ids as $i => $id) {
                StaffListOrder::query()->updateOrCreate(['lookup_id' => $id], ['position' => $i + 1]);
            }
        });
    }

    private function check(string $type): string
    {
        if (! in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException("Not an ordered staff list: {$type}.");
        }

        return $type;
    }
}

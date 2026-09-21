<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A section's or the staff's attendance for one day was saved.
 *
 * One of the plan's core domain events. Nothing listens yet; the absent alert
 * to parents (M05-08) and the monthly summary refresh (M05-11) will, queued,
 * so the teacher's save never waits on an SMS gateway.
 */
class AttendanceMarked
{
    use Dispatchable;

    /**
     * @param  'students'|'staff'  $scope
     * @param  array<string, int>  $counts  status code => how many
     * @param  list<int>  $absentIds  student or staff ids marked absent
     */
    public function __construct(
        public readonly string $scope,
        public readonly string $date,
        public readonly ?int $schoolClassId,
        public readonly ?int $sectionId,
        public readonly array $counts,
        public readonly array $absentIds,
        public readonly ?int $markedBy,
    ) {}
}

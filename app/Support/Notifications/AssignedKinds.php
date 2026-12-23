<?php

namespace App\Support\Notifications;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * The notifications about front-office work given to one member of staff:
 * an enquiry to follow up (and the morning reminder of them), a complaint to
 * look into, a parent to meet. On the app they live on the Assigned screen
 * (GET /api/v1/assigned): the app's Notifications list leaves them out, and
 * opening Assigned marks them read. The web bell shows them as always.
 *
 * A notification is one of these by its `kind` - no column, no copy.
 */
final class AssignedKinds
{
    public const ENQUIRY = 'admissions.enquiries.assigned';

    public const ENQUIRIES_DUE = 'admissions.enquiries.due';

    public const COMPLAINT = 'complaint.assigned';

    public const APPOINTMENT = 'appointment.meeting';

    public const ALL = [self::ENQUIRY, self::ENQUIRIES_DUE, self::COMPLAINT, self::APPOINTMENT];

    /** The app route a push of these kinds opens. */
    public const ROUTE = '/assigned';

    /** The tab of the Assigned screen each kind opens on. */
    public static function tab(string $kind): ?string
    {
        return match ($kind) {
            self::ENQUIRY, self::ENQUIRIES_DUE => 'enquiries',
            self::COMPLAINT => 'complaints',
            self::APPOINTMENT => 'appointments',
            default => null,
        };
    }

    /**
     * Only notifications of these kinds.
     *
     * @template T of Builder|Relation
     *
     * @param  T  $query
     * @return T
     */
    public static function only(Builder|Relation $query): Builder|Relation
    {
        return $query->whereIn('data->kind', self::ALL);
    }

    /**
     * Every notification except these kinds - one without a kind stays.
     *
     * @template T of Builder|Relation
     *
     * @param  T  $query
     * @return T
     */
    public static function except(Builder|Relation $query): Builder|Relation
    {
        return $query->where(fn ($q) => $q->whereNull('data->kind')->orWhereNotIn('data->kind', self::ALL));
    }
}

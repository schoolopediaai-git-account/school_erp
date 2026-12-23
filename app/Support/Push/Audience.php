<?php

namespace App\Support\Push;

use App\Models\User;
use App\Support\Access\ViewAs;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Who a notification is for: the person as a **parent** or as **staff**.
 *
 * A member of staff whose child studies here can use the phone app as Staff
 * or as Parent (Support\Access\ViewAs). Every push carries `for` in its data,
 * and every bell row stores the same `for`, so the app opens a push in the
 * right view and lists each view's own notifications (GET /notifications).
 *
 * Decided when it is sent, where the sender knows why each person is told:
 *
 *   1. the notification says so itself - an `audience($notifiable)` method
 *      (Notify's forParents()/forStaff(), a notice sent to both, a library
 *      reminder for a student's book or a teacher's);
 *   2. a kind that only ever goes one way (KINDS below);
 *   3. else by the person: a login with no staff record is a parent's, any
 *      other is staff.
 *
 * The app reads a missing or unknown `for` as "staff" (rows from before).
 */
final class Audience
{
    public const KEY = 'for';

    public const PARENT = 'parent';

    public const STAFF = 'staff';

    /**
     * The kinds that only ever go one way. Kinds that go to both (notices,
     * E-library, games, gallery, library reminders) are decided per person.
     */
    private const KINDS = [
        // To parents.
        'admit_card' => self::PARENT,
        'attendance' => self::PARENT,
        'appointment.confirmed' => self::PARENT,
        'appointment.rescheduled' => self::PARENT,
        'appointment.declined' => self::PARENT,
        'appointment.reminder' => self::PARENT,
        'child-leave.decided' => self::PARENT,
        'homework.set' => self::PARENT,
        // To staff.
        'appointment.requested' => self::STAFF,
        'appointment.cancelled' => self::STAFF,
        'appointment.meeting' => self::STAFF,
        'admissions.enquiries.assigned' => self::STAFF,
        'admissions.enquiries.due' => self::STAFF,
        'complaint.assigned' => self::STAFF,
        'child-leave.asked' => self::STAFF,
        'homework.done' => self::STAFF,
        'leave.applied' => self::STAFF,
        'leave.decided' => self::STAFF,
        'library.overdue' => self::STAFF,
        'fees.relief.requested' => self::STAFF,
        'fees.relief.decided' => self::STAFF,
        'inventory.request' => self::STAFF,
        'inventory.request.asked' => self::STAFF,
        'inventory.request.decided' => self::STAFF,
        'inventory.approval.waiting' => self::STAFF,
        'inventory.order.waiting' => self::STAFF,
        'accounts.recurring_due' => self::STAFF,
        'todo.assigned' => self::STAFF,
        'todo.status' => self::STAFF,
        'chat.message' => self::STAFF,
    ];

    /** The one-way audience of a kind, or null when it goes to both. */
    public static function ofKind(?string $kind): ?string
    {
        return $kind === null ? null : (self::KINDS[$kind] ?? null);
    }

    /** By the person alone: a login with no staff record is a parent's. */
    public static function ofRecipient(object $notifiable): string
    {
        return $notifiable instanceof User && $notifiable->staff === null && $notifiable->guardian !== null
            ? self::PARENT
            : self::STAFF;
    }

    /**
     * The audience of one notification for one person (the order above).
     */
    public static function resolve(object $notifiable, object $notification, ?string $kind): string
    {
        if (method_exists($notification, 'audience')) {
            $said = $notification->audience($notifiable);

            if ($said === self::PARENT || $said === self::STAFF) {
                return $said;
            }
        }

        return self::ofKind($kind) ?? self::ofRecipient($notifiable);
    }

    /** A value read back from a row or a payload: anything unknown is staff. */
    public static function normalise(mixed $value): string
    {
        return $value === self::PARENT ? self::PARENT : self::STAFF;
    }

    /**
     * Notifications of the view this login is in, for a login that can
     * switch (ViewAs): Parent lists `for: parent` rows only, Staff lists
     * `for: staff` and the rows from before `for` existed. Every other login
     * sees all its rows, as before.
     *
     * @template TQuery of Builder|Relation
     *
     * @param  TQuery  $query  a user's notifications
     * @return TQuery
     */
    public static function onView(Builder|Relation $query, User $user): Builder|Relation
    {
        if (! ViewAs::canSwitch($user)) {
            return $query;
        }

        if (app(ViewAs::class)->isParent($user)) {
            return $query->where('data->'.self::KEY, self::PARENT);
        }

        return $query->where(fn ($q) => $q->whereNull('data->'.self::KEY)->orWhere('data->'.self::KEY, '!=', self::PARENT));
    }
}

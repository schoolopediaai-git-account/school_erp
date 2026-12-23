<?php

namespace App\Support\Access;

use App\Models\FrontDesk\Complaint;
use App\Models\User;
use App\Support\License\LicenseModules;
use Illuminate\Database\Eloquent\Builder;
use Insidedigit\ErpLicence\License;

/**
 * Which complaints a login may see, and what it may do to one
 * (front-desk-module.md §7, M23-33).
 *
 * Two audiences, and this class is the only place that tells them apart:
 *
 *   - **the desk** - anybody with `frontdesk.complaints` (receptionist,
 *     clerk, the heads, admin) - sees every complaint of the school;
 *   - **the person it was given to** - often a teacher with no Complaints
 *     page at all - sees only the complaints given to their staff record.
 *     Being given one is the permission: the bell links them to the page,
 *     and the page shows them those and nothing else.
 *
 * Solving or closing is for `frontdesk.complaints.resolve` holders and for
 * whoever the complaint is given to. Both audiences lose everything when
 * the licence switches the front desk off.
 *
 * Kept apart from TeachingScope and ParentScope: one audience, one class.
 */
class ComplaintScope
{
    public const DESK = 'frontdesk.complaints';

    public const RESOLVE = 'frontdesk.complaints.resolve';

    /** Whether the licence still carries the front desk. */
    public function licensed(): bool
    {
        return ! LicenseModules::isOff(self::DESK, app(License::class)->current()->disabledModules());
    }

    /** Whether this login sees every complaint. */
    public function seesAll(?User $user): bool
    {
        return $user instanceof User && Abilities::allows($user, self::DESK);
    }

    /** The staff record behind this login, or null. */
    public function staffId(?User $user): ?int
    {
        $id = $user?->staff?->id;

        return $id !== null ? (int) $id : null;
    }

    /**
     * Whether this login may open the Complaints page at all: the desk, or
     * somebody who has ever been given a complaint.
     */
    public function mayOpen(?User $user): bool
    {
        if (! $user instanceof User || ! $this->licensed()) {
            return false;
        }

        if ($this->seesAll($user)) {
            return true;
        }

        $staffId = $this->staffId($user);

        return $staffId !== null && Complaint::query()->where('assigned_staff_id', $staffId)->exists();
    }

    /**
     * Complaints this login may see.
     *
     * @param  Builder<Complaint>  $query
     * @return Builder<Complaint>
     */
    public function on(Builder $query, ?User $user): Builder
    {
        if (! $this->licensed() || ! $user instanceof User) {
            return $query->whereRaw('1 = 0');
        }

        if ($this->seesAll($user)) {
            return $query;
        }

        return $query->where($query->getModel()->qualifyColumn('assigned_staff_id'), $this->staffId($user) ?? 0);
    }

    public function sees(?User $user, Complaint $complaint): bool
    {
        if (! $this->licensed() || ! $user instanceof User) {
            return false;
        }

        return $this->seesAll($user) || $this->isAssignee($user, $complaint);
    }

    public function isAssignee(?User $user, Complaint $complaint): bool
    {
        $staffId = $this->staffId($user);

        return $staffId !== null && (int) $complaint->assigned_staff_id === $staffId;
    }

    /** Write a note or mark it as being worked on. */
    public function mayUpdate(?User $user, Complaint $complaint): bool
    {
        return $this->sees($user, $complaint)
            && ($this->isAssignee($user, $complaint) || Abilities::allows($user, self::DESK.':edit') || Abilities::allows($user, self::RESOLVE));
    }

    /** Solve it, close it, or open it again. */
    public function mayResolve(?User $user, Complaint $complaint): bool
    {
        return $this->sees($user, $complaint)
            && ($this->isAssignee($user, $complaint) || Abilities::allows($user, self::RESOLVE));
    }

    /** Change who complained, what about, and who it is given to: the desk only. */
    public function mayEdit(?User $user): bool
    {
        return $this->licensed() && $this->seesAll($user) && Abilities::allows($user, self::DESK.':edit');
    }

    public function mayAdd(?User $user): bool
    {
        return $this->licensed() && $this->seesAll($user) && Abilities::allows($user, self::DESK.':add');
    }

    public function mayRemove(?User $user): bool
    {
        return $this->licensed() && $this->seesAll($user) && Abilities::allows($user, self::DESK.':delete');
    }
}

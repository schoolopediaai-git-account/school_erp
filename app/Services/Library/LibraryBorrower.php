<?php

namespace App\Services\Library;

use App\Models\Library\LibraryMember;
use App\Models\Staff;
use App\Models\Student;

/**
 * One person the counter's search found (LibraryMembershipService::
 * findBorrower): a student or a member of staff, whether they are a member
 * of the library, and their member row if one exists yet.
 *
 * `note` says why somebody found is not a member - "Class VII is in Senior
 * Library" - so the counter can say it rather than show nothing.
 */
final class LibraryBorrower
{
    public function __construct(
        public readonly Student|Staff $person,
        public readonly bool $isMember,
        public readonly ?LibraryMember $member = null,
        public readonly ?string $note = null,
    ) {}

    public function isStudent(): bool
    {
        return $this->person instanceof Student;
    }

    public function type(): string
    {
        return $this->isStudent() ? LibraryMember::TYPE_STUDENT : LibraryMember::TYPE_STAFF;
    }

    public function name(): string
    {
        return $this->person->fullName();
    }

    /** Admission number or employee code - the member ID. */
    public function memberId(): ?string
    {
        return $this->person instanceof Student ? $this->person->admission_no : $this->person->employee_code;
    }

    /** "VII-B" for a student, the post for staff. */
    public function detail(): ?string
    {
        if ($this->person instanceof Student) {
            return $this->person->currentEnrollment?->classLabel();
        }

        return $this->person->postLabel();
    }

    public function isBlocked(): bool
    {
        return $this->member?->isBlocked() ?? false;
    }
}

<?php

namespace App\Support\Access;

use App\Models\SmartClass\Document;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who may read and who may manage the E-library
 * (docs/design/smart-class-elibrary-plan.md 3.1, 3.3, 8).
 *
 * Every E-library screen, the file route, the API and the "new PDF"
 * notification ask here, so "who can open it" and "who is told" never differ.
 *
 * The rules (owner, 2026-11-16 - plan 3.3):
 *
 *  - The licence and the ability come first. Staff and students read with
 *    `elibrary.view`, a parent with `elibrary.child`. A module switched off on
 *    the License Admin has already taken these out of the person's abilities
 *    (RoleAbilities), so nothing here checks the licence a second time.
 *  - E-library classes are the E-library's own list, not the ERP's classes,
 *    and nobody is kept to a class: every reader sees every E-library class
 *    and picks one - staff, parents and students alike.
 *  - The PDF's "who can read it" ticks decide: for_staff, for_parents,
 *    for_students.
 *  - A reader sees only what is switched on: the PDF, its subject, the
 *    subject's E-library class, and its chapter and topic if it has them.
 *  - Managing is the ability alone, on every class: `elibrary.manage` for
 *    class subjects, `elibrary.general` for general subjects - staff only.
 *    Whoever may manage a PDF may open it whatever its ticks or switches
 *    (canManageDocument), to check it.
 */
class ElibraryScope
{
    public const STAFF = 'staff';

    public const PARENT = 'parent';

    public const STUDENT = 'student';

    public function __construct(
        private readonly ParentScope $parents,
    ) {}

    /** Nothing is remembered between calls any more; kept for callers that reset scopes. */
    public function forget(): void {}

    /**
     * Who the person reads as: staff, a parent or a student. A member of
     * staff who is also a parent at the school reads as staff (ParentScope).
     */
    public function audience(?User $user): ?string
    {
        $scope = $user?->role?->scope;

        return match (true) {
            $user === null || $scope === null => null,
            $scope === 'student' => self::STUDENT,
            $scope === 'parent' || $this->parents->isParent($user) => self::PARENT,
            default => self::STAFF,
        };
    }

    /** The ability that opens the E-library for this person. */
    public function readAbility(?User $user): ?string
    {
        return match ($this->audience($user)) {
            self::PARENT => Abilities::CHILD_ELIBRARY,
            self::STAFF, self::STUDENT => 'elibrary.view',
            default => null,
        };
    }

    /** Whether the E-library is open to this person at all (licence + ability). */
    public function canReadAny(?User $user): bool
    {
        $ability = $this->readAbility($user);

        return $ability !== null && Abilities::allows($user, $ability);
    }

    /** Class subjects - every E-library class, its subjects, chapters, topics and PDFs. */
    public function canManageClassSubjects(User $user): bool
    {
        return $this->audience($user) === self::STAFF && Abilities::allows($user, 'elibrary.manage');
    }

    /** General subjects - their chapters, topics and PDFs. */
    public function canManageGeneral(User $user): bool
    {
        return $this->audience($user) === self::STAFF && Abilities::allows($user, 'elibrary.general');
    }

    /** Whether this person may change or remove a PDF - and so open it, whatever its ticks. */
    public function canManageDocument(User $user, Document $document): bool
    {
        return $document->isGeneral()
            ? $this->canManageGeneral($user)
            : $this->canManageClassSubjects($user);
    }

    /**
     * Whether this person may open this PDF as a reader: the ability, the
     * "who can read it" tick, and the PDF with everything above it switched
     * on. A manager checking a PDF asks canManageDocument() as well.
     */
    public function canRead(User $user, Document $document): bool
    {
        if ($document->trashed() || ! $this->canReadAny($user)) {
            return false;
        }

        return $this->tickAllows($user, $document) && $this->isSwitchedOn($document);
    }

    /**
     * Narrow a query on sc_documents to the PDFs this person may open as a
     * reader - the same rules as canRead(), in SQL.
     *
     * @param  Builder<Document>  $query
     * @return Builder<Document>
     */
    public function readableDocuments(Builder $query, User $user): Builder
    {
        $tick = $this->tickColumn($user);

        if ($tick === null || ! $this->canReadAny($user)) {
            return $query->whereRaw('1 = 0');
        }

        return $query->active()->where('sc_documents.'.$tick, true);
    }

    /** The "who can read it" column for this person, or null for nobody. */
    public function tickColumn(?User $user): ?string
    {
        return match ($this->audience($user)) {
            self::STAFF => 'for_staff',
            self::PARENT => 'for_parents',
            self::STUDENT => 'for_students',
            default => null,
        };
    }

    private function tickAllows(User $user, Document $document): bool
    {
        $column = $this->tickColumn($user);

        return $column !== null && (bool) $document->getAttribute($column);
    }

    /**
     * The PDF, its subject, the subject's E-library class, and its chapter
     * and topic when it has them, all switched on (and not removed).
     */
    private function isSwitchedOn(Document $document): bool
    {
        if (! $document->is_active) {
            return false;
        }

        $subject = $document->subject()->first();

        if ($subject === null || ! $subject->is_active) {
            return false;
        }

        if ($subject->sc_class_id !== null) {
            $class = $subject->elibraryClass()->first();

            if ($class === null || ! $class->is_active) {
                return false;
            }
        }

        if ($document->chapter_id !== null) {
            $chapter = $document->chapter()->first();

            if ($chapter === null || ! $chapter->is_active) {
                return false;
            }
        }

        if ($document->topic_id !== null) {
            $topic = $document->topic()->first();

            if ($topic === null || ! $topic->is_active) {
                return false;
            }
        }

        return true;
    }
}

<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One chosen reader of a CUSTOM notice: a role, a member of staff, or a
 * student - whose notice is read by their parents' logins, since students do
 * not sign in.
 *
 * One table for the three kinds: they are only ever asked the same question
 * ("is this person among them?"), and one table keeps that question one
 * subquery. Each kind has its own id column with a foreign key - role_id,
 * staff_id, student_id - and recipient_type says which one the row uses.
 * A removed reader's id goes NULL. Written only through NoticeService.
 */
class NoticeRecipient extends Model
{
    use BelongsToSchool;

    public const ROLE = 'ROLE';

    public const STAFF = 'STAFF';

    public const STUDENT = 'STUDENT';

    /** A class - one section of it, or all of it - read by its students' parents. */
    public const SCHOOL_CLASS = 'CLASS';

    public const TYPES = [self::ROLE, self::STAFF, self::STUDENT, self::SCHOOL_CLASS];

    /** The id column each kind is kept in. */
    public const COLUMNS = [self::ROLE => 'role_id', self::STAFF => 'staff_id', self::STUDENT => 'student_id', self::SCHOOL_CLASS => 'school_class_id'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['role_id' => 'integer', 'staff_id' => 'integer', 'student_id' => 'integer', 'school_class_id' => 'integer', 'section_id' => 'integer', 'notice_id' => 'integer'];
    }

    /** The id of the role, member of staff or student - null once removed. */
    public function recipientId(): ?int
    {
        $column = self::COLUMNS[$this->recipient_type] ?? null;

        return $column ? $this->{$column} : null;
    }

    /** @return BelongsTo<Notice, $this> */
    public function notice(): BelongsTo
    {
        return $this->belongsTo(Notice::class);
    }

    /*
     * One relation per kind, each on its own column, so a list of notices can
     * eager-load every reader's name in three queries. Read them through
     * reader().
     */

    /** @return BelongsTo<Role, $this> */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<SchoolClass, $this> */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    /** @return BelongsTo<Section, $this> */
    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    /** "12" for all of class 12's row, "12:3" for its section 3 - as the form ticks it. */
    public function classKey(): string
    {
        return $this->school_class_id.($this->section_id ? ':'.$this->section_id : '');
    }

    /** The role, member of staff or student this row names - null once removed. */
    public function reader(): Role|Staff|Student|null
    {
        return match ($this->recipient_type) {
            self::ROLE => $this->role,
            self::STAFF => $this->staff,
            self::STUDENT => $this->student,
            default => null,
        };
    }

    public function displayName(): ?string
    {
        if ($this->recipient_type === self::SCHOOL_CLASS) {
            return $this->schoolClass ? $this->schoolClass->name.($this->section ? ' ('.$this->section->name.')' : '') : null;
        }

        $reader = $this->reader();

        return match (true) {
            $reader instanceof Role => $reader->name,
            $reader instanceof Staff, $reader instanceof Student => $reader->fullName(),
            default => null,
        };
    }
}

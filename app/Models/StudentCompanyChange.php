<?php

namespace App\Models;

use App\Exceptions\LedgerIsAppendOnly;
use App\Models\Accounts\AccountCompany;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One change of a student's accounts company (multi-company plan §5.4) -
 * written by StudentCompanyChangeService, never edited or deleted.
 *
 * @property int $id
 * @property int $school_id
 * @property int $student_id
 * @property int $from_company_id
 * @property int $to_company_id
 * @property Carbon $effective_on
 * @property string $rule
 * @property string $source
 * @property int $receipts_moved
 * @property int|null $user_id
 * @property string|null $note
 * @property Carbon|null $created_at
 */
class StudentCompanyChange extends Model
{
    use BelongsToSchool;

    public const FORWARD = 'forward';

    public const MOVE = 'move';

    public const RULES = [self::FORWARD, self::MOVE];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'effective_on' => 'date',
            'receipts_moved' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (StudentCompanyChange $change) {
            // Only the count of receipts moved is filled in, once, after the move.
            if (array_diff(array_keys($change->getDirty()), ['receipts_moved', 'updated_at']) !== []) {
                throw new LedgerIsAppendOnly('A company change is a log line; it is never edited.');
            }
        });

        static::deleting(fn () => throw new LedgerIsAppendOnly('A company change is a log line; it is never deleted.'));
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<AccountCompany, $this> */
    public function fromCompany(): BelongsTo
    {
        return $this->belongsTo(AccountCompany::class, 'from_company_id');
    }

    /** @return BelongsTo<AccountCompany, $this> */
    public function toCompany(): BelongsTo
    {
        return $this->belongsTo(AccountCompany::class, 'to_company_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

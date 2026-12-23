<?php

namespace App\Models\Accounts;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A named set of filters on the accounts analysis page (M10-55), private to
 * the person who saved it. Only the choice is stored - the figures are read
 * fresh every time the view is opened.
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property array<string, mixed> $filters
 */
class AnalysisView extends Model
{
    use BelongsToCompany, BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['filters' => 'array'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

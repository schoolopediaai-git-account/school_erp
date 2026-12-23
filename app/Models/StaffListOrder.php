<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/**
 * Where one department or designation stands in this school's staff order
 * (Staff -> Staff order). Written only through StaffOrderService.
 *
 * @property int $lookup_id
 * @property int $position
 */
class StaffListOrder extends Model
{
    use BelongsToSchool;

    protected $guarded = [];
}

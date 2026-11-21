<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $target_plan_id
 * @property int $period_number
 * @property Carbon $start_date
 * @property Carbon $end_date
 */
class TargetPeriod extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['start_date' => 'date', 'end_date' => 'date', 'period_number' => 'integer'];
    }
}

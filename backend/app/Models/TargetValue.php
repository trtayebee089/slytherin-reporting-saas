<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One target: a plan's period and metric. Money in the plan's currency, ratios as fractions.
 *
 * @property int $id
 * @property int $target_plan_id
 * @property int $target_period_id
 * @property string $metric
 * @property string $value
 */
class TargetValue extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['value' => 'decimal:4'];
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(TargetPeriod::class, 'target_period_id');
    }
}

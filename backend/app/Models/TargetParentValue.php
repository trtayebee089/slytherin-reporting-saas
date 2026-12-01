<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Forecast of one additive metric for a parent ASIN and period of a target plan.
 *
 * @property int $id
 * @property int $target_plan_id
 * @property string $parent_asin
 * @property int $period_number
 * @property string $metric
 * @property string $value
 * @property string $source
 */
class TargetParentValue extends Model
{
    /** Additive metrics a forecast can hold; every other row is derived from them */
    public const METRICS = ['sales', 'units', 'promo', 'refunds', 'amazonFees', 'cogs', 'adSpend', 'sessions'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['period_number' => 'integer'];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(TargetPlan::class, 'target_plan_id');
    }
}

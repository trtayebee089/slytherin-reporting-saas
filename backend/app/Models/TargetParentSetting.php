<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How one parent's forecast is built for a target plan: base × (1 + growth).
 *
 * @property int $id
 * @property int $target_plan_id
 * @property string $parent_asin
 * @property string $base ly | previous | manual
 * @property string $sales_growth
 * @property string $ad_growth
 * @property string|null $manual_sales
 * @property string|null $manual_ad_spend
 */
class TargetParentSetting extends Model
{
    public const BASES = ['ly', 'previous', 'manual'];

    protected $guarded = ['id'];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(TargetPlan::class, 'target_plan_id');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}

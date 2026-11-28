<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Feedback text of one side (team or client) for the account ('' parent) or a parent ASIN, for a
 * period or the month (period 0).
 *
 * @property int $id
 * @property int $target_plan_id
 * @property string $parent_asin
 * @property int $period_number
 * @property string $side
 * @property string $body
 * @property string $user_name
 */
class TargetFeedback extends Model
{
    protected $table = 'target_feedback';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['period_number' => 'integer'];
    }

    /** team for agency staff, client for client viewers */
    public static function sideOf(User $user): string
    {
        return $user->role->isStaff() ? 'team' : 'client';
    }
}

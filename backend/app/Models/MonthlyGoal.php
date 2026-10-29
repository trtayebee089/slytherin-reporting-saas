<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MonthlyGoal extends Model
{
    protected $table = 'monthly_goals';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['sales_target' => 'decimal:2', 'margin_target' => 'decimal:4', 'tacos_ceiling' => 'decimal:4'];
    }
}

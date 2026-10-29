<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AlertRule extends Model
{
    protected $table = 'alert_rules';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['threshold' => 'decimal:4', 'enabled' => 'boolean', 'last_triggered_at' => 'datetime'];
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Append-only history of target changes (previous and new value, who, when, why) */
class TargetChange extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['old_value' => 'decimal:4', 'new_value' => 'decimal:4', 'created_at' => 'datetime'];
    }
}

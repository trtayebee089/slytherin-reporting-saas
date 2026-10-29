<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReviewSectionVersion extends Model
{
    protected $table = 'review_section_versions';

    protected $guarded = ['id'];

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}

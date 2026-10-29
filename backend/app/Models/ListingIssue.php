<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ListingIssue extends Model
{
    protected $table = 'listing_issues';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['detected_on' => 'date', 'resolved_at' => 'datetime'];
    }
}

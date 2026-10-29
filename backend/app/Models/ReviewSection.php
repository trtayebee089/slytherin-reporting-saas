<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ReviewSection extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['approved_at' => 'datetime'];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(ReviewDocument::class, 'review_document_id');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(ReviewSectionVersion::class)->orderByDesc('number');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(ReviewComment::class)->whereNull('parent_id')->orderBy('created_at');
    }
}

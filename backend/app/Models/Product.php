<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A parent ASIN (is_parent = true) or a sellable child / standalone ASIN.
 *
 * @property int $id
 * @property int $client_id
 * @property string $asin
 * @property string|null $parent_asin
 * @property bool $is_parent
 * @property string $title
 */
class Product extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'is_parent' => 'boolean',
            'launch_date' => 'date:Y-m-d',
            'rating' => 'float',
            'review_count' => 'integer',
            'cubic_feet' => 'float',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function marketplaces(): HasMany
    {
        return $this->hasMany(ProductMarketplace::class);
    }

    public function notes(): HasMany
    {
        return $this->hasMany(ProductNote::class)->latest();
    }

    public function shortTitle(): string
    {
        return $this->short_title ?: $this->title;
    }
}

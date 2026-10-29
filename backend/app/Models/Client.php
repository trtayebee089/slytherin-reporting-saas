<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The tenant boundary. Every reporting row belongs to exactly one client.
 *
 * @property int $id
 * @property string $slug
 * @property string $name
 * @property string $timezone
 */
class Client extends Model
{
    protected $fillable = ['slug', 'name', 'timezone', 'is_demo'];

    protected function casts(): array
    {
        return ['is_demo' => 'boolean'];
    }

    public function marketplaces(): HasMany
    {
        return $this->hasMany(ClientMarketplace::class)->orderByRaw("FIELD(marketplace, 'US', 'UK', 'CA', 'AU')");
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withTimestamps();
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /** @return list<string> marketplace codes in display order */
    public function marketplaceCodes(): array
    {
        return $this->marketplaces->pluck('marketplace')->values()->all();
    }
}

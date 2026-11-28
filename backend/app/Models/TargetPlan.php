<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A client's monthly targets for one marketplace scope (a marketplace code or ALL).
 *
 * @property int $id
 * @property int $client_id
 * @property string $marketplace
 * @property int $year
 * @property int $month
 * @property string $currency
 * @property list<int> $period_end_days
 * @property string|null $notes
 */
class TargetPlan extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['period_end_days' => 'array', 'year' => 'integer', 'month' => 'integer'];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function periods(): HasMany
    {
        return $this->hasMany(TargetPeriod::class)->orderBy('period_number');
    }

    public function values(): HasMany
    {
        return $this->hasMany(TargetValue::class);
    }

    /** Forecasts per parent ASIN (the account forecast is their sum) */
    public function parentValues(): HasMany
    {
        return $this->hasMany(TargetParentValue::class);
    }

    public function changes(): HasMany
    {
        return $this->hasMany(TargetChange::class);
    }

    public function notesLog(): HasMany
    {
        return $this->hasMany(TargetNote::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function monthKey(): string
    {
        return sprintf('%04d-%02d', $this->year, $this->month);
    }
}

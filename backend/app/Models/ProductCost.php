<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One effective-dated unit cost. Corrections supersede a row instead of changing it. */
class ProductCost extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'unit_cost' => 'decimal:4',
            'supplier_cost' => 'decimal:4',
            'effective_from' => 'date:Y-m-d',
            'superseded_at' => 'datetime',
        ];
    }

    public static function activeKey(int $productId, ?string $marketplace, string $effectiveFrom): string
    {
        return $productId.'|'.($marketplace ?? 'ALL').'|'.$effectiveFrom;
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

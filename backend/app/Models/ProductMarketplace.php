<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductMarketplace extends Model
{
    protected $table = 'product_marketplaces';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['price' => 'decimal:2', 'active' => 'boolean'];
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DataConnection extends Model
{
    protected $table = 'data_connections';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['accounts' => 'array', 'last_sync_at' => 'datetime'];
    }
}

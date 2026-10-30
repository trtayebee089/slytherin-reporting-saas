<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ImportRow extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['values' => 'array', 'source_values' => 'array', 'errors' => 'array', 'warnings' => 'array'];
    }
}

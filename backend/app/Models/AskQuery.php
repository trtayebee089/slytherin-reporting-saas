<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AskQuery extends Model
{
    protected $table = 'ask_queries';

    protected $guarded = ['id'];

    public const UPDATED_AT = null;
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClientMarketplace extends Model
{
    protected $table = 'client_marketplaces';

    protected $guarded = ['id'];

    public $timestamps = false;
}

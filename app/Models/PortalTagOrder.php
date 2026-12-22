<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PortalTagOrder extends Model
{
    protected $guarded = [];

    protected $casts = ['sent_at' => 'datetime', 'confirmed_at' => 'datetime'];
}

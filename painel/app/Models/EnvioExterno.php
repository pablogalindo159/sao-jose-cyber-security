<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EnvioExterno extends Model
{
    protected $table = 'envios_externos';

    protected $guarded = ['id'];

    protected $casts = ['dados' => 'array'];
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Plano extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['ativo' => 'boolean', 'valor' => 'decimal:2'];
}

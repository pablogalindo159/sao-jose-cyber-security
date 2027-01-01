<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Aviso extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['tentar_em' => 'datetime', 'reserva' => 'boolean'];

    public function incidente(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Incidente::class);
    }
}

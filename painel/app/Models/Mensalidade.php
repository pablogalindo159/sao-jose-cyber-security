<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Mensalidade extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['vence_em' => 'date', 'paga_em' => 'date', 'valor' => 'decimal:2'];

    public function contrato(): BelongsTo
    {
        return $this->belongsTo(Contrato::class);
    }
}

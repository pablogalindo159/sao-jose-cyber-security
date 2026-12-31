<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Vizinho extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['conhecido' => 'boolean', 'primeiro_em' => 'datetime', 'visto_em' => 'datetime'];

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    /** Celulares trocam de MAC a cada rede: o segundo dígito 2, 6, A ou E denuncia. */
    public function aleatorio(): bool
    {
        return (bool) (hexdec(substr($this->mac, 0, 2)) & 2);
    }
}

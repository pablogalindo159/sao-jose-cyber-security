<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Endereço de internet de um cliente, testado de fora. */
class Endereco extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['portas_ok' => 'array', 'dados' => 'array', 'testado_em' => 'datetime'];

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function maquina(): BelongsTo
    {
        return $this->belongsTo(Maquina::class);
    }

    /** Portas abertas que ninguém marcou como de propósito. */
    public function expostas(): array
    {
        return array_values(array_diff($this->dados['abertas'] ?? [], $this->portas_ok ?? []));
    }
}

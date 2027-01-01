<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Domínio de um cliente: site, certificado, vencimento e proteção do e-mail. */
class Dominio extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['email' => 'boolean', 'dados' => 'array', 'site_em' => 'datetime', 'testado_em' => 'datetime'];

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public static function dias(?string $data): ?int
    {
        return $data ? (int) floor(now()->diffInDays($data)) : null;
    }
}

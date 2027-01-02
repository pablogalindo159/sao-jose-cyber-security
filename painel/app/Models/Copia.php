<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Copia extends Model
{
    protected $table = 'copias';

    protected $guarded = ['id'];

    protected $hidden = ['conteudo', 'sistema'];

    // Configuração de roteador traz segredos: fica cifrada no banco.
    protected $casts = ['conteudo' => 'encrypted', 'sistema' => 'encrypted', 'completa' => 'boolean', 'sistema_em' => 'datetime'];

    public function dispositivo(): BelongsTo
    {
        return $this->belongsTo(Dispositivo::class);
    }
}

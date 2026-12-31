<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DnsGrupo extends Model
{
    public const REGISTROS = ['nenhum' => 'Nada', 'bloqueios' => 'Só os bloqueios', 'tudo' => 'Todos os sites'];

    public const DIAS = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];

    protected $table = 'dns_grupos';

    protected $guarded = ['id'];

    protected $casts = ['faixas' => 'array', 'categorias' => 'array', 'bloqueados' => 'array', 'permitidos' => 'array', 'livre' => 'array'];

    public function servidor(): BelongsTo
    {
        return $this->belongsTo(DnsServidor::class, 'servidor_id');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DnsServidor extends Model
{
    public const VERSAO_APP = '1.2.0';

    protected $table = 'dns_servidores';

    protected $guarded = ['id'];

    protected $casts = ['ativo' => 'boolean', 'acima' => 'array', 'internos' => 'array', 'estado' => 'array', 'estado_em' => 'datetime'];

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function maquina(): BelongsTo
    {
        return $this->belongsTo(Maquina::class);
    }

    public function grupos(): HasMany
    {
        return $this->hasMany(DnsGrupo::class, 'servidor_id')->orderBy('id');
    }

    /** [classe da etiqueta, texto, explicação] */
    public function situacao(): array
    {
        $m = $this->maquina;

        return match (true) {
            ! $this->ativo => ['', 'Desligado', null],
            (bool) $m->desvinculada_em => ['offline', 'Sem máquina', 'O app foi removido deste computador. Mude o DNS da rede ou reinstale o app.'],
            ! $m->online() => ['offline', 'Sem contato', 'A máquina não responde. Se ela estiver desligada, a rede está usando o DNS reserva.'],
            version_compare($m->versao_app, self::VERSAO_APP, '<') => ['media', 'Atualizando o app', 'O app desta máquina vai se atualizar sozinho em alguns minutos.'],
            ! $this->estado_em || $this->estado_em->lt(now()->subMinutes(config('sj.minutos_offline'))) => ['media', 'Ligando', 'O app recebe a configuração em até dois minutos.'],
            ! ($this->estado['ok'] ?? false) => ['offline', 'Com problema', $this->estado['erro'] ?? 'Erro não informado.'],
            default => ['online', 'Funcionando', null],
        };
    }

    public function ip(): ?string
    {
        return $this->estado['enderecos'][0] ?? null;
    }
}

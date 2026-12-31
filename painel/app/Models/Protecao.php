<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Ação de proteção que dá para desfazer. */
class Protecao extends Model
{
    public const ESTADOS = [
        'aplicando' => ['media', 'Aplicando'], 'ativa' => ['critica', 'Aguardando sua decisão'], 'mantida' => ['online', 'Mantida'],
        'desfazendo' => ['media', 'Voltando'], 'desfeita' => ['', 'Desfeita'], 'falhou' => ['offline', 'Falhou'],
    ];

    /** Valem agora, ou estão a caminho de valer. */
    public const VALENDO = ['aplicando', 'ativa', 'mantida'];

    public const ORIGENS = ['app' => 'App, na hora', 'regra' => 'Regra automática', 'ia' => 'IA', 'tecnico' => 'Técnico'];

    protected $table = 'protecoes';

    protected $guarded = ['id'];

    protected $casts = ['decidido_em' => 'datetime', 'expira_em' => 'datetime'];

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function maquina(): BelongsTo
    {
        return $this->belongsTo(Maquina::class);
    }

    public function dispositivo(): BelongsTo
    {
        return $this->belongsTo(Dispositivo::class);
    }

    public function incidente(): BelongsTo
    {
        return $this->belongsTo(Incidente::class);
    }

    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decidido_por');
    }

    public function alvo(): Maquina|Dispositivo|null
    {
        return $this->maquina ?? $this->dispositivo;
    }

    public function nome(): string
    {
        return match ($this->tipo) {
            'isolar' => 'Computador isolado da rede',
            'bloquear_ip' => "IP {$this->valor} bloqueado",
            default => 'Correção: '.(config("protecao.correcoes.{$this->valor}.nome") ?? $this->valor),
        };
    }
}

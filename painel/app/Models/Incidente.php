<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Incidente extends Model
{
    public const SEVERIDADES = ['critica' => 'Crítica', 'alta' => 'Alta', 'media' => 'Média', 'baixa' => 'Baixa'];

    public const ORDEM = "case severidade when 'critica' then 0 when 'alta' then 1 when 'media' then 2 else 3 end";

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['aberto_em' => 'datetime', 'assumido_em' => 'datetime', 'resolvido_em' => 'datetime', 'prazo_em' => 'datetime', 'escalado_em' => 'datetime'];
    }

    public function maquina(): BelongsTo
    {
        return $this->belongsTo(Maquina::class);
    }

    public function dispositivo(): BelongsTo
    {
        return $this->belongsTo(Dispositivo::class);
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    /** Só nos alertas do local inteiro; nos outros, a filial é a do equipamento. */
    public function unidade(): BelongsTo
    {
        return $this->belongsTo(Unidade::class);
    }

    public function local(): ?Unidade
    {
        return $this->maquina?->unidade ?? $this->dispositivo?->unidade ?? $this->unidade;
    }

    public function itens(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(IncidenteItem::class);
    }

    /** Equipamento que originou, ou o cliente nos chamados e alertas gerais. */
    public function origem(): Maquina|Dispositivo|Cliente|null
    {
        return $this->maquina ?? $this->dispositivo ?? $this->cliente;
    }

    public function atrasado(): bool
    {
        return $this->prazo_em && ($this->resolvido_em ?? now())->gt($this->prazo_em);
    }

    public function responsavel(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assumido_por');
    }

    public function situacao(): string
    {
        return $this->resolvido_em ? 'Resolvido' : ($this->assumido_em ? 'Em atendimento' : 'Aberto');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Maquina extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['token_hash', 'identificador', 'senha_fixa'];

    protected function casts(): array
    {
        return [
            'visto_em' => 'datetime', 'nobreak' => 'array', 'nobreak_estado' => 'array', 'nobreak_em' => 'datetime', 'piloto' => 'boolean', 'dns_estado' => 'array', 'dns_estado_em' => 'datetime', 'desvinculada_em' => 'datetime', 'inventario_em' => 'datetime',
            'avisar_offline' => 'boolean', 'senha_fixa' => 'encrypted', 'senha_fixa_em' => 'datetime',
            'atual' => 'array', 'seguranca' => 'array', 'contadores' => 'array', 'inventario' => 'array',
            'servicos_vigiados' => 'array', 'servicos' => 'array', 'vms' => 'array', 'vms_vigiadas' => 'array', 'pastas_protegidas' => 'array', 'pastas_registradas' => 'array', 'arquivos_estado' => 'array', 'nunca_isolar' => 'boolean', 'sem_backup' => 'boolean', 'protecao_estado' => 'array',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function unidade(): BelongsTo
    {
        return $this->belongsTo(Unidade::class);
    }

    public function metricas(): HasMany
    {
        return $this->hasMany(Metrica::class);
    }

    public function backups(): HasMany
    {
        return $this->hasMany(Backup::class);
    }

    public function incidentes(): HasMany
    {
        return $this->hasMany(Incidente::class);
    }

    /** Vinculadas e de cliente ativo: as que contam nos números do painel. */
    public function scopeEmUso(Builder $q): void
    {
        $q->whereNull('desvinculada_em')->whereHas('cliente', fn ($c) => $c->where('ativo', true));
    }

    public function titulo(): string
    {
        return $this->apelido ?: $this->nome;
    }

    public function link(): string
    {
        return '/maquinas/'.$this->uuid;
    }

    public function dispositivos(): HasMany
    {
        return $this->hasMany(Dispositivo::class);
    }

    /** Pedido de senha fixa que a máquina ainda não respondeu. */
    public function trocandoSenha(): bool
    {
        return Comando::where('maquina_id', $this->id)->whereIn('tipo', Comando::SENHA_FIXA)->whereIn('estado', ['pendente', 'enviado'])->where('created_at', '>', now()->subMinutes(10))->exists();
    }

    public function online(): bool
    {
        return ! $this->desvinculada_em && $this->visto_em && $this->visto_em->gt(now()->subMinutes(config('sj.minutos_offline')));
    }

    public function situacao(): string
    {
        return $this->desvinculada_em ? 'desvinculada' : ($this->online() ? 'online' : 'offline');
    }
}

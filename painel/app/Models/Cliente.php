<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Cliente extends Model
{
    protected $fillable = ['nome', 'documento', 'telefone', 'email', 'codigo_externo', 'autorizado_em', 'observacoes', 'ativo', 'relatorio_email'];

    protected function casts(): array
    {
        return ['rede_desde' => 'datetime', 'autorizado_em' => 'date', 'protecao' => 'array', 'dns_aviso_em' => 'date', 'ativo' => 'boolean'];
    }

    public function unidades(): HasMany
    {
        return $this->hasMany(Unidade::class);
    }

    public function maquinas(): HasMany
    {
        return $this->hasMany(Maquina::class);
    }

    public function dispositivos(): HasMany
    {
        return $this->hasMany(Dispositivo::class);
    }

    public function contratos(): HasMany
    {
        return $this->hasMany(Contrato::class);
    }

    public function titulo(): string
    {
        return $this->nome;
    }

    public function link(): string
    {
        return '/clientes/'.$this->id;
    }

    public function codigos(): HasMany
    {
        return $this->hasMany(CodigoAtivacao::class);
    }
}

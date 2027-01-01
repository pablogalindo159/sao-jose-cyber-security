<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Cliente extends Model
{
    protected $fillable = ['nome', 'documento', 'telefone', 'email', 'codigo_externo', 'autorizado_em', 'observacoes', 'ativo', 'relatorio_email', 'acesso_avisar', 'acesso_ini', 'acesso_fim', 'acesso_fds', 'acesso_livres'];

    protected $attributes = ['acesso_avisar' => true, 'acesso_ini' => '06:00', 'acesso_fim' => '22:00', 'acesso_fds' => true];

    protected function casts(): array
    {
        return ['rede_desde' => 'datetime', 'autorizado_em' => 'date', 'protecao' => 'array', 'dns_aviso_em' => 'date', 'ativo' => 'boolean', 'acesso_avisar' => 'boolean', 'acesso_fds' => 'boolean', 'acesso_livres' => 'array'];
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

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Acesso extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['inicio' => 'datetime', 'fim' => 'datetime'];

    public function maquina(): BelongsTo
    {
        return $this->belongsTo(Maquina::class);
    }

    public function comando(): BelongsTo
    {
        return $this->belongsTo(Comando::class);
    }

    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Encerra e troca a senha por outra que ninguém conhece, a não ser que a máquina use senha fixa. */
    public function encerrar(?int $minutos = null): void
    {
        $this->update(['fim' => now(), 'minutos' => $minutos ?? max(1, (int) $this->inicio->diffInMinutes(now()))]);
        $this->comando?->update(['parametros' => null]);
        if ($this->maquina->senha_fixa) {
            return;
        }
        Comando::create(['maquina_id' => $this->maquina_id, 'user_id' => $this->user_id, 'tipo' => 'rustdesk_senha', 'parametros' => ['senha' => bin2hex(random_bytes(24))]]);
    }
}

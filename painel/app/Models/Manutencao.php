<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Período em que um cliente, unidade ou equipamento não gera alertas. Segurança nunca é silenciada. */
class Manutencao extends Model
{
    public const HORAS = [1 => '1 hora', 2 => '2 horas', 4 => '4 horas', 8 => '8 horas', 24 => '1 dia', 72 => '3 dias'];

    protected $table = 'manutencoes';

    protected $guarded = ['id'];

    protected $casts = ['ate' => 'datetime'];

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function unidade(): BelongsTo
    {
        return $this->belongsTo(Unidade::class);
    }

    public function maquina(): BelongsTo
    {
        return $this->belongsTo(Maquina::class);
    }

    public function dispositivo(): BelongsTo
    {
        return $this->belongsTo(Dispositivo::class);
    }

    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function scopeValendo(Builder $q): void
    {
        $q->where('ate', '>', now());
    }

    public function alvo(): string
    {
        return $this->cliente->nome.(($x = $this->maquina?->titulo() ?? $this->dispositivo?->nome ?? $this->unidade?->nome) ? ' / '.$x : '');
    }

    /** O que vale para um alerta com estes campos (cliente_id, maquina_id, dispositivo_id, unidade_id). */
    public static function de(array $c): ?self
    {
        if (empty($c['cliente_id']) || ! ($l = self::valendo()->where('cliente_id', $c['cliente_id'])->orderByDesc('ate')->get())->count()) {
            return null;
        }
        $m = $c['maquina_id'] ?? null;
        $d = $c['dispositivo_id'] ?? null;
        $u = array_key_exists('unidade_id', $c) ? $c['unidade_id'] : ($m ? Maquina::whereKey($m)->value('unidade_id') : ($d ? Dispositivo::whereKey($d)->value('unidade_id') : null));

        return $l->first(fn ($x) => match (true) {
            $x->maquina_id !== null => $x->maquina_id === $m,
            $x->dispositivo_id !== null => $x->dispositivo_id === $d,
            $x->unidade_id !== null => $x->unidade_id === $u,
            default => true,
        });
    }
}

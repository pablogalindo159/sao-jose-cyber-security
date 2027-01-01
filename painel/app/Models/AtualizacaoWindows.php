<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AtualizacaoWindows extends Model
{
    public const VERSAO_APP = '1.13.0';

    public const HORAS = 4;

    public const QUE = ['seguranca' => 'Só segurança', 'todas' => 'Todas'];

    public const VIVAS = ['agendada', 'rodando', 'reiniciando'];

    public const ESTADOS = ['agendada' => ['', 'Agendada'], 'rodando' => ['media', 'Instalando'], 'reiniciando' => ['media', 'Reiniciando'], 'pronta' => ['online', 'Pronta'], 'erro' => ['offline', 'Falhou'], 'perdida' => ['offline', 'PC estava desligado'], 'cancelada' => ['', 'Cancelada']];

    protected $table = 'atualizacoes_windows';

    protected $guarded = ['id'];

    protected $casts = ['reiniciar' => 'boolean', 'semanal' => 'boolean', 'quando' => 'datetime', 'limite' => 'datetime', 'visto_em' => 'datetime', 'dados' => 'array'];

    public function maquina(): BelongsTo
    {
        return $this->belongsTo(Maquina::class);
    }

    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function scopeVivas(Builder $q): void
    {
        $q->whereIn('estado', self::VIVAS);
    }

    public function falhas(): int
    {
        return collect($this->dados['itens'] ?? [])->where('ok', false)->count();
    }

    /** Uma linha para a tela. */
    public function resumo(): string
    {
        $d = $this->dados ?? [];
        $n = count($d['itens'] ?? []);

        return collect([
            $this->estado === 'rodando' ? (($d['total'] ?? 0) ? ($d['feitas'] ?? 0).' de '.$d['total'] : 'Procurando') : null,
            $this->estado === 'pronta' ? ($n ? ($n - $this->falhas()).' instalada(s)' : 'Nada para instalar') : null,
            $this->falhas() ? $this->falhas().' falharam' : null,
            $this->estado === 'pronta' && ! empty($d['reiniciou']) ? 'reiniciou' : null,
            $this->estado === 'pronta' && ! empty($d['falta']) ? 'falta reiniciar' : null,
            $d['erro'] ?? null,
        ])->filter()->join(' · ');
    }
}

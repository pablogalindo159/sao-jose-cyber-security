<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Contrato extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['inicio' => 'date', 'fim' => 'date', 'proximo_reajuste' => 'date', 'ativo' => 'boolean', 'gerar_mensalidade' => 'boolean', 'valor' => 'decimal:2'];

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function plano(): BelongsTo
    {
        return $this->belongsTo(Plano::class);
    }

    public function mensalidades(): HasMany
    {
        return $this->hasMany(Mensalidade::class);
    }

    /** Uso da franquia no mês: a contagem zera no dia 1º. */
    public function uso(CarbonInterface $mes): array
    {
        $de = $mes->copy()->startOfMonth();
        $itens = IncidenteItem::whereHas('incidente', fn ($q) => $q->where('cliente_id', $this->cliente_id))
            ->whereBetween('created_at', [$de, $de->copy()->endOfMonth()])->where('minutos', '>', 0)->get(['incidente_id', 'minutos', 'modalidade', 'created_at']);
        $remoto = (int) $itens->where('modalidade', 'remoto')->sum('minutos');
        // Uma visita por chamado e por dia, mesmo com vários registros.
        $visitas = $itens->where('modalidade', 'externo')->unique(fn ($i) => $i->incidente_id.$i->created_at->toDateString())->count();

        return ['remoto' => $remoto, 'visitas' => $visitas, 'excede_min' => max(0, $remoto - $this->horas_remoto * 60), 'excede_visitas' => max(0, $visitas - $this->visitas)];
    }
}

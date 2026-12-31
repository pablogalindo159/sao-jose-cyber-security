<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Um computador na conta de backup em nuvem. */
class Backup extends Model
{
    public const RESULTADOS = ['ok' => 'Feito', 'falhou' => 'Falhou', 'andamento' => 'Em andamento', 'cancelado' => 'Cancelado', 'nunca' => 'Nunca rodou', 'outro' => 'Sem informação'];

    protected $guarded = ['id'];

    protected $casts = ['ultimo' => 'datetime', 'ultimo_ok' => 'datetime', 'proximo' => 'datetime', 'sumiu_em' => 'datetime', 'manual' => 'boolean', 'ignorar' => 'boolean'];

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function maquina(): BelongsTo
    {
        return $this->belongsTo(Maquina::class);
    }

    public function scopeValendo(Builder $q): void
    {
        $q->whereNull('sumiu_em')->where('ignorar', false)->where(fn ($w) => $w->whereNull('situacao')->orWhere('situacao', '!=', 'archived'));
    }

    public function titulo(): string
    {
        return $this->maquina?->titulo() ?? $this->nome;
    }

    /** Desde quando está sem um backup bom. Sem histórico, conta de quando o painel conheceu a máquina. */
    public function semDesde(): CarbonInterface
    {
        return $this->ultimo_ok ?? $this->created_at;
    }

    public function atrasado(): bool
    {
        return $this->semDesde()->lt(now()->subDays(max(1, (int) Ajuste::ler('idr_dias'))));
    }

    /** [cor, texto] */
    public function selo(): array
    {
        return match (true) {
            $this->resultado === 'falhou' => ['critica', 'Falhou'],
            $this->atrasado() => ['critica', 'Atrasado'],
            $this->resultado === 'ok' => ['online', 'Em dia'],
            default => ['media', self::RESULTADOS[$this->resultado] ?? 'Sem informação'],
        };
    }
}

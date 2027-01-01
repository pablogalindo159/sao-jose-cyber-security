<?php

namespace App\Services;

use App\Models\Dispositivo;
use App\Models\Maquina;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Quem mais usa a rede, pela placa de cada máquina com o app. Soma internet e rede interna. */
class RedePorPc
{
    /** @return Collection<int, array{m: Maquina, rx: float, tx: float, gb: float}> do maior para o menor */
    public function ranking(int $cliente, CarbonInterface $de, CarbonInterface $ate, ?int $unidade = null): Collection
    {
        $ms = Maquina::with('unidade')->where('cliente_id', $cliente)->whereNull('desvinculada_em')->when($unidade, fn ($q) => $q->where('unidade_id', $unidade))->get()->keyBy('id');

        return DB::table('metricas')->whereIn('maquina_id', $ms->keys())->where('registrado_em', '>=', $de)->where('registrado_em', '<', $ate)->whereNotNull('rx')
            ->groupBy('maquina_id')->selectRaw('maquina_id, avg(rx) as rx, avg(tx) as tx, sum(rx + tx) as soma')->get()
            // Cada leitura cobre um intervalo de envio, mais o sorteio de até 5 s que o app acrescenta.
            ->map(fn ($x) => ['m' => $ms[$x->maquina_id], 'rx' => (float) $x->rx, 'tx' => (float) $x->tx, 'gb' => $x->soma * (config('sj.intervalo_status') + 2.5) / 8e9])
            ->sortByDesc('gb')->values();
    }

    /** "Mais usavam: CAIXA-01 (45 Mbps) e SRV (12 Mbps)", para completar o alerta de link cheio. */
    public function culpados(Dispositivo $d, string $sentido, CarbonInterface $de, CarbonInterface $ate): string
    {
        // Máquinas sem unidade marcada não podem sumir do aviso.
        $r = $this->ranking($d->cliente_id, $de, $ate, $d->unidade_id);
        $r = $r->isEmpty() && $d->unidade_id ? $this->ranking($d->cliente_id, $de, $ate) : $r;
        $l = $r->sortByDesc($sentido)->filter(fn ($x) => $x[$sentido] >= 1e6)->take(3)
            ->map(fn ($x) => mb_substr($x['m']->titulo(), 0, 30).' ('.self::mbps($x[$sentido]).')');

        return $l->isEmpty() ? '' : '. Mais usavam: '.$l->join(', ', ' e ');
    }

    public static function mbps(?float $bps): string
    {
        $m = ($bps ?? 0) / 1e6;

        return number_format($m, $m >= 10 ? 0 : 1, ',', '.').' Mbps';
    }

    public static function volume(float $gb): string
    {
        return $gb >= 1000 ? number_format($gb / 1000, 1, ',', '.').' TB' : ($gb >= 1 ? number_format($gb, 1, ',', '.').' GB' : number_format($gb * 1000, 0, ',', '.').' MB');
    }
}

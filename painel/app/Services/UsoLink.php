<?php

namespace App\Services;

use App\Models\Dispositivo;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Compara o tráfego com a velocidade contratada. Trabalha com médias de 10 minutos, então pico curto não conta. */
class UsoLink
{
    public const VEREDITOS = [
        'contratar' => ['Contratar mais', 'critica'],
        'acompanhar' => ['Acompanhar', 'media'],
        'suficiente' => ['Suficiente', 'online'],
        'sem dados' => ['Medindo', ''],
    ];

    public function __construct(private Avaliador $avaliador, private RedePorPc $pcs) {}

    /** Faixas de 10 minutos em % do contratado: [início => [download, upload]]. */
    private function faixas(Dispositivo $d, CarbonInterface $de, CarbonInterface $ate): array
    {
        if (! $d->link_down || ! $d->link_up) {
            return [];
        }
        $de = $d->link_desde?->gt($de) ? $d->link_desde : $de;
        $r = [];
        foreach (DB::table('trafego')->where('dispositivo_id', $d->id)->where('inicio', '>=', $de)->where('inicio', '<', $ate)->where('amostras', '>', 0)->orderBy('inicio')->get() as $x) {
            $r[Carbon::parse($x->inicio)->timestamp] = [$x->rx / $x->amostras / 1e4 / $d->link_down, $x->tx / $x->amostras / 1e4 / $d->link_up];
        }

        return $r;
    }

    public function analisar(Dispositivo $d, CarbonInterface $de, CarbonInterface $ate): array
    {
        $c = config('sj.link');
        $dias = $horas = $down = $up = [];
        foreach ($this->faixas($d, $de, $ate) as $t => [$rx, $tx]) {
            $dia = date('Y-m-d', $t);
            $dias[$dia] ??= ['leituras' => 0, 'cheio' => 0, 'alto' => 0, 'down' => 0, 'up' => 0];
            $m = max($rx, $tx);
            $dias[$dia]['leituras']++;
            $dias[$dia]['cheio'] += $m >= $c['cheio'] ? 10 : 0;
            $dias[$dia]['alto'] += $m >= $c['alto'] ? 10 : 0;
            $dias[$dia]['down'] = max($dias[$dia]['down'], $rx);
            $dias[$dia]['up'] = max($dias[$dia]['up'], $tx);
            if ($m >= $c['cheio']) {
                $h = (int) date('G', $t);
                $horas[$h] = ($horas[$h] ?? 0) + 1;
            }
            $down[] = $rx;
            $up[] = $tx;
        }
        // O pior trecho de 7 dias decide: em um mês, cheio em 3 dias espalhados não é falta de link.
        $janela = fn (string $k) => collect($dias)->keys()->map(fn ($i) => collect($dias)->filter(fn ($x, $y) => $y >= $i && $y < date('Y-m-d', strtotime("$i +7 days")) && $x[$k] >= $c['minutos'])->count())->max() ?? 0;
        $validos = collect($dias)->where('leituras', '>=', 72)->count();
        arsort($horas);

        return [
            'veredito' => match (true) {
                $janela('cheio') >= $c['dias'] => 'contratar',
                $janela('cheio') >= 1 || $janela('alto') >= $c['dias'] => 'acompanhar',
                $validos >= 3 => 'suficiente',
                default => 'sem dados',
            },
            'dias' => $dias, 'dias_cheios' => collect($dias)->where('cheio', '>=', $c['minutos'])->count(), 'minutos' => collect($dias)->sum('cheio'),
            'hora' => array_key_first($horas), 'down' => $this->quase($down), 'up' => $this->quase($up),
        ];
    }

    /** Uso que só é superado em 5% do tempo: ignora os picos. */
    private function quase(array $v): ?float
    {
        if (! $v) {
            return null;
        }
        sort($v);

        return $v[(int) floor((count($v) - 1) * .95)];
    }

    private function vigiados()
    {
        return Dispositivo::emUso()->whereNotNull('link_down')->whereNotNull('link_up');
    }

    /** Link cheio sem parar por uma hora. */
    public function agora(): void
    {
        $c = config('sj.link');
        $fim = intdiv(now()->timestamp, 600) * 600;
        $this->vigiados()->each(function (Dispositivo $d) use ($c, $fim) {
            $de = Carbon::createFromTimestamp($fim - 3600, config('app.timezone'));
            $ate = Carbon::createFromTimestamp($fim, config('app.timezone'));
            $f = $this->faixas($d, $de, $ate);
            foreach (['download', 'upload'] as $n => $nome) {
                $v = array_column($f, $n);
                $ult = array_slice($v, -3);
                if (count($v) === 6 && min($v) >= $c['cheio']) {
                    $this->avaliador->abrir($d, 'link_'.$nome, 'media', "Link cheio há mais de 1 hora: $nome em ".round(array_sum($v) / 6).'% do contratado'.$this->pcs->culpados($d, $nome === 'download' ? 'rx' : 'tx', $de, $ate));
                } elseif (count($ult) === 3 && max($ult) < $c['normal']) {
                    $this->avaliador->resolver($d, 'link_'.$nome);
                }
            }
        });
    }

    /** Uma vez por dia, com os últimos 7 dias completos. */
    public function recomendar(): void
    {
        $this->vigiados()->each(function (Dispositivo $d) {
            $a = $this->analisar($d, today()->subDays(7), today());
            if ($a['veredito'] === 'contratar') {
                $this->avaliador->abrir($d, 'link_contratar', 'media', "Contratar mais internet: link cheio em {$a['dias_cheios']} dos últimos 7 dias, mais por volta das {$a['hora']}h");
            } elseif ($a['dias_cheios'] <= 1 && $a['veredito'] !== 'sem dados') {
                $this->avaliador->resolver($d, 'link_contratar');
            }
        });
    }
}

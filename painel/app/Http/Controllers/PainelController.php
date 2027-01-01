<?php

namespace App\Http\Controllers;

use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\Incidente;
use App\Models\Maquina;
use App\Models\Unidade;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PainelController extends Controller
{
    public function __invoke(Request $r)
    {
        $maquinas = Maquina::emUso()->get(['id', 'uuid', 'cliente_id', 'unidade_id', 'tipo', 'sistema', 'visto_em', 'desvinculada_em', 'created_at']);
        $disp = Dispositivo::emUso()->with('unidade', 'cliente')->orderBy('nome')->get();
        $abertos = Incidente::whereNull('resolvido_em')->get(['maquina_id', 'dispositivo_id', 'severidade']);
        $comIncidente = ['m' => $abertos->pluck('maquina_id')->filter()->flip(), 'd' => $abertos->pluck('dispositivo_id')->filter()->flip()];

        // Situação de cada equipamento: online, atenção (online com incidente), offline ou sem dados.
        $sit = fn ($x) => ($s = $x->situacao()) === 'online' && $comIncidente[$x instanceof Maquina ? 'm' : 'd']->has($x->id) ? 'atencao' : $s;
        $todos = collect($maquinas->all())->concat($disp->all());
        $conta = $todos->countBy($sit);

        $mes = now()->startOfMonth();
        $bordas = $disp->whereIn('tipo', Dispositivo::BORDA);
        $vpns = $disp->where('tipo', 'vpn');
        $servidores = $maquinas->where('tipo', 'servidor');
        $porSev = $abertos->countBy('severidade');

        return view('painel', [
            'parado' => \App\Services\Notificador::parado(), 'manutencoes' => \App\Models\Manutencao::valendo()->with('cliente', 'unidade', 'maquina', 'dispositivo')->orderBy('ate')->limit(10)->get(),
            'clientes' => Cliente::where('ativo', true)->count(),
            'clientesMes' => Cliente::where('ativo', true)->where('created_at', '>=', $mes)->count(),
            'unidades' => Unidade::whereHas('cliente', fn ($c) => $c->where('ativo', true))->count(),
            'unidadesMes' => Unidade::whereHas('cliente', fn ($c) => $c->where('ativo', true))->where('created_at', '>=', $mes)->count(),
            'roteadores' => $bordas->count(), 'roteadoresOn' => $bordas->filter(fn ($d) => $d->situacao() === 'online')->count(),
            'servidores' => $servidores->count(), 'servidoresOn' => $servidores->filter->online()->count(),
            'vpns' => $vpns, 'vpnsOn' => $vpns->filter(fn ($d) => $d->situacao() === 'online')->count(),
            'porSev' => $porSev, 'conta' => $conta, 'total' => $todos->count(),
            'rede' => $this->disponibilidade($disp->pluck('id')),
            'tipos' => $this->tipos($maquinas, $disp),
            'recentes' => Incidente::with('cliente', 'maquina.cliente', 'maquina.unidade', 'dispositivo.cliente', 'dispositivo.unidade')->latest('aberto_em')->latest('id')->limit(5)->get(),
            'topo' => $this->topologia((int) $r->query('cliente'), $todos, $sit),
        ]);
    }

    private function tipos(Collection $maquinas, Collection $disp): array
    {
        $l = [];
        $por = function (string $nome, string $ic, Collection $x, string $url) use (&$l) {
            if ($x->isNotEmpty()) {
                $l[] = [$nome, $ic, $x->count(), $x->filter(fn ($e) => $e->situacao() === 'online')->count(), $url];
            }
        };
        foreach (Dispositivo::TIPOS as $t => [$nome, $ic]) {
            if ($t !== 'vpn') {
                $por($nome, $ic, $disp->where('tipo', $t), '/dispositivos');
            }
        }
        $por('Windows Server', 'win', $maquinas->where('tipo', 'servidor')->where('sistema', 'windows'), '/maquinas?tipo=servidor');
        $por('Servidor Linux', 'server', $maquinas->where('tipo', 'servidor')->where('sistema', 'linux'), '/maquinas?tipo=servidor');
        $por('Computadores', 'pc', $maquinas->where('tipo', 'estacao'), '/maquinas?tipo=estacao');

        return $l;
    }

    private function disponibilidade(Collection $ids): ?array
    {
        $fim = intdiv(now()->timestamp, 600) * 600;
        $ini = $fim - 143 * 600;
        $linhas = DB::table('disponibilidade')->whereIn('dispositivo_id', $ids)->where('inicio', '>=', now()->setTimestamp($ini))
            ->groupBy('inicio')->selectRaw('inicio, sum(total) as total, sum(ok) as ok')->get()->keyBy(fn ($x) => strtotime($x->inicio));
        $total = $linhas->sum('total');
        if (! $total) {
            return null;
        }
        $v = $h = [];
        for ($t = $ini; $t <= $fim; $t += 600) {
            $h[] = date('H:i', $t);
            $v[] = isset($linhas[$t]) && $linhas[$t]->total ? round($linhas[$t]->ok / $linhas[$t]->total * 100, 2) : null;
        }
        $lidos = array_values(array_filter($v, fn ($x) => $x !== null));
        // Escala: começa no degrau logo abaixo da pior leitura.
        $piso = 0;
        foreach ([98, 95, 90, 80, 50] as $p) {
            if (min($lidos) >= $p) {
                $piso = $p;
                break;
            }
        }

        return [
            'valores' => $v, 'horas' => $h, 'piso' => $piso, 'agora' => end($lidos),
            'media' => $linhas->sum('ok') / $total * 100,
            'minutosFora' => (int) round(($total - $linhas->sum('ok')) * config('sj.intervalo_status') / 60),
        ];
    }

    private function topologia(int $escolhido, Collection $equip, callable $sit): ?array
    {
        $opcoes = Cliente::where('ativo', true)->has('unidades')->withCount('unidades')->orderByDesc('unidades_count')->orderBy('nome')->get(['id', 'nome']);
        $cliente = $opcoes->firstWhere('id', $escolhido) ?? $opcoes->first();
        if (! $cliente) {
            return null;
        }
        $us = $cliente->unidades()->orderByDesc('central')->orderBy('id')->get()->map(function (Unidade $u) use ($equip, $sit) {
            $s = $equip->where('unidade_id', $u->id)->map(fn ($e) => [$sit($e), $e instanceof Dispositivo && in_array($e->tipo, Dispositivo::DERRUBA, true)]);
            $lista = $s->pluck(0);
            $u->estado = match (true) {
                $lista->reject(fn ($x) => $x === 'sem dados')->isEmpty() => 'sem dados',
                $s->contains(fn ($x) => $x[1] && $x[0] === 'offline'), ! $lista->contains('online') && ! $lista->contains('atencao') => 'offline',
                $lista->contains('offline'), $lista->contains('atencao') => 'atencao',
                default => 'online',
            };

            return $u;
        });

        return ['cliente' => $cliente, 'opcoes' => $opcoes, 'central' => $us->firstWhere('central', true) ?? $us->first(), 'todas' => $us];
    }
}

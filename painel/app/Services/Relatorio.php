<?php

namespace App\Services;

use App\Models\Cliente;
use App\Models\Contrato;
use App\Models\Dispositivo;
use App\Models\Evento;
use App\Models\Incidente;
use App\Models\IncidenteItem;
use App\Models\Maquina;
use App\Models\Unidade;
use Carbon\CarbonInterface;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\DB;

class Relatorio
{
    public function incidentes(Cliente $c, ?Unidade $u, CarbonInterface $de, CarbonInterface $ate)
    {
        return Incidente::with('maquina', 'dispositivo', 'responsavel')->where('cliente_id', $c->id)->whereBetween('aberto_em', [$de, $ate])
            ->when($u, fn ($q) => $q->where(fn ($w) => $w->whereHas('maquina', fn ($m) => $m->where('unidade_id', $u->id))->orWhereHas('dispositivo', fn ($m) => $m->where('unidade_id', $u->id))))->orderBy('aberto_em')->get();
    }

    public function dados(Cliente $c, ?Unidade $u, CarbonInterface $de, CarbonInterface $ate): array
    {
        $inc = $this->incidentes($c, $u, $de, $ate);
        $disp = Dispositivo::with('unidade')->where('cliente_id', $c->id)->when($u, fn ($q) => $q->where('unidade_id', $u->id))->orderBy('nome')->get();
        $soma = DB::table('disponibilidade')->whereIn('dispositivo_id', $disp->pluck('id'))->whereBetween('inicio', [$de, $ate])->groupBy('dispositivo_id')->selectRaw('dispositivo_id, sum(total) as total, sum(ok) as ok')->get()->keyBy('dispositivo_id');
        $quedas = $inc->where('tipo', 'offline');
        $min = fn ($i) => $i->aberto_em->diffInMinutes(($i->resolvido_em ?? now())->min($ate));
        $serv = Maquina::where('cliente_id', $c->id)->where('tipo', 'servidor')->when($u, fn ($q) => $q->where('unidade_id', $u->id))->where('created_at', '<=', $ate)->orderBy('nome')->get();
        $med = DB::table('metricas')->whereIn('maquina_id', $serv->pluck('id'))->whereBetween('registrado_em', [$de, $ate])->groupBy('maquina_id')->selectRaw('maquina_id, avg(cpu) as cpu, avg(memoria) as memoria, max(disco) as disco')->get()->keyBy('maquina_id');
        $res = $inc->whereNotNull('resolvido_em');
        $contrato = Contrato::with('plano')->where('cliente_id', $c->id)->where('ativo', true)->first();

        return [
            'c' => $c, 'u' => $u, 'de' => $de, 'ate' => $ate, 'inc' => $inc,
            'disp' => $disp->map(fn ($d) => ['d' => $d, 'pct' => ($s = $soma->get($d->id)) && $s->total ? $s->ok / $s->total * 100 : null, 'quedas' => $quedas->where('dispositivo_id', $d->id)->count(), 'fora' => (int) $quedas->where('dispositivo_id', $d->id)->sum($min)]),
            'links' => $disp->whereNotNull('link_down')->map(fn ($d) => ['d' => $d, 'uso' => app(UsoLink::class)->analisar($d, $de, $ate)])->values(),
            'sites' => DB::table('dns_acessos')->join('dns_servidores', 'dns_servidores.id', '=', 'dns_acessos.servidor_id')->leftJoin('maquinas', 'maquinas.id', '=', 'dns_servidores.maquina_id')->where('dns_servidores.cliente_id', $c->id)->when($u, fn ($q) => $q->where(fn ($x) => $x->where('maquinas.unidade_id', $u->id)->orWhere('dns_servidores.unidade_id', $u->id)))
                ->where('categoria', '!=', '')->whereBetween('hora', [$de, $ate])->groupBy('categoria')->selectRaw('categoria, sum(total) as total')->orderByDesc('total')->pluck('total', 'categoria'),
            'backups' => app(BackupNuvem::class)->periodo($c, $u?->id, $de, $ate),
            'geral' => $soma->sum('total') ? $soma->sum('ok') / $soma->sum('total') * 100 : null,
            'serv' => $serv->map(function ($m) use ($quedas, $min, $de, $ate, $med) {
                $fora = $quedas->where('maquina_id', $m->id)->sum($min);
                $tot = max(1, $m->created_at->max($de)->diffInMinutes($ate));

                return ['m' => $m, 'pct' => max(0, 100 - $fora / $tot * 100), 'fora' => (int) $fora, 'med' => $med->get($m->id)];
            }),
            'media' => $res->isEmpty() ? null : (int) $res->avg(fn ($i) => $i->aberto_em->diffInMinutes($i->resolvido_em)),
            'noPrazo' => $res->isEmpty() ? null : $res->reject->atrasado()->count() / $res->count() * 100,
            'piores' => $inc->filter(fn ($i) => $i->maquina_id || $i->dispositivo_id)->groupBy(fn ($i) => $i->maquina_id.'/'.$i->dispositivo_id)->map(fn ($g) => [$g[0]->origem()->titulo(), $g->count()])->sortByDesc(1)->take(5),
            'eventos' => $u ? collect() : Evento::where('cliente_id', $c->id)->whereBetween('ocorrido_em', [$de, $ate])->groupBy('tipo')->selectRaw('tipo, sum(quantidade) as total')->pluck('total', 'tipo'),
            'tempo' => IncidenteItem::whereIn('incidente_id', Incidente::where('cliente_id', $c->id)->select('id'))->whereBetween('created_at', [$de, $ate])->groupBy('modalidade')->whereNotNull('modalidade')->selectRaw('modalidade, sum(minutos) as total')->pluck('total', 'modalidade'),
            'contrato' => $contrato,
        ];
    }

    public function pdf(array $dados, string $tela = 'relatorios.pdf'): string
    {
        // Sem acesso à internet nem a arquivos locais durante a montagem.
        $o = new Options(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false, 'defaultFont' => 'DejaVu Sans', 'fontCache' => storage_path('framework/cache'), 'tempDir' => sys_get_temp_dir()]);
        $d = new Dompdf($o);
        $d->loadHtml(view($tela, $dados)->render(), 'UTF-8');
        $d->setPaper('A4');
        $d->render();

        return $d->output();
    }
}

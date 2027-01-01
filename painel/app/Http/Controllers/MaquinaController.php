<?php

namespace App\Http\Controllers;

use App\Models\Acesso;
use App\Models\Auditoria;
use App\Models\Cliente;
use App\Models\Comando;
use App\Models\Evento;
use App\Models\Maquina;
use App\Services\Avaliador;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MaquinaController extends Controller
{
    public function index(Request $r)
    {
        $f = $r->validate(['busca' => 'nullable|string|max:100', 'cliente' => 'nullable|integer', 'situacao' => 'nullable|in:online,offline,desvinculada', 'tipo' => 'nullable|in:estacao,servidor']);
        $limite = now()->subMinutes(config('sj.minutos_offline'));
        $s = $f['situacao'] ?? null;

        return view('maquinas.index', [
            'f' => $f,
            'clientes' => Cliente::orderBy('nome')->get(['id', 'nome']),
            'maquinas' => Maquina::with('cliente', 'unidade')
                ->withCount(['incidentes as abertos' => fn ($q) => $q->whereNull('resolvido_em')])
                ->when($s === 'desvinculada', fn ($q) => $q->whereNotNull('desvinculada_em'), fn ($q) => $q->whereNull('desvinculada_em'))
                ->when($s === 'online', fn ($q) => $q->where('visto_em', '>', $limite))
                ->when($s === 'offline', fn ($q) => $q->where('visto_em', '<=', $limite))
                ->when($f['cliente'] ?? null, fn ($q, $c) => $q->where('cliente_id', $c))
                ->when($f['tipo'] ?? null, fn ($q, $t) => $q->where('tipo', $t))
                ->when($f['busca'] ?? null, fn ($q, $b) => $q->where(fn ($w) => $w->whereLike('nome', "%$b%")->orWhereLike('apelido', "%$b%")))
                ->orderBy('nome')->paginate(40)->withQueryString(),
        ]);
    }

    public function show(Maquina $maquina)
    {
        $maquina->load('cliente', 'unidade');

        return view('maquinas.show', [
            'm' => $maquina,
            'unidades' => $maquina->cliente->unidades()->orderBy('nome')->get(),
            'serie' => $this->serie($maquina),
            'comandos' => Comando::with('autor')->where('maquina_id', $maquina->id)->where('tipo', 'servico_reiniciar')->latest('id')->limit(5)->get(),
            'trocandoSenha' => $maquina->trocandoSenha(),
            'senhaErro' => ($u = Comando::where('maquina_id', $maquina->id)->whereIn('tipo', Comando::SENHA_FIXA)->latest('id')->first())?->estado === 'erro' ? $u->resultado : null,
            'acessos' => Acesso::with('autor')->where('maquina_id', $maquina->id)->latest('id')->limit(10)->get(),
            'quedas' => Evento::where('maquina_id', $maquina->id)->whereIn('tipo', ['desligou', 'tela_azul'])->where('ocorrido_em', '>=', now()->subDays(90))->latest('ocorrido_em')->limit(20)->get(),
            'incidentes' => $maquina->incidentes()->with('responsavel', 'cliente')->latest('aberto_em')->limit(15)->get(),
        ]);
    }

    public function salvar(Request $r, Maquina $maquina)
    {
        $d = $r->validate([
            'nb_regra' => 'nullable|in:pct,minutos', 'nb_valor' => 'nullable|required_with:nb_regra|integer|between:1,240',
            'nb_fonte' => ['nullable', Rule::exists('dispositivos', 'id')->where('cliente_id', $maquina->cliente_id)->where('tipo', 'nobreak')->where('integracao', 'snmp')],
            'apelido' => 'nullable|string|max:120', 'tipo' => 'required|in:estacao,servidor',
            'servicos_vigiados' => 'nullable|string|max:3000', 'pastas_protegidas' => ['nullable', 'string', 'max:5000'], 'vms_vigiadas' => 'nullable|array|max:200', 'vms_vigiadas.*' => 'string|max:200',
            'unidade_id' => ['nullable', Rule::exists('unidades', 'id')->where('cliente_id', $maquina->cliente_id)],
        ]);
        if (($d['nb_regra'] ?? null) === 'pct' && $d['nb_valor'] > 90) {
            return back()->withInput()->withErrors(['nb_valor' => 'Use até 90% de bateria.']);
        }
        // Desligar computador sozinho é decisão de administrador.
        if ($r->user()->can('administrar')) {
            $d['nobreak'] = empty($d['nb_regra']) ? null : [$d['nb_regra'] => (int) $d['nb_valor'], 'dispositivo_id' => isset($d['nb_fonte']) ? (int) $d['nb_fonte'] : null];
        }
        unset($d['nb_regra'], $d['nb_valor'], $d['nb_fonte']);
        $d['pastas_protegidas'] = collect(preg_split('/\R/', (string) ($d['pastas_protegidas'] ?? '')))->map(fn ($s) => rtrim(trim($s), '/\\'))->filter(fn ($s) => preg_match('#^([a-zA-Z]:\\\\[^<>"|?*]+|/[^\0]+)$#', $s))->unique()->take(40)->values()->all();
        $d['nunca_isolar'] = $r->boolean('nunca_isolar');
        $d['vms_vigiadas'] = array_values($d['vms_vigiadas'] ?? []);
        foreach (array_diff($maquina->vms_vigiadas ?? [], $d['vms_vigiadas']) as $fora) {
            app(Avaliador::class)->resolver($maquina, 'm:'.substr(sha1($fora), 0, 10));
        }
        $d['servicos_vigiados'] = collect(preg_split('/\R/', (string) ($d['servicos_vigiados'] ?? '')))->map(fn ($s) => trim($s))->filter()->unique()->take(50)->values()->all();
        foreach (array_diff($maquina->servicos_vigiados ?? [], $d['servicos_vigiados']) as $fora) {
            app(Avaliador::class)->resolver($maquina, 's:'.substr(sha1($fora), 0, 10));
        }
        $maquina->update($d + ['avisar_offline' => $r->boolean('avisar_offline'), 'piloto' => $r->boolean('piloto')]);
        Auditoria::registrar('Máquina alterada', $maquina->cliente->nome.' / '.$maquina->titulo(), ['campos' => array_keys($maquina->getChanges())]);

        return back()->with('ok', 'Máquina salva.');
    }

    public function reiniciarServico(Request $r, Maquina $maquina)
    {
        $s = $r->validate(['servico' => ['required', Rule::in($maquina->servicos_vigiados ?? [])]])['servico'];
        Comando::create(['maquina_id' => $maquina->id, 'user_id' => $r->user()->id, 'tipo' => 'servico_reiniciar', 'parametros' => ['servico' => $s]]);
        Auditoria::registrar('Reiniciar serviço', $maquina->cliente->nome.' / '.$maquina->titulo(), ['servico' => $s]);

        return back()->with('ok', 'Pedido enviado. O resultado aparece em até um minuto.');
    }

    public function desvincular(Maquina $maquina)
    {
        $maquina->update(['token_hash' => null, 'desvinculada_em' => now()]);
        $maquina->incidentes()->whereNull('resolvido_em')->update(['resolvido_em' => now(), 'chave_aberta' => null, 'nota' => 'Máquina desvinculada.']);
        Auditoria::registrar('Máquina desvinculada', $maquina->cliente->nome.' / '.$maquina->titulo());

        return redirect('/maquinas')->with('ok', 'Máquina desvinculada. O app dela não envia mais dados.');
    }

    /** Médias de 10 minutos das últimas 24 h; null onde não houve leitura. */
    private function serie(Maquina $m): array
    {
        $fim = intdiv(now()->timestamp, 600) * 600;
        $ini = $fim - 143 * 600;
        $soma = [];
        foreach ($m->metricas()->where('registrado_em', '>=', now()->setTimestamp($ini))->toBase()->get(['cpu', 'memoria', 'disco', 'rx', 'tx', 'registrado_em']) as $x) {
            $b = intdiv(strtotime($x->registrado_em), 600) * 600;
            $soma[$b] ??= [0, 0, 0, 0, 0, 0, 0];
            $soma[$b][0]++;
            $soma[$b][1] += $x->cpu;
            $soma[$b][2] += $x->memoria;
            $soma[$b][3] += $x->disco;
            if ($x->rx !== null) {
                $soma[$b][4]++;
                $soma[$b][5] += $x->rx / 1e6;
                $soma[$b][6] += $x->tx / 1e6;
            }
        }
        $s = ['hora' => [], 'cpu' => [], 'memoria' => [], 'disco' => [], 'rx' => [], 'tx' => []];
        for ($t = $ini; $t <= $fim; $t += 600) {
            $s['hora'][] = date('H:i', $t);
            foreach (['cpu', 'memoria', 'disco'] as $i => $k) {
                $s[$k][] = isset($soma[$t]) ? round($soma[$t][$i + 1] / $soma[$t][0], 1) : null;
            }
            foreach (['rx' => 5, 'tx' => 6] as $k => $i) {
                $s[$k][] = ! empty($soma[$t][4]) ? round($soma[$t][$i] / $soma[$t][4], 2) : null;
            }
        }

        return $s;
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Analise;
use App\Models\Auditoria;
use App\Models\Cliente;
use App\Models\Evento;
use App\Models\Incidente;
use App\Models\Vizinho;
use App\Services\Avaliador;
use App\Services\Ia;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SegurancaController extends Controller
{
    public function index(Request $r)
    {
        $f = $r->validate(['cliente' => 'nullable|integer', 'tipo' => ['nullable', Rule::in(array_keys(Evento::TIPOS))], 'ip' => 'nullable|string|max:45']);
        $base = fn () => Evento::query()->when($f['cliente'] ?? null, fn ($q, $c) => $q->where('cliente_id', $c));
        $dia = fn () => $base()->where('ocorrido_em', '>=', now()->subDay());

        return view('seguranca', [
            'f' => $f, 'clientes' => Cliente::orderBy('nome')->get(['id', 'nome']),
            'falhas' => (int) $dia()->where('tipo', 'login_falha')->sum('quantidade'), 'ips' => $dia()->where('tipo', 'login_falha')->whereNotNull('ip')->distinct()->count('ip'),
            'ameacas' => $dia()->whereIn('tipo', ['ameaca', 'wazuh', 'log_apagado'])->count(),
            'novos' => Vizinho::where('conhecido', false)->when($f['cliente'] ?? null, fn ($q, $c) => $q->where('cliente_id', $c))->count(),
            'origens' => $dia()->where('tipo', 'login_falha')->whereNotNull('ip')->selectRaw('ip, sum(quantidade) as total, count(distinct cliente_id) as clientes, max(ocorrido_em) as ultimo')->groupBy('ip')->orderByDesc('total')->limit(8)->get(),
            'vizinhos' => Vizinho::with('cliente')->where('conhecido', false)->when($f['cliente'] ?? null, fn ($q, $c) => $q->where('cliente_id', $c))->latest('primeiro_em')->limit(20)->get(),
            'eventos' => $base()->with('cliente', 'maquina', 'dispositivo')->when($f['tipo'] ?? null, fn ($q, $t) => $q->where('tipo', $t))->when($f['ip'] ?? null, fn ($q, $i) => $q->where('ip', $i))->latest('id')->paginate(40)->withQueryString(),
        ]);
    }

    public function conhecer(Request $r, Vizinho $vizinho, Avaliador $a)
    {
        $d = $r->validate(['nome' => 'nullable|string|max:120']);
        $vizinho->update(['conhecido' => true] + array_filter($d));
        $a->resolver($vizinho->cliente, 'viz:'.$vizinho->id);
        Auditoria::registrar('Dispositivo reconhecido', $vizinho->cliente->nome.' / '.$vizinho->mac);

        return back()->with('ok', 'Dispositivo marcado como conhecido.');
    }

    public function ia(Ia $ia)
    {
        return view('ia', ['ligada' => $ia->ligada(), 'analises' => Analise::with('autor')->latest('id')->paginate(10), 'abertos' => Incidente::whereNull('resolvido_em')->count()]);
    }

    public function analisar(Request $r, Ia $ia)
    {
        abort_unless($ia->ligada(), 404);
        try {
            Analise::create(['user_id' => $r->user()->id, 'titulo' => 'Situação em '.now()->format('d/m/Y H:i'), 'texto' => $ia->situacao()]);
        } catch (\Throwable $e) {
            return back()->withErrors(['ia' => mb_substr($e->getMessage(), 0, 250)]);
        }

        return back()->with('ok', 'Análise pronta.');
    }
}

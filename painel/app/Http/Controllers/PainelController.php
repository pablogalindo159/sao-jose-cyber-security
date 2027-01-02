<?php

namespace App\Http\Controllers;

use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\Manutencao;
use App\Models\Unidade;
use App\Services\Escopo;
use App\Services\Notificador;
use App\Services\Panorama;
use App\Services\Resumo;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PainelController extends Controller
{
    public function __invoke(Request $r, Escopo $e, Panorama $p, Resumo $s)
    {
        if ($r->boolean('tv')) {
            return redirect('/painel-tv');
        }
        $per = $r->validate(['periodo' => ['nullable', Rule::in(array_keys(Resumo::PERIODOS))]])['periodo'] ?? '24h';
        $x = [
            'e' => $e, 'p' => $p, 'n' => $s->numeros(), 'periodo' => $per, 'parado' => Notificador::parado(),
            'manutencoes' => Manutencao::valendo()->with('cliente', 'unidade', 'maquina', 'dispositivo')->when($e->cliente, fn ($q, $c) => $q->where('cliente_id', $c->id))->orderBy('ate')->limit(10)->get(),
            'recentes' => $s->recentes(6),
        ];
        if ($e->unidade) {
            $d = $e->em(Dispositivo::query())->orderBy('nome')->get();

            return view('painel.filial', $x + [
                'internet' => $s->internet(), 'ms' => $s->provedor(), 'servidores' => $s->servidores(3), 'rede' => $s->disponibilidade($per),
                'equip' => $p->equipamentos($e)->sortBy(fn ($q) => ['offline' => 0, 'atencao' => 1, 'online' => 2, 'sem dados' => 3][$p->situacao($q)])->values(), 'temRede' => $d->isNotEmpty(),
            ]);
        }
        [$conta, $total] = $s->rosca();
        $x += ['rede' => $s->disponibilidade($per), 'conta' => $conta, 'total' => $total];

        return $e->cliente
            ? view('painel.empresa', $x + ['c' => $s->clientes()->first(), 'internet' => $s->internet()->groupBy(fn ($i) => (int) $i['d']->unidade_id), 'mapa' => $s->mapa()])
            : view('painel.todos', $x + ['clientes' => $s->clientes(), 'backups' => $s->backups()]);
    }

    /** Troca o que aparece em todas as telas desta sessão. */
    public function escolher(Request $r)
    {
        $d = $r->validate(['alvo' => ['required', 'regex:/^(todos|[cu]:\d{1,17})$/'], 'volta' => 'nullable|string|max:500']);
        $id = (int) substr($d['alvo'], 2);
        if ($d['alvo'] === 'todos') {
            $r->session()->forget(Escopo::SESSAO);
        } elseif ($d['alvo'][0] === 'c') {
            $r->session()->put(Escopo::SESSAO, ['cliente' => Cliente::where('ativo', true)->findOrFail($id)->id]);
        } else {
            $u = Unidade::whereHas('cliente', fn ($q) => $q->where('ativo', true))->findOrFail($id);
            $r->session()->put(Escopo::SESSAO, ['cliente' => $u->cliente_id, 'unidade' => $u->id]);
        }
        // Só volta para uma página deste painel.
        $v = $d['volta'] ?? '/';

        return redirect(preg_match('#^/(?![/\\\\])[A-Za-z0-9/_?&=.%+-]*$#', $v) ? $v : '/');
    }
}

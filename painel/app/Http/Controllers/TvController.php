<?php

namespace App\Http\Controllers;

use App\Models\Auditoria;
use App\Models\Cliente;
use App\Models\Tv;
use App\Services\Escopo;
use App\Services\Paises;
use App\Services\Panorama;
use App\Services\Resumo;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Painel de TV. Pelo link da TV ninguém entra no resto do sistema nem muda nada. */
class TvController extends Controller
{
    public function index(Escopo $e)
    {
        return view('tvs', ['tvs' => Tv::with('cliente', 'unidade')->orderBy('nome')->get(), 'clientes' => Cliente::where('ativo', true)->with('unidades')->orderBy('nome')->get(), 'e' => $e]);
    }

    public function criar(Request $r)
    {
        $d = $r->validate(['nome' => 'required|string|max:100', 'mostra' => ['required', 'regex:/^(todos|c:\d{1,17}(:\d{1,17})?)$/']]);
        $c = $u = null;
        if ($d['mostra'] !== 'todos') {
            [, $ci, $ui] = array_pad(explode(':', $d['mostra']), 3, null);
            $c = Cliente::where('ativo', true)->findOrFail((int) $ci);
            $u = $ui ? $c->unidades()->findOrFail((int) $ui) : null;
        }
        $chave = Tv::novaChave();
        $t = Tv::create(['nome' => $d['nome'], 'chave_hash' => Tv::resumo($chave), 'cliente_id' => $c?->id, 'unidade_id' => $u?->id, 'criado_por' => $r->user()->id]);
        Auditoria::registrar('Link de TV criado', $t->nome, ['mostra' => $t->mostra()]);

        return redirect('/tvs')->with('tv_nova', url('/tv/'.$chave));
    }

    public function cancelar(Tv $tv)
    {
        $tv->delete();
        Auditoria::registrar('Link de TV cancelado', $tv->nome);

        return redirect('/tvs')->with('ok', 'Link cancelado. A TV para de mostrar os dados em até 10 segundos.');
    }

    public function ver(Escopo $e, Request $r)
    {
        return $this->pagina($e, '/painel-tv/dados', $r);
    }

    public function verDados(Escopo $e, Request $r)
    {
        return $this->dados($e, $r);
    }

    private function link(string $chave, Request $r): Escopo
    {
        $t = Tv::with('cliente', 'unidade')->where('chave_hash', Tv::resumo($chave))->first();
        abort_unless($t && (! $t->cliente_id || $t->cliente->ativo), 404);
        if (! $t->visto_em || $t->visto_em->lt(now()->subMinute())) {
            $t->forceFill(['visto_em' => now(), 'visto_ip' => $r->ip()])->save();
        }

        return new Escopo($t->cliente, $t->unidade);
    }

    public function publica(string $chave, Request $r)
    {
        return $this->pagina($this->link($chave, $r), "/tv/$chave/dados", $r);
    }

    public function publicaDados(string $chave, Request $r)
    {
        return $this->dados($this->link($chave, $r), $r);
    }

    private function pagina(Escopo $e, string $url, Request $r)
    {
        return $this->fechado(response()->view('tv.pagina', ['url' => $url, 'x' => $this->montar($e, $r)]));
    }

    private function dados(Escopo $e, Request $r)
    {
        $x = $this->montar($e, $r);

        return $this->fechado(response()->json(['html' => view('tv.telas', $x)->render(), 'criticos' => $x['criticos'], 'versao' => config('sj.versao')]));
    }

    private function fechado($resp)
    {
        return $resp->withHeaders(['Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer']);
    }

    private function montar(Escopo $e, Request $r): array
    {
        $vez = max(0, min(100000, (int) $r->query('vez')));
        $s = new Resumo($e, $p = new Panorama);
        [$conta, $total] = $s->rosca();
        $net = $s->internet();
        $serv = $s->servidores(12);

        return [
            'e' => $e, 'p' => $p, 'n' => $s->numeros(), 'conta' => $conta, 'total' => $total, 'rede' => $s->disponibilidade(),
            'internet' => $net->isEmpty() ? null : $net[$vez % $net->count()], 'mapa' => $s->mapa($vez), 'clientes' => $s->clientes()->count(),
            'equip' => $e->unidade ? $p->equipamentos($e)->sortBy(fn ($q) => ['offline' => 0, 'atencao' => 1, 'online' => 2, 'sem dados' => 3][$p->situacao($q)])->take(8)->values() : null,
            'abertos' => $s->recentes(5, true), 'criticos' => $s->abertos()->where('severidade', 'critica')->pluck('id')->values()->all(),
            'seg' => $s->seguranca(app(Paises::class)), 'servidor' => $serv->isEmpty() ? null : $serv[$vez % $serv->count()],
        ];
    }
}

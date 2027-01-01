<?php

namespace App\Http\Controllers;

use App\Models\Auditoria;
use App\Models\Cliente;
use App\Models\Dominio;
use App\Models\Endereco;
use App\Models\Maquina;
use App\Services\Externo;
use App\Services\Sonda;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ExternoController extends Controller
{
    private const HOST = 'regex:/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/';

    public function index(Request $r)
    {
        $c = $r->validate(['cliente' => 'nullable|integer'])['cliente'] ?? null;
        $f = fn ($q) => $q->when($c, fn ($x) => $x->where('cliente_id', $c));

        return view('externo', [
            'cliente' => $c ? Cliente::find($c) : null,
            'clientes' => Cliente::where('ativo', true)->orderBy('nome')->get(['id', 'nome', 'autorizado_em']),
            'enderecos' => $f(Endereco::with('cliente', 'maquina'))->orderBy('nome')->get(),
            'dominios' => $f(Dominio::with('cliente'))->orderBy('dominio')->get(),
            'maquinas' => $c ? Maquina::emUso()->where('cliente_id', $c)->orderByDesc('tipo')->orderBy('nome')->get() : collect(),
        ]);
    }

    /** Aceita o endereço colado do navegador. */
    private function limpar(?string $s): string
    {
        return rtrim(preg_replace('#^https?://|[/?\#:].*$#i', '', mb_strtolower(trim((string) $s))), '.');
    }

    public function endereco(Request $r, Externo $x, Sonda $s)
    {
        $r->merge(['endereco' => $this->limpar($r->input('endereco')) ?: null]);
        $d = $r->validate([
            'cliente_id' => ['required', Rule::exists('clientes', 'id')->where('ativo', true)->whereNotNull('autorizado_em')],
            'nome' => 'required|string|max:100',
            'maquina_id' => ['nullable', Rule::exists('maquinas', 'id')->where('cliente_id', $r->input('cliente_id'))->whereNull('desvinculada_em')],
            'endereco' => ['nullable', 'required_without:maquina_id', 'string', 'max:190'],
        ], ['cliente_id.exists' => 'Registre a data de autorização do cliente antes.', 'endereco.required_without' => 'Informe o IP ou escolha um computador.']);
        if (! empty($d['maquina_id'])) {
            $d['endereco'] = null;
        } elseif (! $s->ip($d['endereco'])) {
            return back()->withInput()->withErrors(['endereco' => 'Este endereço não existe ou não é público.']);
        }
        $e = Endereco::create($d);
        $x->portas($e);
        Auditoria::registrar('Teste de portas por fora ligado', $e->cliente->nome.' / '.$e->nome, ['endereco' => $e->endereco ?? $e->maquina?->titulo()]);

        return redirect('/externo?cliente='.$e->cliente_id)->with('ok', 'Endereço testado.');
    }

    public function testar(Endereco $endereco, Externo $x)
    {
        abort_unless(Externo::ativos(Endereco::whereKey($endereco->id))->exists(), 403);
        $x->portas($endereco);

        return back()->with($endereco->erro ? 'aviso' : 'ok', $endereco->erro ?? 'Teste feito.');
    }

    public function porta(Request $r, Endereco $endereco, Externo $x)
    {
        $d = $r->validate(['porta' => ['required', 'integer', Rule::in(array_keys(config('externo.portas')))], 'certa' => 'required|boolean']);
        $ok = $endereco->portas_ok ?? [];
        $endereco->update(['portas_ok' => array_values($d['certa'] ? array_unique([...$ok, (int) $d['porta']]) : array_diff($ok, [(int) $d['porta']]))]);
        $x->avisarPortas($endereco);
        Auditoria::registrar($d['certa'] ? 'Porta aberta aceita' : 'Porta aberta volta a avisar', $endereco->cliente->nome.' / '.$endereco->nome, ['porta' => $d['porta']]);

        return back()->with('ok', 'Salvo.');
    }

    public function removerEndereco(Endereco $endereco, Externo $x)
    {
        $x->esquecer($endereco);
        Auditoria::registrar('Teste de portas por fora desligado', $endereco->cliente->nome.' / '.$endereco->nome);
        $endereco->delete();

        return back()->with('ok', 'Removido.');
    }

    public function dominio(Request $r, Externo $x, Sonda $s, ?Dominio $dominio = null)
    {
        $dominio ??= new Dominio;
        $r->merge(['dominio' => preg_replace('/^www\./', '', $this->limpar($r->input('dominio'))), 'site' => $this->limpar($r->input('site')) ?: null]);
        $cid = $dominio->cliente_id ?? $r->validate(['cliente_id' => ['required', Rule::exists('clientes', 'id')->where('ativo', true)->whereNotNull('autorizado_em')]], ['cliente_id.exists' => 'Registre a data de autorização do cliente antes.'])['cliente_id'];
        $d = $r->validate([
            'dominio' => ['required', 'max:190', self::HOST, Rule::unique('dominios')->where('cliente_id', $cid)->ignore($dominio->id)],
            'site' => ['nullable', 'max:190', self::HOST], 'seletor' => ['nullable', 'regex:/^[a-z0-9._-]{1,63}$/i'],
        ], ['dominio.regex' => 'Escreva o domínio assim: empresa.com.br', 'site.regex' => 'Escreva o site assim: www.empresa.com.br', 'dominio.unique' => 'Este domínio já está cadastrado.']);
        $novo = ! $dominio->exists;
        if (! $novo) {
            $x->esquecer($dominio);
        }
        $dominio->fill($d + ['cliente_id' => $cid, 'email' => $r->boolean('email'), 'falhas' => 0, 'dados' => null, 'site_em' => null])->save();
        if ($dominio->site) {
            $x->avisarSite($dominio, $s->site($dominio->site));
        }
        $x->dominio($dominio);
        Auditoria::registrar($novo ? 'Domínio cadastrado' : 'Domínio alterado', $dominio->cliente->nome.' / '.$dominio->dominio);

        return redirect('/externo?cliente='.$cid)->with('ok', 'Domínio conferido.');
    }

    public function removerDominio(Dominio $dominio, Externo $x)
    {
        $x->esquecer($dominio);
        Auditoria::registrar('Domínio removido', $dominio->cliente->nome.' / '.$dominio->dominio);
        $dominio->delete();

        return back()->with('ok', 'Removido.');
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Auditoria;
use App\Models\Cliente;
use App\Models\Contrato;
use App\Models\Mensalidade;
use App\Models\Plano;
use App\Services\Escopo;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ContratoController extends Controller
{
    public function index(Escopo $e)
    {
        $c = $e->em(Contrato::with('cliente', 'plano'))->orderByDesc('ativo')->orderBy('id')->get();

        return view('contratos.index', [
            'contratos' => $c, 'usos' => $c->where('ativo', true)->mapWithKeys(fn ($x) => [$x->id => $x->uso(now())]),
            'planos' => Plano::orderByDesc('ativo')->orderBy('nome')->get(),
            'mensalidades' => Mensalidade::with('contrato.cliente')->whereNull('paga_em')->when($e->cliente, fn ($q, $x) => $q->whereRelation('contrato', 'cliente_id', $x->id))->orderBy('vence_em')->limit(100)->get(),
        ]);
    }

    private function regras(): array
    {
        return ['valor' => 'required|numeric|between:0,9999999', 'horas_remoto' => 'required|integer|between:0,10000', 'visitas' => 'required|integer|between:0,1000', 'servicos' => 'nullable|string|max:3000'];
    }

    public function plano(Request $r, ?Plano $plano = null)
    {
        $plano ??= new Plano;
        $novo = ! $plano->exists;
        $plano->fill($r->validate(['nome' => 'required|string|max:120'] + $this->regras()) + ['ativo' => $novo || $r->boolean('ativo')])->save();
        Auditoria::registrar('Plano salvo', $plano->nome);

        return redirect('/contratos')->with('ok', 'Plano salvo. Contratos já feitos não mudam.');
    }

    public function form(Request $r, ?Contrato $contrato = null)
    {
        return view('contratos.form', [
            'c' => $contrato ?? new Contrato(['cliente_id' => (int) $r->query('cliente'), 'dia_vencimento' => 10, 'inicio' => now(), 'ativo' => true, 'valor' => 0]),
            'clientes' => Cliente::where('ativo', true)->orderBy('nome')->get(['id', 'nome']), 'planos' => Plano::where('ativo', true)->orderBy('nome')->get(),
        ]);
    }

    public function salvar(Request $r, ?Contrato $contrato = null)
    {
        $contrato ??= new Contrato;
        $novo = ! $contrato->exists;
        $d = $r->validate([
            'plano_id' => ['nullable', Rule::exists('planos', 'id')], 'inicio' => 'required|date', 'fim' => 'nullable|date|after:inicio', 'dia_vencimento' => 'required|integer|between:1,28', 'proximo_reajuste' => 'nullable|date',
        ] + $this->regras() + ($novo ? ['cliente_id' => ['required', Rule::exists('clientes', 'id')->where('ativo', true)]] : []));
        $contrato->fill($d + ['gerar_mensalidade' => $r->boolean('gerar_mensalidade'), 'ativo' => $novo || $r->boolean('ativo')])->save();
        Auditoria::registrar($novo ? 'Contrato criado' : 'Contrato alterado', $contrato->cliente->nome, ['campos' => array_keys($contrato->getChanges())]);

        return redirect('/contratos')->with('ok', 'Contrato salvo.');
    }

    public function reajustar(Request $r, Contrato $contrato)
    {
        $p = (float) $r->validate(['percentual' => 'required|numeric|between:-50,100'])['percentual'];
        $de = $contrato->valor;
        $contrato->update(['valor' => round($de * (1 + $p / 100), 2), 'proximo_reajuste' => ($contrato->proximo_reajuste ?? now())->copy()->addYear()]);
        Auditoria::registrar('Contrato reajustado', $contrato->cliente->nome, ['percentual' => $p, 'de' => $de, 'para' => $contrato->valor]);

        return back()->with('ok', 'Valor reajustado para R$ '.number_format($contrato->valor, 2, ',', '.').'.');
    }

    public function pagar(Mensalidade $mensalidade)
    {
        $mensalidade->update(['paga_em' => now()]);
        Auditoria::registrar('Mensalidade marcada como paga', $mensalidade->contrato->cliente->nome.' / '.$mensalidade->referencia);

        return back()->with('ok', 'Mensalidade marcada como paga.');
    }
}

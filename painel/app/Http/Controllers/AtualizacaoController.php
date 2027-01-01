<?php

namespace App\Http\Controllers;

use App\Models\AtualizacaoWindows;
use App\Models\Auditoria;
use App\Models\Cliente;
use App\Models\Maquina;
use App\Services\WinUpdate;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AtualizacaoController extends Controller
{
    public function index(Request $r)
    {
        $c = (int) $r->query('cliente');
        $ms = Maquina::emUso()->where('sistema', 'windows')->when($c, fn ($q) => $q->where('cliente_id', $c))->with('cliente', 'unidade')->orderBy('cliente_id')->orderByDesc('tipo')->orderBy('nome')->get()
            ->sortByDesc(fn ($m) => $m->inventario['atualizacoes']['seguranca'] ?? 0)->groupBy('cliente.nome')->sortKeys();

        return view('atualizacoes', [
            'maquinas' => $ms, 'cliente' => $c, 'clientes' => Cliente::where('ativo', true)->orderBy('nome')->get(['id', 'nome']), 'marcada' => (int) $r->query('maquina'),
            'vivas' => AtualizacaoWindows::vivas()->with('maquina.cliente', 'autor')->when($c, fn ($q) => $q->whereRelation('maquina', 'cliente_id', $c))->orderBy('quando')->get(),
            'feitas' => AtualizacaoWindows::whereNotIn('estado', AtualizacaoWindows::VIVAS)->with('maquina.cliente', 'autor')->when($c, fn ($q) => $q->whereRelation('maquina', 'cliente_id', $c))->latest('updated_at')->paginate(20)->withQueryString(),
        ]);
    }

    public function criar(Request $r)
    {
        $d = $r->validate([
            'maquinas' => 'required|array|max:500', 'maquinas.*' => 'integer', 'que' => ['required', Rule::in(array_keys(AtualizacaoWindows::QUE))],
            'hora' => 'required|in:agora,marcada', 'quando' => 'required_if:hora,marcada|nullable|date|after:now|before:+60 days',
        ], ['maquinas.required' => 'Marque pelo menos um computador.', 'quando.after' => 'Escolha um horário no futuro.']);
        $q = $d['hora'] === 'agora' ? now() : Carbon::parse($d['quando']);
        $ms = Maquina::emUso()->where('sistema', 'windows')->whereIn('id', $d['maquinas'])->with('cliente')->get();
        if ($ms->isEmpty()) {
            throw ValidationException::withMessages(['maquinas' => 'Marque pelo menos um computador.']);
        }
        $pulou = [];
        DB::transaction(function () use ($ms, $q, $d, $r, &$pulou) {
            foreach ($ms as $m) {
                if (AtualizacaoWindows::where('maquina_id', $m->id)->whereIn('estado', ['rodando', 'reiniciando'])->exists()) {
                    $pulou[] = $m->titulo();

                    continue;
                }
                // Um agendamento por computador: o novo substitui o anterior.
                AtualizacaoWindows::where('maquina_id', $m->id)->where('estado', 'agendada')->update(['estado' => 'cancelada', 'semanal' => false]);
                AtualizacaoWindows::create(['maquina_id' => $m->id, 'user_id' => $r->user()->id, 'que' => $d['que'], 'reiniciar' => $r->boolean('reiniciar'), 'semanal' => $d['hora'] === 'marcada' && $r->boolean('semanal'), 'quando' => $q, 'limite' => $q->copy()->addHours(AtualizacaoWindows::HORAS)]);
                Auditoria::registrar('Atualização do Windows agendada', $m->cliente->nome.' / '.$m->titulo(), ['quando' => $q->format('d/m/Y H:i'), 'que' => AtualizacaoWindows::QUE[$d['que']], 'reiniciar' => $r->boolean('reiniciar') ? 'sim' : 'não', 'semanal' => $r->boolean('semanal') ? 'sim' : 'não']);
            }
        });
        $n = $ms->count() - count($pulou);

        return redirect('/atualizacoes'.($r->query('cliente') ? '?cliente='.(int) $r->query('cliente') : ''))->with('ok', "$n computador(es) ".($d['hora'] === 'agora' ? 'começam em até dois minutos, se estiverem ligados.' : 'agendado(s) para '.$q->format('d/m H:i').'.').($pulou ? ' Já em andamento: '.implode(', ', $pulou).'.' : ''));
    }

    public function cancelar(AtualizacaoWindows $atualizacao, WinUpdate $w)
    {
        abort_unless(in_array($atualizacao->estado, AtualizacaoWindows::VIVAS, true), 422);
        $ok = $w->cancelar($atualizacao);
        Auditoria::registrar('Atualização do Windows cancelada', $atualizacao->maquina->cliente->nome.' / '.$atualizacao->maquina->titulo());

        return back()->with('ok', $ok ? 'Cancelada. Se já estava na contagem para reiniciar, ela para em até um minuto.' : 'A instalação já começou e vai até o fim, para não estragar o Windows. O computador não vai reiniciar.');
    }
}

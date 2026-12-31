<?php

namespace App\Http\Controllers;

use App\Models\Acesso;
use App\Models\Auditoria;
use App\Models\Comando;
use App\Models\Incidente;
use App\Models\Maquina;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AcessoRemotoController extends Controller
{
    public function iniciar(Request $r, Maquina $maquina)
    {
        if (! $maquina->rustdesk_id || ! $maquina->online()) {
            return back()->withErrors(['acesso' => 'A máquina precisa estar online e com o acesso remoto instalado.']);
        }
        $a = DB::transaction(function () use ($r, $maquina) {
            Maquina::whereKey($maquina->id)->lockForUpdate()->first();
            if ($x = Acesso::where('maquina_id', $maquina->id)->whereNull('fim')->first()) {
                return $x;
            }
            // 24 caracteres aleatórios, válidos só para esta sessão.
            $c = Comando::create(['maquina_id' => $maquina->id, 'user_id' => $r->user()->id, 'tipo' => 'rustdesk_senha', 'parametros' => ['senha' => Str::random(24)]]);

            return Acesso::create(['maquina_id' => $maquina->id, 'user_id' => $r->user()->id, 'comando_id' => $c->id, 'inicio' => now()]);
        });
        if ($a->user_id !== $r->user()->id) {
            return back()->withErrors(['acesso' => 'Já há um acesso aberto por '.($a->autor?->name ?? 'outra pessoa').'.']);
        }
        Auditoria::registrar('Acesso remoto iniciado', $maquina->cliente->nome.' / '.$maquina->titulo());

        return redirect("/acessos/{$a->id}");
    }

    public function show(Request $r, Acesso $acesso)
    {
        abort_unless($acesso->user_id === $r->user()->id, 403);

        return view('acesso_remoto', [
            'a' => $acesso->load('maquina.cliente', 'comando'),
            'incidentes' => Incidente::where('cliente_id', $acesso->maquina->cliente_id)->whereNull('resolvido_em')->latest('id')->limit(50)->get(['id', 'titulo']),
        ]);
    }

    public function encerrar(Request $r, Acesso $acesso)
    {
        abort_unless(! $acesso->fim && ($acesso->user_id === $r->user()->id || $r->user()->can('administrar')), 403);
        $d = $r->validate(['minutos' => 'required|integer|between:0,1440', 'texto' => 'nullable|string|max:2000', 'incidente_id' => ['nullable', Rule::exists('incidentes', 'id')->where('cliente_id', $acesso->maquina->cliente_id)]]);
        $acesso->encerrar((int) $d['minutos']);
        if (! empty($d['incidente_id'])) {
            Incidente::find($d['incidente_id'])->itens()->create(['user_id' => $r->user()->id, 'texto' => ($d['texto'] ?? '') ?: 'Acesso remoto em '.$acesso->maquina->titulo(), 'minutos' => $d['minutos'], 'modalidade' => 'remoto']);
        }
        Auditoria::registrar('Acesso remoto encerrado', $acesso->maquina->cliente->nome.' / '.$acesso->maquina->titulo(), ['minutos' => $d['minutos']]);

        return redirect($acesso->maquina->link())->with('ok', 'Acesso encerrado e senha trocada.'.(empty($d['incidente_id']) ? ' O tempo não foi lançado em nenhum chamado.' : ''));
    }
}

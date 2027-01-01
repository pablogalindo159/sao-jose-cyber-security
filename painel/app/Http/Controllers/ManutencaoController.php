<?php

namespace App\Http\Controllers;

use App\Models\Auditoria;
use App\Models\Cliente;
use App\Models\Manutencao;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ManutencaoController extends Controller
{
    public function criar(Request $r, Cliente $cliente)
    {
        $do = fn ($t) => Rule::exists($t, 'id')->where('cliente_id', $cliente->id);
        $d = $r->validate(['horas' => ['required', 'integer', Rule::in(array_keys(Manutencao::HORAS))], 'motivo' => 'nullable|string|max:150',
            'unidade_id' => ['nullable', $do('unidades')], 'maquina_id' => ['nullable', $do('maquinas')], 'dispositivo_id' => ['nullable', $do('dispositivos')]]);
        $m = $cliente->hasMany(Manutencao::class)->create(['ate' => now()->addHours((int) $d['horas']), 'user_id' => $r->user()->id] + collect($d)->except('horas')->all());
        Auditoria::registrar('Manutenção iniciada', $m->alvo(), ['ate' => $m->ate->format('d/m/Y H:i'), 'motivo' => $m->motivo]);

        return back()->with('ok', 'Alertas silenciados até '.$m->ate->format('d/m H:i').'. Alertas de segurança continuam chegando.');
    }

    public function encerrar(Manutencao $manutencao)
    {
        $manutencao->update(['ate' => now()]);
        Auditoria::registrar('Manutenção encerrada', $manutencao->alvo());

        return back()->with('ok', 'Alertas ligados de novo. O que ainda estiver com problema avisa em alguns minutos.');
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Ajuste;
use App\Models\Auditoria;
use App\Models\Backup;
use App\Models\Cliente;
use App\Models\Maquina;
use App\Services\BackupNuvem;
use Illuminate\Http\Request;

class BackupController extends Controller
{
    public function index(Request $r, BackupNuvem $n)
    {
        $c = $r->validate(['cliente' => 'nullable|integer'])['cliente'] ?? null;
        $l = Backup::with('cliente', 'maquina')->whereNull('sumiu_em')->when($c, fn ($q) => $q->where('cliente_id', $c))->orderBy('empresa')->orderBy('nome')->get();
        $ordem = ['critica' => 0, 'media' => 1, 'online' => 2];

        return view('backup', [
            'ligado' => BackupNuvem::ligado(), 'estado' => Ajuste::ler('idr_estado'), 'em' => Ajuste::ler('idr_em'), 'cliente' => $c ? Cliente::find($c) : null,
            'lista' => $l->reject(fn ($b) => $b->ignorar || $b->situacao === 'archived')->sortBy(fn ($b) => $ordem[$b->selo()[0]] ?? 1)->values(),
            'fora' => $l->filter(fn ($b) => $b->ignorar || $b->situacao === 'archived')->values(),
            'sem' => $n->descobertos()->when($c, fn ($x) => $x->where('cliente_id', $c)),
            'clientes' => Cliente::where('ativo', true)->orderBy('nome')->get(['id', 'nome']),
            'maquinas' => Maquina::emUso()->orderBy('nome')->get(['id', 'cliente_id', 'nome', 'apelido'])->groupBy('cliente_id'),
        ]);
    }

    /** m:ID = computador; c:ID = só o cliente; ignorar; auto = volta a ligar pelo nome. */
    public function vincular(Request $r, Backup $backup, BackupNuvem $n)
    {
        $d = $r->validate(['destino' => ['required', 'regex:/^(auto|ignorar|[mc]:\d{1,18})$/']])['destino'];
        $id = (int) substr($d, 2);
        $m = str_starts_with($d, 'm:') ? Maquina::emUso()->findOrFail($id) : null;
        $c = $m?->cliente_id ?? (str_starts_with($d, 'c:') ? Cliente::findOrFail($id)->id : null);
        $backup->update($d === 'ignorar' ? ['ignorar' => true] : ['ignorar' => false, 'manual' => $d !== 'auto', 'maquina_id' => $m?->id, 'cliente_id' => $c]);
        $n->vincular();
        $n->avaliar();
        Auditoria::registrar('Backup vinculado', $backup->nome, ['para' => $m?->titulo() ?? ($c ? Cliente::find($c)->nome : $d)]);

        return back()->with('ok', 'Vínculo salvo.');
    }

    public function dispensar(Maquina $maquina, BackupNuvem $n)
    {
        $maquina->update(['sem_backup' => ! $maquina->sem_backup]);
        $n->avaliar();
        Auditoria::registrar($maquina->sem_backup ? 'Servidor marcado como sem necessidade de backup' : 'Servidor volta a exigir backup', $maquina->cliente->nome.' / '.$maquina->titulo());

        return back()->with('ok', 'Salvo.');
    }
}

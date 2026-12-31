<?php

namespace App\Http\Controllers;

use App\Models\Ajuste;
use App\Models\Auditoria;
use App\Models\Cliente;
use App\Models\Incidente;
use App\Models\IncidenteItem;
use App\Models\User;
use App\Services\Ia;
use App\Services\Notificador;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class IncidenteController extends Controller
{
    public function index(Request $r)
    {
        $f = $r->validate(['ver' => 'nullable|in:abertos,todos', 'cliente' => 'nullable|integer', 'severidade' => ['nullable', Rule::in(array_keys(Incidente::SEVERIDADES))], 'categoria' => 'nullable|in:monitoramento,seguranca,chamado']);
        $ver = ($f['ver'] ?? '') === 'todos' ? 'todos' : 'abertos';

        return view('incidentes', ['ver' => $ver, 'f' => $f, 'clientes' => Cliente::orderBy('nome')->get(['id', 'nome']), 'incidentes' => Incidente::with('cliente', 'maquina.cliente', 'maquina.unidade', 'dispositivo.cliente', 'dispositivo.unidade', 'responsavel')
            ->when($ver === 'abertos', fn ($q) => $q->whereNull('resolvido_em')->orderByRaw(Incidente::ORDEM))
            ->when($f['cliente'] ?? null, fn ($q, $c) => $q->where('cliente_id', $c))
            ->when($f['severidade'] ?? null, fn ($q, $s) => $q->where('severidade', $s))
            ->when($f['categoria'] ?? null, fn ($q, $s) => $q->where('categoria', $s))
            ->latest('aberto_em')->paginate(30)->withQueryString()]);
    }

    public function show(Incidente $incidente, Ia $ia)
    {
        return view('incidente', [
            'i' => $incidente->load('cliente', 'maquina', 'dispositivo', 'responsavel'), 'itens' => $incidente->itens()->with('autor')->orderBy('id')->get(),
            'tecnicos' => User::where('ativo', true)->where('papel', '!=', 'visualizador')->orderBy('name')->get(), 'ia' => $ia->ligada(),
        ]);
    }

    public function novo(Request $r)
    {
        return view('chamado', ['clientes' => Cliente::where('ativo', true)->orderBy('nome')->get(['id', 'nome']), 'cliente' => (int) $r->query('cliente')]);
    }

    public function criar(Request $r, Notificador $n)
    {
        $d = $r->validate([
            'cliente_id' => ['required', Rule::exists('clientes', 'id')->where('ativo', true)], 'titulo' => 'required|string|max:200',
            'descricao' => 'nullable|string|max:5000', 'severidade' => ['required', Rule::in(array_keys(Incidente::SEVERIDADES))],
        ]);
        $i = Incidente::create($d + ['tipo' => 'chamado', 'categoria' => 'chamado', 'aberto_em' => now(), 'prazo_em' => now()->addHours((int) Ajuste::ler('sla_'.$d['severidade']))]);
        $n->abertura($i);
        Auditoria::registrar('Chamado aberto', "#{$i->id} {$i->titulo}");

        return redirect("/incidentes/{$i->id}")->with('ok', 'Chamado aberto.');
    }

    public function assumir(Request $r, Incidente $incidente)
    {
        $ok = Incidente::whereKey($incidente->id)->whereNull('assumido_em')->whereNull('resolvido_em')
            ->update(['assumido_em' => now(), 'assumido_por' => $r->user()->id]);
        if (! $ok) {
            return back()->withErrors(['incidente' => 'Este incidente já foi assumido ou resolvido.']);
        }
        Auditoria::registrar('Incidente assumido', "#{$incidente->id} {$incidente->titulo}");

        return back()->with('ok', 'Incidente assumido.');
    }

    public function alterar(Request $r, Incidente $incidente)
    {
        $d = $r->validate([
            'severidade' => ['required', Rule::in(array_keys(Incidente::SEVERIDADES))],
            'assumido_por' => ['nullable', Rule::exists('users', 'id')->where('ativo', true)->whereNot('papel', 'visualizador')],
        ]);
        if ($d['severidade'] !== $incidente->severidade) {
            $d['prazo_em'] = $incidente->aberto_em->copy()->addHours((int) Ajuste::ler('sla_'.$d['severidade']));
        }
        $incidente->update($d + ['assumido_em' => $d['assumido_por'] ? ($incidente->assumido_em ?? now()) : null]);
        Auditoria::registrar('Incidente alterado', "#{$incidente->id} {$incidente->titulo}", ['campos' => array_keys($incidente->getChanges())]);

        return back()->with('ok', 'Incidente atualizado.');
    }

    public function item(Request $r, Incidente $incidente)
    {
        $d = $r->validate([
            'texto' => 'required_without:arquivo|nullable|string|max:5000', 'minutos' => 'nullable|integer|between:0,1440',
            'modalidade' => 'nullable|required_with:minutos|in:remoto,externo', 'arquivo' => 'nullable|file|max:10240|mimes:jpg,jpeg,png,webp,pdf,txt,log,csv,docx,xlsx,zip',
        ]);
        $a = $r->file('arquivo');
        $incidente->itens()->create([
            'user_id' => $r->user()->id, 'texto' => $d['texto'] ?? null, 'minutos' => $d['minutos'] ?? 0, 'modalidade' => empty($d['minutos']) ? null : $d['modalidade'],
            'arquivo' => $a?->store('anexos', 'local'), 'arquivo_nome' => $a ? mb_substr($a->getClientOriginalName(), 0, 200) : null,
        ]);

        return back()->with('ok', 'Registro adicionado.');
    }

    public function anexo(IncidenteItem $item)
    {
        abort_unless($item->arquivo && Storage::disk('local')->exists($item->arquivo), 404);

        return Storage::disk('local')->download($item->arquivo, $item->arquivo_nome);
    }

    public function analisar(Request $r, Incidente $incidente, Ia $ia)
    {
        abort_unless($ia->ligada(), 404);
        try {
            $t = $ia->incidente($incidente);
        } catch (\Throwable $e) {
            return back()->withErrors(['ia' => mb_substr($e->getMessage(), 0, 250)]);
        }
        $incidente->itens()->create(['user_id' => $r->user()->id, 'tipo' => 'ia', 'texto' => $t]);
        Auditoria::registrar('Análise por IA', "#{$incidente->id} {$incidente->titulo}");

        return back()->with('ok', 'Análise pronta.');
    }

    public function resolver(Request $r, Incidente $incidente, Notificador $n)
    {
        $d = $r->validate(['nota' => 'required|string|max:1000']);
        $ok = Incidente::whereKey($incidente->id)->whereNull('resolvido_em')->update([
            'resolvido_em' => now(), 'chave_aberta' => null, 'nota' => $d['nota'],
            'assumido_em' => $incidente->assumido_em ?? now(), 'assumido_por' => $incidente->assumido_por ?? $r->user()->id,
        ]);
        if (! $ok) {
            return back()->withErrors(['incidente' => 'Este incidente já estava resolvido.']);
        }
        $n->resolucao($incidente->fresh());
        Auditoria::registrar('Incidente resolvido', "#{$incidente->id} {$incidente->titulo}");

        return back()->with('ok', 'Incidente resolvido. Se o problema continuar, ele abre de novo sozinho.');
    }
}

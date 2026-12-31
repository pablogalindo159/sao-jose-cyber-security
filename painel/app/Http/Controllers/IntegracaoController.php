<?php

namespace App\Http\Controllers;

use App\Models\Ajuste;
use App\Models\Auditoria;
use App\Models\Cliente;
use App\Models\Contrato;
use App\Models\Incidente;
use App\Services\Notificador;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** API usada pelo infosjp-novo. Os clientes são ligados pelo código deles lá. */
class IntegracaoController extends Controller
{
    private function cliente(string $codigo): Cliente
    {
        return Cliente::where('codigo_externo', $codigo)->firstOrFail();
    }

    public function salvarCliente(Request $r, string $codigo)
    {
        abort_if(strlen($codigo) > 50, 422);
        $d = $r->validate(['nome' => 'required|string|max:150', 'documento' => 'nullable|string|max:20', 'telefone' => 'nullable|string|max:30', 'email' => 'nullable|email|max:150']);
        $c = Cliente::firstOrNew(['codigo_externo' => $codigo], ['ativo' => true]);
        // Autorização de monitoramento e bloqueio continuam sendo decididos só no painel.
        $c->fill($d)->save();
        if ($c->wasRecentlyCreated) {
            Auditoria::registrar('Cliente criado', $c->nome, ['codigo' => $codigo], 'infosjp-novo');
        }

        return response()->json(['id' => $c->id, 'codigo' => $codigo, 'criado' => $c->wasRecentlyCreated], $c->wasRecentlyCreated ? 201 : 200);
    }

    public function uso(Request $r, string $codigo)
    {
        $mes = Carbon::createFromFormat('Y-m-d', $r->validate(['mes' => 'required|date_format:Y-m'])['mes'].'-01');
        $k = Contrato::where('cliente_id', $this->cliente($codigo)->id)->where('ativo', true)->first();
        $u = ($k ?? new Contrato(['cliente_id' => $this->cliente($codigo)->id, 'horas_remoto' => 0, 'visitas' => 0]))->uso($mes);

        return response()->json(['codigo' => $codigo, 'mes' => $mes->format('Y-m'), 'tem_contrato' => (bool) $k, 'franquia_minutos' => ($k?->horas_remoto ?? 0) * 60, 'franquia_visitas' => $k?->visitas ?? 0, 'usado_minutos' => $u['remoto'], 'usado_visitas' => $u['visitas'], 'excedente_minutos' => $u['excede_min'], 'excedente_visitas' => $u['excede_visitas']]);
    }

    public function incidentes(Request $r)
    {
        $f = $r->validate(['desde' => 'nullable|date', 'codigo' => 'nullable|string|max:50', 'situacao' => 'nullable|in:aberto,resolvido']);

        return response()->json(Incidente::with('cliente', 'maquina', 'dispositivo')->whereHas('cliente', fn ($q) => $q->whereNotNull('codigo_externo')->when($f['codigo'] ?? null, fn ($w, $c) => $w->where('codigo_externo', $c)))
            ->when($f['desde'] ?? null, fn ($q, $d) => $q->where('updated_at', '>=', Carbon::parse($d)->setTimezone(config('app.timezone'))))
            ->when($f['situacao'] ?? null, fn ($q, $s) => $s === 'aberto' ? $q->whereNull('resolvido_em') : $q->whereNotNull('resolvido_em'))
            ->orderBy('id')->paginate(100)->through(fn ($i) => Notificador::resumo($i)));
    }

    public function abrir(Request $r, Notificador $n)
    {
        $d = $r->validate(['cliente_codigo' => 'required|string|max:50', 'titulo' => 'required|string|max:200', 'descricao' => 'nullable|string|max:5000', 'severidade' => ['nullable', Rule::in(array_keys(Incidente::SEVERIDADES))], 'os' => 'nullable|string|max:50']);
        $c = $this->cliente($d['cliente_codigo']);
        // Repetir o envio da mesma OS não cria outro chamado.
        if (! empty($d['os']) && $x = Incidente::where('cliente_id', $c->id)->where('os_externa', $d['os'])->first()) {
            return response()->json(Notificador::resumo($x));
        }
        $s = $d['severidade'] ?? 'media';
        $i = Incidente::create(['cliente_id' => $c->id, 'tipo' => 'chamado', 'categoria' => 'chamado', 'titulo' => $d['titulo'], 'descricao' => $d['descricao'] ?? null, 'severidade' => $s, 'os_externa' => $d['os'] ?? null, 'aberto_em' => now(), 'prazo_em' => now()->addHours((int) Ajuste::ler('sla_'.$s))]);
        $n->abertura($i);
        Auditoria::registrar('Chamado aberto', "#{$i->id} {$i->titulo}", [], 'infosjp-novo');

        return response()->json(Notificador::resumo($i), 201);
    }

    public function vincularOs(Request $r, Incidente $incidente)
    {
        abort_unless($incidente->cliente?->codigo_externo, 404);
        $incidente->update(['os_externa' => $r->validate(['os' => 'required|string|max:50'])['os']]);

        return response()->json(Notificador::resumo($incidente));
    }
}

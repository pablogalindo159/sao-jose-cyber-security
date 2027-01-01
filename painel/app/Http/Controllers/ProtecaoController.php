<?php

namespace App\Http\Controllers;

use App\Models\AnaliseConfig;
use App\Models\Auditoria;
use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\Maquina;
use App\Models\Protecao;
use App\Services\Ia;
use App\Services\Resposta;
use App\Services\Vulnerabilidades;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProtecaoController extends Controller
{
    public function __construct(private Resposta $r) {}

    public function index(Request $r)
    {
        $f = $r->validate(['cliente' => 'nullable|integer']);
        $q = fn () => Protecao::with('cliente', 'maquina', 'dispositivo', 'autor')->when($f['cliente'] ?? null, fn ($q, $c) => $q->where('cliente_id', $c));

        return view('protecao.index', [
            'f' => $f, 'pendentes' => $q()->whereIn('estado', ['ativa', 'aplicando', 'desfazendo'])->orderByRaw("case tipo when 'isolar' then 0 else 1 end")->latest('id')->limit(200)->get(),
            'historico' => $q()->whereIn('estado', ['mantida', 'desfeita', 'falhou'])->latest('id')->paginate(30)->withQueryString(),
            'clientes' => Cliente::where('ativo', true)->orderBy('nome')->get(),
            'analises' => AnaliseConfig::with('dispositivo.cliente')->when($f['cliente'] ?? null, fn ($q, $c) => $q->whereHas('dispositivo', fn ($d) => $d->where('cliente_id', $c)))->orderBy('nota')->limit(50)->get(),
        ]);
    }

    public function decidir(Request $r, Protecao $protecao)
    {
        $d = $r->validate(['decisao' => 'required|in:voltar,manter']);
        $d['decisao'] === 'voltar' ? $this->r->voltar($protecao, $r->user()) : $this->r->manter($protecao, $r->user());

        return back()->with('ok', $d['decisao'] === 'voltar' ? 'Voltando ao estado anterior. Leva cerca de um minuto.' : 'Ação mantida.');
    }

    public function opcoes(Request $r, Cliente $cliente)
    {
        $d = $r->validate(['ligada' => 'nullable|boolean', 'ransomware' => 'nullable|in:avisar,isolar']);
        $o = $r->boolean('ligada') ? ['ransomware' => $d['ransomware'] ?? 'avisar', 'desligar' => ($d['ransomware'] ?? '') === 'isolar' && $r->boolean('desligar'), 'bloquear' => $r->boolean('bloquear'), 'corrigir' => $r->boolean('corrigir'), 'ia' => $r->boolean('ia')] : null;
        $cliente->forceFill(['protecao' => $o])->save();
        Auditoria::registrar('Resposta automática '.($o ? 'configurada' : 'desligada'), $cliente->nome, $o ?? []);

        return back()->with('ok', $o ? 'Salvo. Vale em cerca de um minuto.' : 'Resposta automática desligada. As ações já feitas continuam até você decidir.');
    }

    /** Botões do técnico na página da máquina. */
    public function maquina(Request $r, Maquina $maquina)
    {
        $d = $r->validate(['acao' => 'required|in:isolar,bloquear_ip,corrigir', 'ip' => 'required_if:acao,bloquear_ip|nullable|ip', 'codigo' => ['required_if:acao,corrigir', 'nullable', Rule::in(array_column($maquina->protecao_estado['fraquezas'] ?? [], 'codigo'))]]);
        abort_if($maquina->desvinculada_em || version_compare($maquina->versao_app, '1.4.0', '<'), 422, 'O app desta máquina ainda não se atualizou para a 1.4.');
        $u = $r->user();
        $m = 'Pedido por '.$u->name;
        $ok = match ($d['acao']) {
            'isolar' => (bool) $this->r->agir('isolar', $maquina, '', $m, 'tecnico', null, $u),
            'bloquear_ip' => $this->r->bloquearIp($maquina->cliente, $maquina, $d['ip'], $m, 'tecnico', null, $u) > 0,
            'corrigir' => config("protecao.correcoes.{$d['codigo']}") && $this->r->agir('corrigir', $maquina, $d['codigo'], $m, 'tecnico', null, $u),
        };

        return $ok ? back()->with('ok', 'Pedido enviado. Vale em cerca de um minuto. Para desfazer, use a página Proteção.') : back()->withErrors(['acao' => 'Não foi feito: a ação já existe, ou o endereço é da equipe ou do próprio cliente.']);
    }

    // ---- análise da configuração

    public function analise(Dispositivo $dispositivo)
    {
        return view('protecao.analise', ['d' => $dispositivo->load('cliente'), 'a' => AnaliseConfig::where('dispositivo_id', $dispositivo->id)->first(), 'ia' => app(Ia::class)->ligada(),
            'feitas' => Protecao::where('dispositivo_id', $dispositivo->id)->where('tipo', 'corrigir')->whereIn('estado', [...Protecao::VALENDO, 'desfazendo'])->get()->keyBy('valor')]);
    }

    public function analisar(Request $r, Dispositivo $dispositivo, Vulnerabilidades $v, Ia $ia)
    {
        $a = $v->analisar($dispositivo);
        if (! $a) {
            return back()->withErrors(['a' => 'Ainda não há cópia da configuração. Use "Copiar agora" na página do equipamento.']);
        }
        if ($r->boolean('ia')) {
            abort_unless($ia->ligada(), 404);
            try {
                $a->update(['ia' => $ia->configuracao($dispositivo, $a), 'ia_em' => now()]);
            } catch (\Throwable $e) {
                return back()->withErrors(['ia' => mb_substr($e->getMessage(), 0, 250)]);
            }
        }
        Auditoria::registrar('Configuração analisada', $dispositivo->cliente->nome.' / '.$dispositivo->nome, ['nota' => $a->nota, 'ia' => $r->boolean('ia')]);

        return back()->with('ok', 'Análise pronta.');
    }

    public function corrigir(Request $r, Dispositivo $dispositivo)
    {
        $a = AnaliseConfig::where('dispositivo_id', $dispositivo->id)->firstOrFail();
        $k = $r->validate(['codigo' => ['required', Rule::in(array_column($a->achados, 'codigo'))]])['codigo'];
        abort_unless($dispositivo->integracao === 'routeros' && $dispositivo->permite_acoes && config("protecao.correcoes.$k"), 403);
        $u = $r->user();

        return $this->r->agir('corrigir', $dispositivo, $k, 'Pedido por '.$u->name, 'tecnico', null, $u) ? back()->with('ok', 'Pedido enviado. Para desfazer, use a página Proteção.') : back()->withErrors(['c' => 'Esta correção já foi aplicada.']);
    }
}

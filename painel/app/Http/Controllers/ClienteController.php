<?php

namespace App\Http\Controllers;

use App\Models\Auditoria;
use App\Models\Cliente;
use App\Models\CodigoAtivacao;
use App\Services\RedePorPc;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ClienteController extends Controller
{
    public function index(Request $r)
    {
        $busca = trim((string) $r->query('busca'));

        return view('clientes.index', [
            'busca' => $busca,
            'clientes' => Cliente::withCount(['maquinas' => fn ($q) => $q->whereNull('desvinculada_em')])
                ->when($busca, fn ($q) => $q->where(fn ($w) => $w->whereLike('nome', "%$busca%")->orWhereLike('documento', "%$busca%")))
                ->orderByDesc('ativo')->orderBy('nome')->paginate(30)->withQueryString(),
        ]);
    }

    public function show(Cliente $cliente, RedePorPc $rede)
    {
        return view('clientes.show', [
            'cliente' => $cliente,
            'rede' => $rede->ranking($cliente->id, now()->subMinutes(10), now()->addMinute())->take(5),
            'contrato' => $cliente->contratos()->with('plano')->where('ativo', true)->first(),
            'unidades' => $cliente->unidades()->orderBy('nome')->get(),
            'dispositivos' => $cliente->dispositivos()->with('unidade')->orderBy('nome')->get(),
            'maquinas' => $cliente->maquinas()->with('unidade')->whereNull('desvinculada_em')->orderBy('nome')->get(),
            'codigos' => $cliente->codigos()->with('unidade')->latest('id')->limit(10)->get(),
        ]);
    }

    private const PERIODOS = ['agora' => ['Últimos 10 minutos', 10], 'hora' => ['Última hora', 60], 'dia' => ['Últimas 24 horas', 1440], 'semana' => ['Últimos 7 dias', 10080]];

    public function rede(Request $r, Cliente $cliente, RedePorPc $rede)
    {
        $d = $r->validate(['periodo' => ['nullable', Rule::in(array_keys(self::PERIODOS))], 'unidade' => ['nullable', 'integer', Rule::exists('unidades', 'id')->where('cliente_id', $cliente->id)]]);
        $p = $d['periodo'] ?? 'agora';
        $un = isset($d['unidade']) ? (int) $d['unidade'] : null;
        $l = $rede->ranking($cliente->id, now()->subMinutes(self::PERIODOS[$p][1]), now()->addMinute(), $un);

        return view('clientes.rede', [
            'cliente' => $cliente, 'p' => $p, 'un' => $un, 'periodos' => self::PERIODOS, 'l' => $l, 'unidades' => $cliente->unidades()->orderBy('nome')->get(),
            'sem' => $cliente->maquinas()->whereNull('desvinculada_em')->when($un, fn ($q) => $q->where('unidade_id', $un))->count() - $l->count(),
        ]);
    }

    public function form(?Cliente $cliente = null)
    {
        return view('clientes.form', ['cliente' => $cliente ?? new Cliente(['ativo' => true])]);
    }

    public function salvar(Request $r, ?Cliente $cliente = null)
    {
        $cliente ??= new Cliente;
        $d = $r->validate([
            'nome' => 'required|string|max:150', 'documento' => 'nullable|string|max:20', 'telefone' => 'nullable|string|max:30',
            'email' => 'nullable|email|max:150', 'autorizado_em' => 'nullable|date|before_or_equal:today', 'observacoes' => 'nullable|string|max:5000',
            'relatorio_email' => 'nullable|email|max:200',
            'acesso_ini' => 'sometimes|required|date_format:H:i', 'acesso_fim' => 'sometimes|required|date_format:H:i', 'acesso_livres' => 'nullable|string|max:3000',
            'codigo_externo' => ['nullable', 'string', 'max:50', Rule::unique('clientes')->ignore($cliente->id)],
        ]);
        $novo = ! $cliente->exists;
        unset($d['acesso_livres']);
        if ($r->has('acesso_ini')) {
            $d['acesso_livres'] = collect(preg_split('/\R/', (string) $r->input('acesso_livres')))->map(fn ($s) => mb_substr(trim($s), 0, 100))->filter()->unique()->take(100)->values()->all();
            $d += ['acesso_avisar' => $r->boolean('acesso_avisar'), 'acesso_fds' => $r->boolean('acesso_fds')];
        }
        $cliente->fill($d + ['ativo' => $novo || $r->boolean('ativo')])->save();
        Auditoria::registrar($novo ? 'Cliente criado' : 'Cliente alterado', $cliente->nome, ['campos' => array_keys($novo ? $d : $cliente->getChanges())]);

        return redirect("/clientes/{$cliente->id}")->with('ok', 'Cliente salvo.');
    }

    public function unidade(Request $r, Cliente $cliente)
    {
        $cliente->unidades()->create($r->validate(['nome' => 'required|string|max:120', 'endereco' => 'nullable|string|max:200']) + ['central' => $cliente->unidades()->doesntExist()]);
        Auditoria::registrar('Unidade criada', $cliente->nome.' / '.$r->input('nome'));

        return back()->with('ok', 'Unidade adicionada.');
    }

    public function codigo(Request $r, Cliente $cliente)
    {
        $d = $r->validate([
            'unidade_id' => ['nullable', Rule::exists('unidades', 'id')->where('cliente_id', $cliente->id)],
            'limite_usos' => 'required|integer|between:1,200',
            'dias' => 'required|integer|between:1,30',
        ]);
        if (! $cliente->ativo || ! $cliente->autorizado_em) {
            return back()->withErrors(['codigo' => 'Registre a data de autorização do cliente antes de gerar códigos.']);
        }
        $texto = CodigoAtivacao::gerarTexto();
        CodigoAtivacao::create([
            'cliente_id' => $cliente->id, 'unidade_id' => $d['unidade_id'] ?? null, 'criado_por' => $r->user()->id,
            'hash' => CodigoAtivacao::hashDe($texto), 'final' => substr($texto, -4),
            'limite_usos' => $d['limite_usos'], 'expira_em' => now()->addDays((int) $d['dias']),
        ]);
        Auditoria::registrar('Código de ativação gerado', $cliente->nome, ['final' => substr($texto, -4), 'usos' => $d['limite_usos']]);

        return back()->with('codigo_novo', $texto);
    }

    public function revogar(CodigoAtivacao $codigo)
    {
        $codigo->update(['revogado_em' => now()]);
        Auditoria::registrar('Código de ativação revogado', $codigo->cliente->nome, ['final' => $codigo->final]);

        return back()->with('ok', 'Código revogado.');
    }
}

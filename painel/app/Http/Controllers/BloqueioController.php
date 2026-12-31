<?php

namespace App\Http\Controllers;

use App\Models\Auditoria;
use App\Models\DnsGrupo;
use App\Models\DnsServidor;
use App\Models\Maquina;
use App\Services\Avaliador;
use App\Services\BloqueioSites;
use App\Services\Relatorio;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BloqueioController extends Controller
{
    public function __construct(private BloqueioSites $b) {}

    public function index()
    {
        return view('dns.index', [
            'servidores' => DnsServidor::with('cliente', 'maquina.unidade', 'grupos')->orderBy('cliente_id')->paginate(50),
            'maquinas' => Maquina::emUso()->with('cliente', 'unidade')->whereNotIn('id', DnsServidor::select('maquina_id'))->orderBy('cliente_id')->orderByDesc('tipo')->orderBy('nome')->get(),
        ]);
    }

    public function criar(Request $r)
    {
        $d = $r->validate(['maquina_id' => ['required', Rule::exists('maquinas', 'id')->whereNull('desvinculada_em'), 'unique:dns_servidores,maquina_id'], 'copiar' => 'nullable|exists:dns_servidores,id']);
        $m = Maquina::findOrFail($d['maquina_id']);
        abort_unless($m->cliente->ativo, 422);
        $de = empty($d['copiar']) ? null : DnsServidor::with('grupos')->find($d['copiar']);
        $s = DB::transaction(function () use ($m, $de) {
            $s = DnsServidor::create(['cliente_id' => $m->cliente_id, 'maquina_id' => $m->id, 'ativo' => true]);
            $gs = $de ? $de->grupos->map->only(['nome', 'faixas', 'categorias', 'bloqueados', 'permitidos', 'livre', 'registro'])->all()
                : [['nome' => 'Todos', 'faixas' => [], 'categorias' => ['perigosos', 'adulto', 'apostas', 'burlar'], 'bloqueados' => [], 'permitidos' => [], 'livre' => null, 'registro' => 'bloqueios']];
            foreach ($gs as $g) {
                // Registrar todos os sites é decisão de cada empresa: não vem na cópia.
                $s->grupos()->create(['registro' => $g['registro'] === 'nenhum' ? 'nenhum' : 'bloqueios'] + $g);
            }
            $m->update(['avisar_offline' => true]);

            return $s;
        });
        Auditoria::registrar('Bloqueio de sites ligado', $m->cliente->nome.' / '.$m->titulo());

        return redirect("/dns/{$s->id}")->with('ok', 'Criado. Em alguns minutos o app liga o DNS. A rede só passa a usar depois do passo "Ligar na rede".');
    }

    public function show(Request $r, DnsServidor $servidor)
    {
        $ip = $servidor->ip();
        $q = $r->validate(['srv' => 'nullable|ipv4', 'router' => 'nullable|ipv4', 'rede' => ['nullable', 'regex:~^\d{1,3}(\.\d{1,3}){3}/(1[6-9]|2\d|30)$~']]);
        $srv = $q['srv'] ?? $ip;
        $base = $srv ? substr($srv, 0, strrpos($srv, '.')) : null;
        $p = ['srv' => $srv, 'router' => $q['router'] ?? ($base ? "$base.1" : null), 'rede' => $q['rede'] ?? ($base ? "$base.0/24" : null)];

        return view('dns.show', [
            's' => $servidor->load('cliente', 'maquina.unidade', 'grupos'), 'cats' => BloqueioSites::nomes(), 'p' => $p,
            'scripts' => $srv ? BloqueioSites::scriptMikrotik($p['srv'], $p['router'], $p['rede']) : null,
            'listas' => DB::table('dns_listas')->get()->keyBy('categoria'),
            'aparelhos' => DB::table('dns_aparelhos')->where('servidor_id', $servidor->id)->orderBy('ip')->get(),
        ]);
    }

    public function salvar(Request $r, DnsServidor $servidor)
    {
        $d = $r->validate(['internos' => 'nullable|string|max:3000', 'acima' => 'nullable|string|max:200']);
        $int = [];
        foreach ($this->linhas($d['internos'] ?? '') as $l) {
            $x = preg_split('/[\s=]+/', $l);
            $dom = strtolower(rtrim($x[0], '.'));
            if (count($x) !== 2 || ! preg_match('/^([a-z0-9-]{1,63}\.)*[a-z0-9-]{1,63}$/', $dom) || ! filter_var($x[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                throw ValidationException::withMessages(['internos' => "Linha inválida: \"$l\". Use o domínio, um espaço e o IP. Exemplo: empresa.local 192.168.0.10"]);
            }
            if ($x[1] === $servidor->ip()) {
                throw ValidationException::withMessages(['internos' => 'O IP do domínio interno não pode ser o desta mesma máquina.']);
            }
            $int[] = ['dominio' => $dom, 'servidor' => $x[1]];
        }
        $ac = preg_split('/[\s,;]+/', (string) ($d['acima'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
        foreach ($ac as $x) {
            if (! filter_var($x, FILTER_VALIDATE_IP) || $x === $servidor->ip()) {
                throw ValidationException::withMessages(['acima' => "DNS da internet inválido: $x"]);
            }
        }
        $servidor->update(['ativo' => $r->boolean('ativo'), 'internos' => array_slice($int, 0, 20), 'acima' => array_slice($ac, 0, 4), 'falhas' => 0] + ($r->boolean('ativo') ? [] : ['estado' => null, 'estado_em' => null]));
        if (! $servidor->ativo) {
            app(Avaliador::class)->resolver($servidor->maquina, 'dns');
        }
        Auditoria::registrar($servidor->ativo ? 'Bloqueio de sites alterado' : 'Bloqueio de sites desligado', $this->alvo($servidor));

        return back()->with('ok', $servidor->ativo ? 'Salvo. Vale em cerca de um minuto.' : 'O DNS vai desligar em cerca de um minuto. Confira se a rede já usa outro.');
    }

    public function aviso(Request $r, DnsServidor $servidor)
    {
        $d = $r->validate(['dns_aviso_em' => 'nullable|date|before_or_equal:today']);
        $servidor->cliente->forceFill(['dns_aviso_em' => $d['dns_aviso_em'] ?? null])->save();
        Auditoria::registrar('Aviso de registro de acessos', $servidor->cliente->nome, ['data' => $d['dns_aviso_em'] ?? 'retirado']);

        return back()->with('ok', 'Salvo.');
    }

    public function form(DnsServidor $servidor, ?DnsGrupo $grupo = null)
    {
        abort_if($grupo?->exists && $grupo->servidor_id !== $servidor->id, 404);

        return view('dns.grupo', ['s' => $servidor->load('cliente', 'maquina'), 'g' => $grupo ?? new DnsGrupo(['faixas' => [], 'categorias' => ['perigosos'], 'bloqueados' => [], 'permitidos' => [], 'registro' => 'bloqueios']), 'geral' => $grupo?->exists && ! $grupo->faixas, 'cats' => config('dns.categorias')]);
    }

    public function grupo(Request $r, DnsServidor $servidor, ?DnsGrupo $grupo = null)
    {
        abort_if($grupo?->exists && $grupo->servidor_id !== $servidor->id, 404);
        $geral = $grupo?->exists && ! $grupo->faixas;
        $cats = array_keys(config('dns.categorias'));
        $d = $r->validate([
            'nome' => 'required|string|max:60', 'faixas' => [$geral ? 'nullable' : 'required', 'string', 'max:3000'],
            'categorias' => 'nullable|array', 'categorias.*' => Rule::in($cats), 'bloqueados' => 'nullable|string|max:40000', 'permitidos' => 'nullable|string|max:40000',
            'registro' => ['required', Rule::in(array_keys(DnsGrupo::REGISTROS))],
            'livre_categorias' => 'nullable|array', 'livre_categorias.*' => Rule::in($cats), 'livre_dias' => 'required_with:livre_categorias|array', 'livre_dias.*' => 'integer|between:0,6',
            'livre_de' => 'nullable|required_with:livre_categorias|date_format:H:i', 'livre_ate' => 'nullable|required_with:livre_categorias|date_format:H:i|different:livre_de',
        ]);
        if ($d['registro'] === 'tudo' && $grupo?->registro !== 'tudo') {
            abort_unless($r->user()->can('administrar'), 403);
            if (! $servidor->cliente->dns_aviso_em) {
                throw ValidationException::withMessages(['registro' => 'Antes de registrar todos os sites, informe na página do servidor a data em que a empresa avisou os funcionários por escrito.']);
            }
        }
        $livre = array_values(array_intersect($d['livre_categorias'] ?? [], $d['categorias'] ?? []));
        $x = [
            'nome' => $d['nome'], 'registro' => $d['registro'], 'categorias' => array_values($d['categorias'] ?? []),
            'faixas' => $geral ? [] : $this->faixas($d['faixas']), 'bloqueados' => $this->sites($d['bloqueados'] ?? '', 'bloqueados'), 'permitidos' => $this->sites($d['permitidos'] ?? '', 'permitidos'),
            'livre' => $livre ? ['dias' => array_map('intval', $d['livre_dias']), 'de' => $d['livre_de'], 'ate' => $d['livre_ate'], 'categorias' => $livre] : null,
        ];
        $grupo?->exists ? $grupo->update($x) : $servidor->grupos()->create($x);
        Auditoria::registrar('Regras de sites alteradas', $this->alvo($servidor).' / '.$x['nome'], ['categorias' => implode(', ', $x['categorias']), 'registro' => $x['registro']]);

        return redirect("/dns/{$servidor->id}")->with('ok', 'Salvo. Vale em cerca de um minuto.');
    }

    public function removerGrupo(DnsServidor $servidor, DnsGrupo $grupo)
    {
        abort_if($grupo->servidor_id !== $servidor->id, 404);
        abort_unless($grupo->faixas, 422, 'O grupo geral não pode ser removido.');
        $grupo->delete();
        Auditoria::registrar('Regras de sites removidas', $this->alvo($servidor).' / '.$grupo->nome);

        return back()->with('ok', 'Grupo removido. Os aparelhos dele passam para o grupo geral.');
    }

    /** Atalho: bloqueia ou libera um site em um grupo, ou em todos. */
    public function site(Request $r, DnsServidor $servidor)
    {
        $d = $r->validate(['site' => 'required|string|max:300', 'acao' => 'required|in:bloquear,liberar', 'grupo_id' => ['nullable', Rule::exists('dns_grupos', 'id')->where('servidor_id', $servidor->id)]]);
        [$x] = $this->sites($d['site'], 'site');
        [$por, $tira] = $d['acao'] === 'bloquear' ? ['bloqueados', 'permitidos'] : ['permitidos', 'bloqueados'];
        foreach ($servidor->grupos->when($d['grupo_id'] ?? null, fn ($c, $id) => $c->where('id', $id)) as $g) {
            $g->update([$por => array_values(array_unique([...$g->$por, $x])), $tira => array_values(array_diff($g->$tira, [$x]))]);
        }
        Auditoria::registrar($d['acao'] === 'bloquear' ? 'Site bloqueado' : 'Site liberado', $this->alvo($servidor), ['site' => $x]);

        return back()->with('ok', "$x ".($d['acao'] === 'bloquear' ? 'bloqueado' : 'liberado').'. Vale em cerca de um minuto; quem já estava no site pode demorar um pouco mais.');
    }

    public function aparelho(Request $r, DnsServidor $servidor)
    {
        $d = $r->validate(['ip' => 'required|ipv4', 'nome' => 'nullable|string|max:80']);
        $q = ['servidor_id' => $servidor->id, 'ip' => $d['ip']];
        empty($d['nome']) ? DB::table('dns_aparelhos')->where($q)->delete() : DB::table('dns_aparelhos')->updateOrInsert($q, ['nome' => $d['nome']]);

        return back()->with('ok', 'Salvo.');
    }

    public function excluir(DnsServidor $servidor)
    {
        app(Avaliador::class)->resolver($servidor->maquina, 'dns');
        Auditoria::registrar('Bloqueio de sites excluído', $this->alvo($servidor));
        $servidor->delete();

        return redirect('/dns')->with('ok', 'Excluído, com as regras e os registros.');
    }

    // ---- relatório de acesso: só administradores, e cada consulta fica na auditoria

    private function dados(Request $r, DnsServidor $s, string $forma, int $limite): array
    {
        $d = $r->validate(['de' => 'nullable|date', 'ate' => 'nullable|date|after_or_equal:de', 'ip' => 'nullable|ip']);
        $de = Carbon::parse($d['de'] ?? today()->subDays(6))->startOfDay();
        $ate = Carbon::parse($d['ate'] ?? today())->endOfDay();
        Auditoria::registrar('Relatório de sites consultado', $this->alvo($s), ['forma' => $forma, 'periodo' => $de->format('d/m/Y').' a '.$ate->format('d/m/Y'), 'aparelho' => $d['ip'] ?? 'todos']);

        return $this->b->relatorio($s->load('cliente', 'maquina.unidade', 'grupos'), $de, $ate, $d['ip'] ?? null, $limite);
    }

    public function acessos(Request $r, DnsServidor $servidor)
    {
        return view('dns.acessos', $this->dados($r, $servidor, 'tela', 50));
    }

    public function pdf(Request $r, DnsServidor $servidor, Relatorio $rel)
    {
        $d = $this->dados($r, $servidor, 'PDF', 40);

        return response($rel->pdf($d, 'dns.pdf'), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="sites-'.$servidor->id.'-'.$d['de']->format('Y-m-d').'.pdf"']);
    }

    // ---- app

    public function configuracao(Request $r)
    {
        $s = $this->b->deMaquina($r->attributes->get('maquina'));
        abort_unless($s, 404, 'Bloqueio de sites desligado.');

        return response()->json($this->b->configuracao($s));
    }

    public function lista(Request $r, string $hash)
    {
        abort_unless($this->b->deMaquina($r->attributes->get('maquina')) && DB::table('dns_listas')->where('hash', $hash)->exists(), 404);

        return Storage::disk('local')->download("listas/$hash.gz", 'lista.gz', ['Content-Type' => 'application/octet-stream']);
    }

    public function registros(Request $r)
    {
        $d = $r->validate([
            'itens' => 'present|array|max:2000', 'itens.*.hora' => 'required|integer', 'itens.*.ip' => 'required|ip', 'itens.*.dominio' => ['required', 'string', 'max:190', 'regex:/^[^\s\/<>"\']+$/'],
            'itens.*.categoria' => 'nullable|string|max:20', 'itens.*.n' => 'required|integer|between:1,100000000',
        ]);
        if ($s = $this->b->deMaquina($r->attributes->get('maquina'))) {
            $this->b->registrar($s, $d['itens']);
        }

        return response()->json(['message' => 'Recebido.']);
    }

    // ---- entrada

    private function alvo(DnsServidor $s): string
    {
        return $s->cliente->nome.' / '.$s->maquina->titulo();
    }

    private function linhas(string $t): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/', $t))));
    }

    private function faixas(string $t): array
    {
        $r = [];
        foreach (preg_split('/[\s,;]+/', $t, -1, PREG_SPLIT_NO_EMPTY) as $x) {
            [$ip, $m] = array_pad(explode('/', $x, 2), 2, null);
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || ($m !== null && (! ctype_digit($m) || $m < 8 || $m > 32))) {
                throw ValidationException::withMessages(['faixas' => "Endereço inválido: $x. Use um IP (192.168.0.50) ou uma rede (192.168.10.0/24)."]);
            }
            $r[] = $x;
        }

        return array_slice(array_values(array_unique($r)), 0, 200);
    }

    private function sites(string $t, string $campo): array
    {
        $r = [];
        foreach (preg_split('/[\s,;]+/', $t, -1, PREG_SPLIT_NO_EMPTY) as $x) {
            $s = BloqueioSites::dominio($x);
            // "com.br" bloquearia quase tudo.
            if (! $s || in_array($s, ['com.br', 'net.br', 'org.br', 'gov.br', 'edu.br', 'jus.br', 'co.uk', 'com.pt'], true)) {
                throw ValidationException::withMessages([$campo => "Site inválido: $x. Exemplo: exemplo.com.br"]);
            }
            $r[] = $s;
        }
        if (! $r && $campo === 'site') {
            throw ValidationException::withMessages(['site' => 'Informe o site.']);
        }

        return array_values(array_unique($r));
    }
}

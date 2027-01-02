<?php

namespace App\Http\Controllers;

use App\Models\Auditoria;
use App\Models\Cliente;
use App\Models\DnsGrupo;
use App\Models\DnsServidor;
use App\Models\Maquina;
use App\Services\Avaliador;
use App\Services\BloqueioSites;
use App\Services\Relatorio;
use App\Services\Escopo;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BloqueioController extends Controller
{
    public function __construct(private BloqueioSites $b) {}

    public function index(Escopo $e)
    {
        return view('dns.index', [
            'servidores' => $e->em(DnsServidor::with('cliente', 'maquina.unidade', 'unidade', 'grupos.maquinas'))->orderBy('cliente_id')->paginate(50),
            'maquinas' => $e->em(Maquina::emUso())->with('cliente', 'unidade')->whereNotIn('id', DnsServidor::whereNotNull('maquina_id')->select('maquina_id'))->orderBy('cliente_id')->orderByDesc('tipo')->orderBy('nome')->get(),
            'clientes' => Cliente::where('ativo', true)->when($e->cliente, fn ($q, $c) => $q->whereKey($c->id))->with('unidades')->orderBy('nome')->get(),
        ]);
    }

    public function criar(Request $r)
    {
        $modo = $r->validate(['modo' => ['nullable', Rule::in(array_keys(DnsServidor::MODOS))]])['modo'] ?? 'porteiro';
        if ($modo !== 'porteiro') {
            return $this->criarSemPorteiro($r, $modo);
        }
        $d = $r->validate(['maquina_id' => ['required', Rule::exists('maquinas', 'id')->whereNull('desvinculada_em'), 'unique:dns_servidores,maquina_id'], 'copiar' => ['nullable', Rule::exists('dns_servidores', 'id')->where('modo', 'porteiro')]]);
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

    /** Roteador ou cada PC: não depende de uma máquina sempre ligada. */
    private function criarSemPorteiro(Request $r, string $modo)
    {
        $d = $r->validate(['local' => ['required', 'regex:/^\d+(:\d+)?$/']]);
        [$cid, $uid] = array_pad(explode(':', $d['local']), 2, null);
        $c = Cliente::where('ativo', true)->findOr($cid, fn () => throw ValidationException::withMessages(['local' => 'Escolha o cliente.']));
        $u = $modo === 'pc' || ! $uid ? null : $c->unidades()->findOrFail($uid);
        if ($modo === 'pc' && ($ja = DnsServidor::where('cliente_id', $c->id)->where('modo', 'pc')->first())) {
            return redirect("/dns/{$ja->id}")->with('ok', 'Este cliente já tem o bloqueio em cada PC. Crie um grupo ou escolha os computadores.');
        }
        $s = DB::transaction(function () use ($modo, $c, $u) {
            $s = DnsServidor::create(['cliente_id' => $c->id, 'unidade_id' => $u?->id, 'modo' => $modo, 'ativo' => true, 'token' => $modo === 'pc' ? null : bin2hex(random_bytes(24))]);
            $s->grupos()->create(['nome' => $modo === 'pc' ? 'Funcionários' : 'Rede', 'faixas' => [], 'bloqueados' => [], 'permitidos' => [], 'livre' => null,
                'categorias' => $modo === 'pc' ? ['adulto', 'apostas', 'social', 'video', 'burlar'] : ['perigosos', 'adulto', 'apostas', 'burlar'], 'registro' => $modo === 'pc' ? 'bloqueios' : 'nenhum']);

            return $s;
        });
        Auditoria::registrar('Bloqueio de sites ligado', $c->nome.' / '.$s->local());

        return redirect($modo === 'pc' ? "/dns/{$s->id}/grupos/".$s->grupos->first()->id : "/dns/{$s->id}")->with('ok', $modo === 'pc' ? 'Criado. Marque os computadores e o que bloquear.' : 'Criado. Confira o que bloquear e depois siga "Ligar na rede".');
    }

    public function show(Request $r, DnsServidor $servidor)
    {
        $servidor->load('cliente', 'maquina.unidade', 'unidade', 'grupos.maquinas');
        $ip = $servidor->ip();
        $q = $r->validate(['srv' => 'nullable|ipv4', 'router' => 'nullable|ipv4', 'rede' => ['nullable', 'regex:~^\d{1,3}(\.\d{1,3}){3}/(1[6-9]|2\d|30)$~']]);
        $srv = $q['srv'] ?? $ip;
        $base = $srv ? substr($srv, 0, strrpos($srv, '.')) : null;
        if ($servidor->modo === 'mikrotik') {
            $base = isset($q['router']) ? substr($q['router'], 0, strrpos($q['router'], '.')) : '192.168.88';
        }
        $p = ['srv' => $srv, 'router' => $q['router'] ?? ($base ? "$base.1" : null), 'rede' => $q['rede'] ?? ($base ? "$base.0/24" : null)];

        return view('dns.show', [
            's' => $servidor, 'cats' => BloqueioSites::nomes(), 'p' => $p,
            'scripts' => $servidor->modo === 'mikrotik' ? BloqueioSites::scriptNoRoteador($servidor, $p['router'], $p['rede']) : ($srv ? BloqueioSites::scriptMikrotik($p['srv'], $p['router'], $p['rede']) : null),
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
            $this->resolverAlertas($servidor);
        }
        Auditoria::registrar($servidor->ativo ? 'Bloqueio de sites alterado' : 'Bloqueio de sites desligado', $this->alvo($servidor));

        return back()->with('ok', $servidor->ativo ? 'Salvo. '.$this->quando($servidor) : match (true) {
            $servidor->porPc() => 'O bloqueio sai dos computadores em cerca de um minuto.',
            $servidor->roteador() => 'O painel passou a entregar uma lista vazia. Para tirar já, desfaça no roteador.',
            default => 'O DNS vai desligar em cerca de um minuto. Confira se a rede já usa outro.',
        });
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
        abort_if($servidor->roteador() && ! $grupo?->exists, 404);

        return view('dns.grupo', ['s' => $servidor->load('cliente', 'maquina', 'unidade'), 'pcs' => $servidor->porPc() ? $this->pcs($servidor)->with('unidade')->orderBy('nome')->get() : null, 'g' => $grupo ?? new DnsGrupo(['faixas' => [], 'categorias' => ['perigosos'], 'bloqueados' => [], 'permitidos' => [], 'registro' => 'bloqueios']), 'geral' => $servidor->modo === 'porteiro' && $grupo?->exists && ! $grupo->faixas, 'cats' => BloqueioSites::categorias($servidor->modo)]);
    }

    public function grupo(Request $r, DnsServidor $servidor, ?DnsGrupo $grupo = null)
    {
        abort_if($grupo?->exists && $grupo->servidor_id !== $servidor->id, 404);
        abort_if($servidor->roteador() && ! $grupo?->exists, 404);
        // No roteador o IP é opcional; em cada PC, escolhe-se o computador.
        $geral = $servidor->modo !== 'porteiro' || ($grupo?->exists && ! $grupo->faixas);
        $cats = array_keys(BloqueioSites::categorias($servidor->modo));
        $d = $r->validate([
            'nome' => 'required|string|max:60', 'faixas' => [$geral ? 'nullable' : 'required', 'string', 'max:3000'], 'maquinas' => 'nullable|array|max:1000', 'maquinas.*' => 'integer',
            'categorias' => 'nullable|array', 'categorias.*' => Rule::in($cats), 'bloqueados' => 'nullable|string|max:40000', 'permitidos' => 'nullable|string|max:40000',
            'registro' => ['required', Rule::in(array_keys(DnsGrupo::REGISTROS))],
            'livre_categorias' => 'nullable|array', 'livre_categorias.*' => Rule::in($cats), 'livre_dias' => 'required_with:livre_categorias|array', 'livre_dias.*' => 'integer|between:0,6',
            'livre_de' => 'nullable|required_with:livre_categorias|date_format:H:i', 'livre_ate' => 'nullable|required_with:livre_categorias|date_format:H:i|different:livre_de',
        ]);
        if ($servidor->roteador()) {
            $d = ['registro' => 'nenhum', 'livre_categorias' => []] + $d;
        } elseif ($servidor->porPc() && $d['registro'] === 'tudo') {
            throw ValidationException::withMessages(['registro' => 'Em cada PC, só os bloqueios são registrados.']);
        }
        if ($d['registro'] === 'tudo' && $grupo?->registro !== 'tudo') {
            abort_unless($r->user()->can('administrar'), 403);
            if (! $servidor->cliente->dns_aviso_em) {
                throw ValidationException::withMessages(['registro' => 'Antes de registrar todos os sites, informe na página do servidor a data em que a empresa avisou os funcionários por escrito.']);
            }
        }
        $livre = array_values(array_intersect($d['livre_categorias'] ?? [], $d['categorias'] ?? []));
        $x = [
            'nome' => $d['nome'], 'registro' => $d['registro'], 'categorias' => array_values($d['categorias'] ?? []),
            'faixas' => $servidor->roteador() ? $this->faixas($d['faixas'] ?? '') : ($geral ? [] : $this->faixas($d['faixas'])), 'bloqueados' => $this->sites($d['bloqueados'] ?? '', 'bloqueados'), 'permitidos' => $this->sites($d['permitidos'] ?? '', 'permitidos'),
            'livre' => $livre ? ['dias' => array_map('intval', $d['livre_dias']), 'de' => $d['livre_de'], 'ate' => $d['livre_ate'], 'categorias' => $livre] : null,
        ];
        DB::transaction(function () use (&$grupo, $servidor, $x, $d) {
            $grupo?->exists ? $grupo->update($x) : $grupo = $servidor->grupos()->create($x);
            if ($servidor->porPc()) {
                $ids = $this->pcs($servidor)->whereIn('id', $d['maquinas'] ?? [])->pluck('id');
                $fora = Maquina::where('dns_grupo_id', $grupo->id)->whereNotIn('id', $ids)->get();
                $fora->each(fn ($m) => app(Avaliador::class)->resolver($m, 'dns'));
                Maquina::whereIn('id', $fora->pluck('id'))->update(['dns_grupo_id' => null, 'dns_estado' => null, 'dns_estado_em' => null]);
                Maquina::whereIn('id', $ids)->update(['dns_grupo_id' => $grupo->id]);
            }
        });
        Auditoria::registrar('Regras de sites alteradas', $this->alvo($servidor).' / '.$x['nome'], ['categorias' => implode(', ', $x['categorias']), 'registro' => $x['registro']]);

        return redirect("/dns/{$servidor->id}")->with('ok', 'Salvo. '.$this->quando($servidor));
    }

    public function removerGrupo(DnsServidor $servidor, DnsGrupo $grupo)
    {
        abort_if($grupo->servidor_id !== $servidor->id, 404);
        abort_unless($servidor->porPc() ? $servidor->grupos()->count() > 1 : $servidor->modo === 'porteiro' && $grupo->faixas, 422, 'Este grupo não pode ser removido.');
        $grupo->maquinas->each(fn ($m) => app(Avaliador::class)->resolver($m, 'dns'));
        $grupo->delete();
        Auditoria::registrar('Regras de sites removidas', $this->alvo($servidor).' / '.$grupo->nome);

        return back()->with('ok', $servidor->porPc() ? 'Grupo removido. Os computadores dele ficam sem bloqueio.' : 'Grupo removido. Os aparelhos dele passam para o grupo geral.');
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

        return back()->with('ok', "$x ".($d['acao'] === 'bloquear' ? 'bloqueado' : 'liberado').'. '.$this->quando($servidor).' Quem já estava no site pode demorar um pouco mais.');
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
        $this->resolverAlertas($servidor);
        Maquina::whereIn('dns_grupo_id', $servidor->grupos->pluck('id'))->update(['dns_estado' => null, 'dns_estado_em' => null]);
        Auditoria::registrar('Bloqueio de sites excluído', $this->alvo($servidor));
        $servidor->delete();

        return redirect('/dns')->with('ok', 'Excluído, com as regras e os registros.');
    }

    // ---- relatório de acesso: só administradores, e cada consulta fica na auditoria

    private function dados(Request $r, DnsServidor $s, string $forma, int $limite): array
    {
        $d = $r->validate(['de' => 'nullable|date', 'ate' => 'nullable|date|after_or_equal:de', 'ip' => ['nullable', 'regex:/^(pc-\d{1,12}|[0-9a-f.:]{3,45})$/i']]);
        $de = Carbon::parse($d['de'] ?? today()->subDays(6))->startOfDay();
        $ate = Carbon::parse($d['ate'] ?? today())->endOfDay();
        Auditoria::registrar('Relatório de sites consultado', $this->alvo($s), ['forma' => $forma, 'periodo' => $de->format('d/m/Y').' a '.$ate->format('d/m/Y'), 'aparelho' => $d['ip'] ?? 'todos']);

        return $this->b->relatorio($s->load('cliente', 'maquina.unidade', 'unidade', 'grupos'), $de, $ate, $d['ip'] ?? null, $limite);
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

    /** Lista para o roteador do cliente. */
    public function paraRoteador(string $token)
    {
        $s = DnsServidor::with('grupos')->where('token', $token)->firstOrFail();
        abort_unless($s->roteador(), 404);
        $s->forceFill(['lido_em' => now()])->saveQuietly();

        return response()->stream(fn () => $this->b->escreverLista($s), 200, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex']);
    }

    // ---- app

    public function configuracao(Request $r)
    {
        $s = $this->b->deMaquina($r->attributes->get('maquina'));
        abort_unless($s, 404, 'Bloqueio de sites desligado.');

        return response()->json($this->b->configuracao($s, $r->attributes->get('maquina')));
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
            $this->b->registrar($s, $d['itens'], $r->attributes->get('maquina'));
        }

        return response()->json(['message' => 'Recebido.']);
    }

    // ---- entrada

    private function alvo(DnsServidor $s): string
    {
        return $s->cliente->nome.' / '.$s->local();
    }

    /** Computadores Windows do cliente que podem ter bloqueio próprio. */
    private function pcs(DnsServidor $s)
    {
        return Maquina::emUso()->where('cliente_id', $s->cliente_id)->where('sistema', 'windows');
    }

    private function resolverAlertas(DnsServidor $s): void
    {
        foreach ($s->porPc() ? $s->grupos->flatMap->maquinas : [$s->maquina] as $m) {
            if ($m) {
                app(Avaliador::class)->resolver($m, 'dns');
            }
        }
    }

    private function quando(DnsServidor $s): string
    {
        return match (true) {
            $s->modo === 'mikrotik' => 'No MikroTik, cole os comandos de novo para valer.',
            $s->roteador() => 'Vale quando o roteador ler a lista de novo.',
            default => 'Vale em cerca de um minuto.',
        };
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

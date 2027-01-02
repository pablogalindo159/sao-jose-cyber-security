<?php

namespace App\Services;

use App\Models\Backup;
use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\Evento;
use App\Models\Incidente;
use App\Models\Maquina;
use App\Models\Protecao;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Números do início e da TV, para todos, uma empresa ou uma filial. */
class Resumo
{
    public const PERIODOS = ['24h' => ['Últimas 24 horas', 600], '7d' => ['Últimos 7 dias', 4200], '30d' => ['Últimos 30 dias', 18000]];

    /** Tentativas contra a rede. O resto dos eventos é aviso, não ataque. */
    public const ATAQUES = ['login_falha', 'varredura', 'bloqueio', 'ameaca', 'ransomware'];

    private ?Collection $equip = null;

    public function __construct(private Escopo $e, private Panorama $p) {}

    /** Roteadores e túneis com a última leitura. */
    private function lidos(): Collection
    {
        return $this->equip ??= $this->e->em(Dispositivo::emUso()->with('unidade', 'cliente'))->whereIn('tipo', [...Dispositivo::BORDA, 'vpn', 'link'])->orderBy('nome')->get();
    }

    public function numeros(): array
    {
        $m = $this->p->maquinas($this->e);
        $d = $this->p->dispositivos($this->e);
        $on = fn (Collection $l) => $l->filter(fn ($x) => $x->situacao() === 'online')->count();
        $ab = $this->abertos();
        $un = $this->unidades();
        $b = $d->whereIn('tipo', Dispositivo::BORDA);
        $s = $m->where('tipo', 'servidor');
        $pc = $m->where('tipo', '!=', 'servidor');
        $v = $this->vpns();

        return [
            'unidades' => [$un->reject(fn ($u) => in_array($u->estado, ['offline', 'sem dados'], true))->count(), $un->count(), $un->where('estado', 'offline')->count()],
            'roteadores' => [$on($b), $b->count(), $b->filter(fn ($x) => $x->situacao() === 'offline')->count()],
            'servidores' => [$on($s), $s->count(), $s->count() - $on($s)],
            'pcs' => [$on($pc), $pc->count()],
            'vpns' => [$v->where('ok', true)->count(), $v->count(), $v->where('ok', false)->pluck('nome')->all()],
            'conectados' => $this->lidos()->sum(fn ($x) => collect($x->dados['peers'] ?? [])->filter(fn ($p) => isset($p['handshake_ha']) && $p['handshake_ha'] <= 300)->count()),
            'alertas' => $ab->count(), 'porSev' => $ab->countBy('severidade'),
        ];
    }

    public function abertos(): Collection
    {
        return $this->e->em(Incidente::whereNull('resolvido_em'))->get(['id', 'severidade']);
    }

    public function unidades(): Collection
    {
        return $this->clientes()->flatMap->unidades->filter(fn ($u) => $this->e->tem($u->cliente_id, $u->id))->values();
    }

    public function clientes(): Collection
    {
        return $this->p->clientes()->filter(fn ($c) => $this->e->tem($c->id, $this->e->unidade?->id))->values();
    }

    /** Túneis acompanhados: os cadastrados e os peers que pediram para vigiar. Celular de usuário não entra. */
    public function vpns(): Collection
    {
        return $this->lidos()->flatMap(function (Dispositivo $d) {
            if ($d->tipo === 'vpn') {
                return [['nome' => $d->nome, 'ok' => $d->situacao() === 'online']];
            }
            $vivo = $d->situacao() === 'online';

            return collect($d->dados['peers'] ?? [])->filter(fn ($p) => in_array($p['nome'] ?? '', $d->vigiados ?? [], true))
                ->map(fn ($p) => ['nome' => $p['nome'], 'ok' => $vivo && isset($p['handshake_ha']) && $p['handshake_ha'] <= 600])
                ->concat(collect($d->dados['ovpn'] ?? [])->map(fn ($t) => ['nome' => $t['nome'], 'ok' => $vivo && ! empty($t['ativo'])]))->all();
        })->sortBy('ok')->values();
    }

    public function rosca(): array
    {
        $eq = $this->p->equipamentos($this->e);

        return [$eq->countBy(fn ($x) => $this->p->situacao($x)), $eq->count()];
    }

    /** Quanto do que é verificado respondeu, em 144 pontos. */
    public function disponibilidade(string $periodo = '24h'): ?array
    {
        $passo = self::PERIODOS[$periodo][1];
        $fim = intdiv(now()->timestamp, 600) * 600;
        $ini = $fim + 600 - 144 * $passo;
        $pt = [];
        foreach (DB::table('disponibilidade')->whereIn('dispositivo_id', $this->p->dispositivos($this->e)->pluck('id'))->where('inicio', '>=', now()->setTimestamp($ini))
            ->groupBy('inicio')->selectRaw('inicio, sum(total) as total, sum(ok) as ok')->get() as $x) {
            $i = intdiv(strtotime($x->inicio) - $ini, $passo);
            $pt[$i] ??= [0, 0];
            $pt[$i][0] += $x->total;
            $pt[$i][1] += $x->ok;
        }
        $total = array_sum(array_column($pt, 0));
        if (! $total) {
            return null;
        }
        $ok = array_sum(array_column($pt, 1));
        $v = $h = [];
        for ($i = 0; $i < 144; $i++) {
            $h[] = date($passo === 600 ? 'H:i' : 'd/m H:i', $ini + $i * $passo);
            $v[] = ! empty($pt[$i][0]) ? round($pt[$i][1] / $pt[$i][0] * 100, 2) : null;
        }
        $lidos = array_values(array_filter($v, fn ($x) => $x !== null));
        // Escala: começa no degrau logo abaixo da pior leitura.
        $piso = collect([98, 95, 90, 80, 50])->first(fn ($p) => min($lidos) >= $p, 0);

        return ['valores' => $v, 'horas' => $h, 'piso' => $piso, 'agora' => end($lidos), 'media' => $ok / $total * 100,
            'minutosFora' => (int) round(($total - $ok) * config('sj.intervalo_status') / 60)];
    }

    /** Atrasados ou com falha por empresa; nulo quando a empresa não tem backup acompanhado. */
    public function backups(): Collection
    {
        return $this->e->em(Backup::valendo()->whereNotNull('cliente_id'))->get()->groupBy('cliente_id')->map(fn ($l) => $l->filter(fn ($b) => $b->selo()[0] === 'critica')->count());
    }

    /** Roteadores com links lidos, cada link com o uso de 24 horas. */
    public function internet(?int $so = null): Collection
    {
        $ini = intdiv(now()->timestamp, 600) * 600 - 143 * 600;

        return $this->lidos()->whereIn('tipo', Dispositivo::BORDA)->when($so, fn ($l) => $l->where('id', $so))->filter(fn ($d) => $d->dados_em)->map(function (Dispositivo $d) use ($ini) {
            $de = now()->setTimestamp($ini);
            $por = DB::table('trafego_links')->where('dispositivo_id', $d->id)->where('inicio', '>=', $de)->where('amostras', '>', 0)->get()->groupBy('link');
            $ls = collect($d->dados['links'] ?? []);
            $geral = null;
            if ($por->isEmpty()) {
                // Firewall, ou roteador que ainda não mandou depois da atualização: só a interface principal.
                $geral = DB::table('trafego')->where('dispositivo_id', $d->id)->where('inicio', '>=', $de)->where('amostras', '>', 0)->get();
            }
            $serie = function ($x) use ($ini) {
                $x = collect($x)->keyBy(fn ($y) => strtotime($y->inicio));

                return array_map(fn ($i) => isset($x[$ini + $i * 600]) ? round($x[$ini + $i * 600]->rx / $x[$ini + $i * 600]->amostras / 1e6, 1) : null, range(0, 143));
            };
            $mont = function ($l, $s) use ($d) {
                $vel = $d->link_vel[$l['id'] ?? ''] ?? null;
                $max = $vel['down'] ?? ((! empty($l['principal']) && $d->link_down) ? $d->link_down : null);
                $lido = array_filter($s, fn ($x) => $x !== null);
                $fresco = $s[143] ?? $s[142] ?? null;

                // "FIBRA (ether2)" vira "FIBRA": a porta só interessa na página do roteador.
                $nome = preg_replace('/^(.+) \([^()]+\)$/', '$1', $l['nome'] ?? 'Internet');

                return ['nome' => $nome, 'ok' => ! empty($l['ok']), 'uso' => ! empty($l['uso']), 'contratado' => $max, 'valores' => $lido ? $s : null, 'agora' => $fresco,
                    'topo' => max(1, $max ?? 0, $lido ? ceil(max($lido) * 1.1) : 0)];
            };
            $links = $ls->map(fn ($l) => $mont($l, $serie($geral !== null ? (! empty($l['uso']) ? $geral : []) : ($por[$l['id']] ?? []))));
            if ($links->isEmpty() && $geral && $geral->isNotEmpty()) {
                $links = collect([$mont(['nome' => $d->interface_principal ?: 'Interface mais usada', 'ok' => true, 'uso' => true, 'principal' => true], $serie($geral))]);
            }

            return ['d' => $d, 'links' => $links->sortByDesc('uso')->values()];
        })->filter(fn ($x) => $x['links']->isNotEmpty())->values();
    }

    /** Resposta do provedor: só existe quando o link foi cadastrado como equipamento. */
    public function provedor(): ?int
    {
        $d = $this->lidos()->where('tipo', 'link')->first(fn ($x) => $x->situacao() === 'online' && $x->resposta_ms !== null);

        return $d ? (int) round($d->resposta_ms) : null;
    }

    public function servidores(int $n = 4): Collection
    {
        return $this->p->maquinas($this->e)->where('tipo', 'servidor')->sortByDesc(fn ($m) => $m->online() ? max(array_map('floatval', array_intersect_key($m->atual ?? [], ['cpu' => 1, 'memoria' => 1, 'disco' => 1])) ?: [0]) : 1000)->take($n)->values();
    }

    /** [[nome, %]] do servidor; vazio se ele não estiver falando com o painel. */
    public static function uso(Maquina $m): array
    {
        if (! $m->online()) {
            return [];
        }
        $a = $m->atual ?? [];
        $r = [];
        foreach (['cpu' => 'Processador', 'memoria' => 'Memória'] as $k => $n) {
            if (isset($a[$k])) {
                $r[] = [$n, (int) round($a[$k])];
            }
        }
        $ds = collect($a['discos'] ?? [])->filter(fn ($x) => is_array($x) && isset($x['uso']))->map(fn ($x) => ['Disco '.($x['nome'] ?? ''), (int) round($x['uso'])])->sortByDesc(1)->take(3)->values()->all();

        return [...$r, ...($ds ?: (isset($a['disco']) ? [['Disco', (int) round($a['disco'])]] : []))];
    }

    public function recentes(int $n, bool $soAbertos = false): Collection
    {
        return $this->e->em(Incidente::with('cliente', 'unidade', 'maquina.cliente', 'maquina.unidade', 'dispositivo.cliente', 'dispositivo.unidade'))
            ->when($soAbertos, fn ($q) => $q->whereNull('resolvido_em')->orderByRaw(Incidente::ORDEM))->latest('aberto_em')->latest('id')->limit($n)->get();
    }

    public function seguranca(Paises $paises): array
    {
        $ev = fn () => $this->e->em(Evento::query());
        $hoje = today();
        $dia = now()->subDay();
        $soma = fn ($q) => (int) $q->sum('quantidade');
        $tent = fn () => $ev()->whereIn('tipo', ['login_falha', 'varredura', 'bloqueio']);

        // Por hora, em duas séries.
        $fim = intdiv(now()->timestamp, 3600) * 3600;
        $ini = $fim - 23 * 3600;
        $hora = ['login_falha' => array_fill(0, 24, 0), 'varredura' => array_fill(0, 24, 0)];
        foreach ($tent()->where('ocorrido_em', '>=', now()->setTimestamp($ini))->get(['tipo', 'quantidade', 'ocorrido_em']) as $x) {
            $i = intdiv($x->ocorrido_em->timestamp - $ini, 3600);
            if ($i >= 0 && $i < 24) {
                $hora[$x->tipo === 'login_falha' ? 'login_falha' : 'varredura'][$i] += $x->quantidade;
            }
        }
        $bloq = $this->e->em(Protecao::query())->where('tipo', 'bloquear_ip')->whereIn('estado', ['ativa', 'mantida'])->where(fn ($q) => $q->whereNull('expira_em')->orWhere('expira_em', '>', now()))->pluck('valor')->unique();
        $pais = function ($ip) use ($paises) {
            if (! $ip) {
                return null;
            }

            return ! Sonda::publico($ip) ? 'Rede interna' : (($s = $paises->de($ip)) ? Paises::nome($s) : 'Desconhecido');
        };
        $orig = $tent()->where('ocorrido_em', '>=', $dia)->whereNotNull('ip')->groupBy('ip')->selectRaw('ip, sum(quantidade) as n')->orderByDesc('n')->limit(500)->get()
            ->groupBy(fn ($x) => $pais($x->ip))->map(fn ($l) => (int) $l->sum('n'))->sortDesc();
        $tipos = $ev()->whereIn('tipo', [...self::ATAQUES, 'log_apagado', 'admin_adicionado', 'servico_instalado', 'wazuh'])->where('ocorrido_em', '>=', now()->subDays(7))->groupBy('tipo')->selectRaw('tipo, sum(quantidade) as n')->orderByDesc('n')->pluck('n', 'tipo');
        $tipos = $tipos->take(4)->mapWithKeys(fn ($n, $t) => [Evento::TIPOS[$t] ?? $t => (int) $n])->all() + (($r = (int) $tipos->slice(4)->sum()) ? ['Outros' => $r] : []);

        return [
            'alertas' => $this->e->em(Incidente::where('categoria', 'seguranca'))->where('aberto_em', '>=', $hoje)->count(),
            'abertos' => $this->e->em(Incidente::where('categoria', 'seguranca')->whereNull('resolvido_em'))->count(),
            'graves' => $this->e->em(Incidente::where('categoria', 'seguranca')->whereNull('resolvido_em')->where('severidade', 'critica'))->count(),
            'tentativas' => $soma($tent()->where('ocorrido_em', '>=', $hoje)), 'ontem' => $soma($tent()->where('ocorrido_em', '>=', $hoje->copy()->subDay())->where('ocorrido_em', '<', $hoje)),
            'bloqueados' => $bloq->count(), 'acessos' => $soma($ev()->where('tipo', 'login_ok')->where('ocorrido_em', '>=', $hoje)),
            'ameacas' => $soma($ev()->whereIn('tipo', ['ameaca', 'ransomware'])->where('ocorrido_em', '>=', $hoje)),
            'horas' => array_map(fn ($i) => date('H:i', $ini + $i * 3600), range(0, 23)), 'porHora' => $hora, 'tipos' => $tipos, 'paises' => $orig,
            'ultimos' => $ev()->with('cliente', 'maquina.unidade', 'dispositivo.unidade')->whereIn('tipo', self::ATAQUES)->latest('ocorrido_em')->latest('id')->limit(5)->get()
                ->map(fn ($x) => ['em' => $x->ocorrido_em, 'tipo' => Evento::TIPOS[$x->tipo], 'de' => $pais($x->ip) ?? '—', 'alvo' => collect([$x->maquina?->unidade?->nome ?? $x->dispositivo?->unidade?->nome ?? $x->cliente?->nome, $x->maquina?->titulo() ?? $x->dispositivo?->nome])->filter()->join(' · '), 'vezes' => $x->quantidade, 'bloqueado' => $x->ip && $bloq->contains($x->ip)])->all(),
        ];
    }

    /** Uma empresa para o mapa; com várias, a vez muda a cada volta da tela. */
    public function mapa(int $vez = 0): ?array
    {
        $l = $this->clientes()->filter(fn ($c) => $c->unidades->isNotEmpty())->values();
        // TV de uma filial não mostra as outras.
        if ($l->isEmpty() || $this->e->unidade) {
            return null;
        }
        /** @var Cliente $c */
        $c = $l[$vez % $l->count()];
        $central = $c->unidades->firstWhere('central', true) ?? $c->unidades->first();

        return ['cliente' => $c, 'central' => $central, 'filhas' => $c->unidades->reject(fn ($u) => $u->id === $central->id)->values()];
    }
}

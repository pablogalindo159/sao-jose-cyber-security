<?php

namespace App\Services;

use App\Models\Ajuste;
use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\DnsServidor;
use App\Models\Evento;
use App\Models\Incidente;
use App\Models\Manutencao;
use App\Models\Maquina;
use App\Models\Vizinho;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Transforma leituras em incidentes: abre com tolerância, resolve sozinho quando normaliza. */
class Avaliador
{
    private const ROTULOS = ['cpu' => 'Processador', 'memoria' => 'Memória', 'disco' => 'Disco'];

    private const ENERGIA = 'Queda de energia no local';

    public function __construct(private Notificador $avisos) {}

    /** Atualiza os contadores em $m (quem chama salva) e abre ou resolve incidentes. */
    public function leitura(Maquina $m, array $valores): void
    {
        $cont = $m->contadores ?? [];
        foreach (config('sj.limites') as $tipo => $lim) {
            $v = $valores[$tipo];
            if ($v >= $lim['abre']) {
                $cont[$tipo] = min(($cont[$tipo] ?? 0) + 1, $lim['leituras']);
                if ($cont[$tipo] >= $lim['leituras']) {
                    $critico = isset($lim['critico']) && $v >= $lim['critico'];
                    $this->abrir($m, $tipo, $critico ? 'critica' : 'media', self::ROTULOS[$tipo].' em '.round($v).'%');
                }
            } else {
                $cont[$tipo] = 0;
                if ($v < $lim['fecha']) {
                    $this->resolver($m, $tipo);
                }
            }
        }
        $m->contadores = $cont;
        $this->resolver($m, 'offline');
    }

    public function servicos(Maquina $m, array $servicos): void
    {
        $cont = $m->contadores ?? [];
        $vigiados = $m->servicos_vigiados ?? [];
        foreach ($servicos as $s) {
            if (! in_array($s['nome'], $vigiados, true)) {
                continue;
            }
            $k = 's:'.substr(sha1($s['nome']), 0, 10);
            $cont[$k] = $s['ativo'] ? 0 : min(($cont[$k] ?? 0) + 1, 3);
            if ($s['ativo']) {
                $this->resolver($m, $k);
            } elseif ($cont[$k] >= 2) {
                $this->abrir($m, $k, 'alta', "Serviço parado: {$s['nome']}");
            }
        }
        $m->contadores = $cont;
    }

    public function seguranca(Maquina $m, array $s): void
    {
        // null = o app não conseguiu ler; não abre nem fecha nada.
        foreach (['antivirus' => ['critica', 'Antivírus desligado'], 'firewall' => ['alta', 'Firewall desligado']] as $tipo => [$sev, $titulo]) {
            $v = $s[$tipo] ?? null;
            if ($v === false) {
                $this->abrir($m, $tipo, $sev, $titulo);
            } elseif ($v === true) {
                $this->resolver($m, $tipo);
            }
        }
    }

    /** Grava o que o verificador informou. Só aceita dispositivos ligados àquela máquina. */
    public function dispositivos(Maquina $m, array $testes): void
    {
        $meus = $m->dispositivos()->get()->keyBy('id');
        $inicio = $this->faixa();
        $vistos = [];
        foreach (array_column($testes, null, 'id') as $id => $t) {
            if (! $d = $meus->get($id)) {
                continue;
            }
            $ok = (bool) $t['ok'];
            $d->fill([
                'verificado_em' => now(), 'falhas' => $ok ? 0 : min($d->falhas + 1, 1000000),
                'resposta_ms' => $ok ? ($t['ms'] ?? null) : null, 'respondeu_em' => $ok ? now() : $d->respondeu_em,
            ])->save();
            $perda = $t['perda'] ?? null;
            $d->fill(['perda' => $perda, 'perdas_seguidas' => $ok && $perda !== null && $perda >= config('sj.perda_alta') ? min($d->perdas_seguidas + 1, 200) : 0])->save();
            $faixa = ['dispositivo_id' => $d->id, 'inicio' => $inicio];
            DB::table('disponibilidade')->insertOrIgnore($faixa);
            DB::table('disponibilidade')->where($faixa)->incrementEach([
                'total' => 1, 'ok' => (int) $ok, 'soma_ms' => $ok ? (int) ($t['ms'] ?? 0) : 0, 'com_ms' => (int) $ok, 'soma_perda' => (int) $perda, 'com_perda' => (int) ($perda !== null),
            ]);
            if ($d->perdas_seguidas >= 5) {
                $this->abrir($d, 'perda', 'media', "Perda de pacotes em $perda%");
            } elseif ($ok && $perda === 0) {
                $this->resolver($d, 'perda');
            }
            $vistos[] = $d;
        }
        foreach (collect($vistos)->groupBy(fn ($d) => (int) $d->unidade_id) as $u => $l) {
            $this->quedas($m, $u, $l);
        }
    }

    /** Três ou mais equipamentos do mesmo local parados juntos viram um incidente só. */
    private function quedas(Maquina $m, int $u, $l): void
    {
        $chave = "eq:{$m->id}:$u";
        $fora = $l->filter(fn ($d) => $d->falhas > 0);
        $fora->count() < $l->count() && $l->diff($fora)->each(fn ($d) => $this->resolver($d, 'offline'));
        $mortos = $fora->filter(fn ($d) => $d->falhas >= Dispositivo::FALHAS);
        if ($l->count() >= 3 && $fora->count() === $l->count()) {
            // Com as máquinas do local também sem contato, o aviso de queda do local já cobre isto.
            $pcs = Maquina::emUso()->where('cliente_id', $m->cliente_id)->where('unidade_id', $u ?: null)->whereNotNull('visto_em');
            if ($mortos->isEmpty() || ($u && (clone $pcs)->exists() && ! $pcs->where('visto_em', '>', now()->subMinutes(2))->exists())) {
                return;
            }
            $onde = $l->first()->unidade?->nome ?? $m->cliente->nome;
            $this->abrirChave($chave, ['cliente_id' => $m->cliente_id], 'local_eq', $l->contains(fn ($d) => in_array($d->tipo, Dispositivo::DERRUBA, true)) ? 'critica' : 'alta', "Nenhum equipamento responde em $onde ({$l->count()})", 'monitoramento', $u ?: null);

            return;
        }
        if (Incidente::where('chave_aberta', $chave)->exists()) {
            $this->resolverChave($chave);
            Cache::put("voltou:$chave", 1, now()->addMinutes(3));
        }
        if (Cache::has("voltou:$chave")) {
            return;
        }
        foreach ($mortos as $d) {
            [$nome, , $sev] = Dispositivo::TIPOS[$d->tipo];
            $this->abrir($d, 'offline', $sev, "$nome sem resposta");
        }
    }

    /** Leitura detalhada das integrações (MikroTik, OPNsense, SNMP, gravadores, sites). */
    public function detalhes(Maquina $m, array $lista): void
    {
        $meus = $m->dispositivos()->whereNotNull('integracao')->get()->keyBy('id');
        foreach ($lista as $x) {
            if (! $d = $meus->get($x['id'])) {
                continue;
            }
            if (! empty($x['cert']) && ! $d->cert_fixado && empty($x['erro'])) {
                $d->cert_fixado = strtolower($x['cert']);
            }
            // Com o modo direto trazendo os dados, só interessa a falha do app se ele já lia.
            if (empty($x['erro']) || $d->dados_app_em || $d->diretoAtrasado()) {
                $d->erro_integracao = $x['erro'] ?? null;
            }
            if (is_array($x['dados'] ?? null) && empty($x['erro'])) {
                $d->dados_app_em = now();
                $this->receberDados($d, $x['dados']);
            }
            $d->save();
        }
    }

    /** Uma leitura detalhada, venha do app ou do próprio roteador. Quem chama salva. */
    public function receberDados(Dispositivo $d, array $dados): void
    {
        $dados = $this->limpar($dados);
        $antes = $d->dados ?? [];
        $d->fill(['dados' => $dados, 'dados_em' => now()]);
        $this->trafego($d, $dados['interfaces'] ?? []);
        $this->avaliarDados($d, $dados);
        $this->vigiados($d, $dados);
        $this->vpn($d, $dados);
        $this->links($d, $dados, $antes);
        $this->trafegoLinks($d, $dados);
    }

    /** Corta textos longos e descarta estruturas inesperadas vindas de fora. */
    private function limpar(array $dados, int $nivel = 0): array
    {
        $r = [];
        foreach (array_slice($dados, 0, 1000, true) as $k => $v) {
            if (is_array($v)) {
                if ($nivel < 3) {
                    $r[$k] = $this->limpar($v, $nivel + 1);
                }
            } elseif (is_string($v)) {
                $r[$k] = mb_substr($v, 0, 300);
            } elseif (is_scalar($v) || $v === null) {
                $r[$k] = $v;
            }
        }

        return $r;
    }

    private function trafego(Dispositivo $d, array $ifs): void
    {
        $i = collect($ifs)->firstWhere('nome', $d->interface_principal)
            ?? collect($ifs)->sortByDesc(fn ($x) => ($x['rx'] ?? 0) + ($x['tx'] ?? 0))->first();
        if (! $i || ! empty($i['nova'])) {
            return;
        }
        $faixa = ['dispositivo_id' => $d->id, 'inicio' => $this->faixa()];
        DB::table('trafego')->insertOrIgnore($faixa);
        DB::table('trafego')->where($faixa)->incrementEach(['rx' => (float) ($i['rx_bps'] ?? 0), 'tx' => (float) ($i['tx_bps'] ?? 0), 'amostras' => 1]);
    }

    /** No MikroTik o link tem o nome da interface: dá para medir cada um, não só o principal. */
    private function trafegoLinks(Dispositivo $d, array $x): void
    {
        $ifs = collect($x['interfaces'] ?? [])->keyBy('nome');
        foreach ($d->integracao === 'routeros' ? array_slice($x['links'] ?? [], 0, 8) : [] as $l) {
            $i = $ifs->get($l['id'] ?? '');
            if (! $i || ! empty($i['nova'])) {
                continue;
            }
            $faixa = ['dispositivo_id' => $d->id, 'link' => mb_substr($l['id'], 0, 60), 'inicio' => $this->faixa()];
            DB::table('trafego_links')->insertOrIgnore($faixa);
            DB::table('trafego_links')->where($faixa)->incrementEach(['rx' => (float) ($i['rx_bps'] ?? 0), 'tx' => (float) ($i['tx_bps'] ?? 0), 'amostras' => 1]);
        }
    }

    private function avaliarDados(Dispositivo $d, array $x): void
    {
        if (isset($x['hd_ok'])) {
            $x['hd_ok'] ? $this->resolver($d, 'hd') : $this->abrir($d, 'hd', 'alta', 'HD do gravador com problema');
        }
        if (isset($x['cert_dias'])) {
            $dias = (int) $x['cert_dias'];
            if ($dias <= config('sj.dias_aviso_certificado')) {
                $this->abrir($d, 'cert', $dias <= 3 ? 'critica' : 'alta', $dias < 0 ? 'Certificado vencido' : "Certificado vence em $dias dia(s)");
            } else {
                $this->resolver($d, 'cert');
            }
        }
        if (array_key_exists('nobreak', $x) || isset(($d->getOriginal('dados') ?? [])['nobreak'])) {
            $this->nobreak($d, $x['nobreak'] ?? null);
        }
        if (! empty($x['suprimentos'])) {
            $baixo = collect($x['suprimentos'])->filter(fn ($s) => ($s['pct'] ?? 100) <= 10);
            $baixo->isEmpty() ? $this->resolver($d, 'toner') : $this->abrir($d, 'toner', 'baixa', 'Suprimento acabando: '.mb_substr($baixo->pluck('nome')->join(', '), 0, 150));
        }
    }

    /** Links, túneis e certificados de firewall: vigiados sem precisar escolher. */
    private function vpn(Dispositivo $d, array $x): void
    {
        $cont = $d->contadores ?? [];
        $k = fn ($p, $n) => $p.substr(sha1((string) $n), 0, 10);
        $vistos = [];
        foreach ($x['gateways'] ?? [] as $g) {
            $vistos[] = $c = $k('gw:', $g['nome']);
            $this->contar($d, $cont, $c, ! empty($g['ok']), 'alta', "Link fora do ar: {$g['nome']}");
        }
        foreach ($x['ovpn'] ?? [] as $t) {
            $vistos[] = $c = $k('ov:', $t['nome']);
            $this->contar($d, $cont, $c, ! empty($t['ativo']), 'alta', (($t['papel'] ?? '') === 'servidor' ? 'Servidor OpenVPN parado: ' : 'Túnel OpenVPN desconectado: ').$t['nome']);
        }
        foreach ($x['certificados'] ?? [] as $c) {
            $vistos[] = $ch = $k('cv:', $c['nome']);
            $dias = (int) $c['dias'];
            $cont[$ch] = $dias <= config('sj.dias_aviso_certificado') ? 1 : 0;
            $cont[$ch] ? $this->abrir($d, $ch, $dias <= 3 ? 'critica' : 'alta', "Certificado da VPN {$c['nome']} ".($dias < 0 ? 'venceu' : "vence em $dias dia(s)")) : $this->resolver($d, $ch);
        }
        // Apagado ou desativado no equipamento: não fica alerta esquecido.
        $some = ['gw' => isset($x['gateways']), 'ov' => ! empty($x['ovpn_lido']), 'cv' => ! empty($x['ovpn_lido'])];
        foreach (array_keys($cont) as $c) {
            if (($some[strtok((string) $c, ':')] ?? false) && ! in_array($c, $vistos, true)) {
                $this->resolver($d, $c);
                unset($cont[$c]);
            }
        }
        $d->contadores = $cont;
        if (! empty($x['ovpn_lido'])) {
            app(AcessosVpn::class)->registrar($d, $x['ovpn_usuarios'] ?? []);
        }
    }

    /** Qual link está em uso, qual caiu e quando o roteador passou para o reserva. */
    private function links(Dispositivo $d, array $x, array $antes): void
    {
        if (empty($x['links'])) {
            return;
        }
        $l = collect($x['links']);
        $uso = $l->where('uso', true);
        $pri = $l->firstWhere('principal', true);
        $dv = $x['desvio'] ?? [];
        $ev = fn ($t) => Evento::create(['cliente_id' => $d->cliente_id, 'dispositivo_id' => $d->id, 'tipo' => 'link', 'detalhe' => mb_substr($t, 0, 250), 'quantidade' => 1, 'ocorrido_em' => now()]);
        $era = collect($antes['links'] ?? [])->where('uso', true)->pluck('nome')->join(', ');
        $e = $uso->pluck('nome')->join(', ');
        if ($era !== '' && $e !== '' && $era !== $e) {
            $ev("Passou de $era para $e");
        }
        $foi = $antes['desvio'] ?? [];
        if (! empty($dv['excesso']) && ! empty($dv['agora']) !== ! empty($foi['agora'])) {
            $ev(! empty($dv['agora']) ? "Principal cheio: o que é pesado vai para {$dv['reserva']}" : 'Principal aliviou: desvio encerrado');
        }
        $cont = $d->contadores ?? [];
        $reserva = $pri && $uso->isNotEmpty() && ! $uso->contains('id', $pri['id']) && empty($dv['tudo']);
        $this->contar($d, $cont, 'linkres', ! $reserva, 'alta', 'Internet pelo link reserva: '.$e.'. Principal: '.($pri['nome'] ?? ''));
        // No OPNsense e no pfSense, a queda de cada link já vem pelos gateways.
        $vistos = [];
        if ($d->integracao === 'routeros') {
            foreach ($l as $i) {
                $vistos[] = $k = 'lk:'.substr(sha1($i['id']), 0, 10);
                $this->contar($d, $cont, $k, ! empty($i['ok']) || ($reserva && ! empty($i['principal'])), 'alta', "Link fora do ar: {$i['nome']}");
            }
            foreach (array_keys($cont) as $k) {
                if (str_starts_with((string) $k, 'lk:') && ! in_array($k, $vistos, true)) {
                    $this->resolver($d, $k);
                    unset($cont[$k]);
                }
            }
            // Link fora do ar já explica o desvio parado.
            $this->contar($d, $cont, 'desvio', empty($dv['parado']) || ! empty(collect($l)->firstWhere('id', $dv['reserva'] ?? '')) && empty(collect($l)->firstWhere('id', $dv['reserva'])['ok']), 'media', 'Desvio entre links parado: '.($dv['reserva'] ?? '').' sem internet');
        }
        $d->contadores = $cont;
    }

    /** Peers, serviços e canais que o técnico pediu para vigiar. */
    private function vigiados(Dispositivo $d, array $x): void
    {
        $cont = $d->contadores ?? [];
        $lista = $d->vigiados ?? [];
        $estados = collect($x['peers'] ?? [])->mapWithKeys(fn ($p) => [$p['nome'] => ['VPN desconectada', isset($p['handshake_ha']) && $p['handshake_ha'] <= 600]])
            ->merge(collect($x['servicos'] ?? [])->mapWithKeys(fn ($s) => [$s['nome'] => ['Serviço parado', (bool) $s['ativo']]]))
            ->merge(collect($x['interfaces'] ?? [])->mapWithKeys(fn ($i) => [$i['nome'] => ['Interface sem link', ! empty($i['ativa'])]]));
        foreach ($lista as $nome) {
            if (! isset($estados[$nome])) {
                continue;
            }
            [$rotulo, $ok] = $estados[$nome];
            $this->contar($d, $cont, 'v:'.substr(sha1($nome), 0, 10), $ok, 'alta', "$rotulo: $nome");
        }
        foreach ($x['canais'] ?? [] as $c) {
            $n = (int) $c['numero'];
            $this->contar($d, $cont, "c:$n", (bool) $c['ok'], 'media', "Câmera do canal $n sem vídeo");
            if (isset($c['gravando'])) {
                $this->contar($d, $cont, "g:$n", (bool) $c['gravando'], 'alta', "Canal $n sem gravação nas últimas 2 horas");
            }
        }
        $d->contadores = $cont;
    }

    /** Abre depois de duas leituras ruins seguidas; fecha na primeira boa. */
    private function contar(Maquina|Dispositivo $x, array &$cont, string $k, bool $ok, string $sev, string $titulo): void
    {
        $cont[$k] = $ok ? 0 : min(($cont[$k] ?? 0) + 1, 3);
        if ($ok) {
            $this->resolver($x, $k);
        } elseif ($cont[$k] >= 2) {
            $this->abrir($x, $k, $sev, $titulo);
        }
    }

    public function vms(Maquina $m, array $vms): void
    {
        $cont = $m->contadores ?? [];
        foreach ($vms as $v) {
            if (in_array($v['nome'], $m->vms_vigiadas ?? [], true)) {
                $this->contar($m, $cont, 'm:'.substr(sha1($v['nome']), 0, 10), $v['estado'] === 'Running', 'critica', "Máquina virtual desligada: {$v['nome']}");
            }
        }
        $m->contadores = $cont;
    }

    public function temperatura(Maquina $m, float $t): void
    {
        $l = config('sj.temperatura');
        if ($t >= $l['abre']) {
            $this->abrir($m, 'temp', 'alta', 'Temperatura em '.round($t).' °C');
        } elseif ($t < $l['fecha']) {
            $this->resolver($m, 'temp');
        }
    }

    /** Compara com o inventário anterior e registra o que mudou. */
    public function inventario(Maquina $m, array $novo): void
    {
        $velho = $m->inventario;
        if (! $velho) {
            return;
        }
        $ev = fn ($tipo, $det) => Evento::create(['cliente_id' => $m->cliente_id, 'maquina_id' => $m->id, 'tipo' => $tipo, 'detalhe' => mb_substr($det, 0, 250), 'quantidade' => 1, 'ocorrido_em' => now()]);
        $a = collect($velho['programas'] ?? [])->pluck('nome')->unique();
        $b = collect($novo['programas'] ?? [])->pluck('nome')->unique();
        // Lista vazia de um dos lados é falha de leitura, não remoção em massa.
        if ($a->isNotEmpty() && $b->isNotEmpty()) {
            $b->diff($a)->take(20)->each(fn ($p) => $ev('programa_novo', $p));
            $a->diff($b)->take(20)->each(fn ($p) => $ev('programa_removido', $p));
        }
        $gb = fn ($v) => round($v / 2 ** 30, 1);
        $x = (int) ($velho['memoria_total'] ?? 0);
        $y = (int) ($novo['memoria_total'] ?? 0);
        if ($x && $y && abs($x - $y) > 2 ** 29) {
            $ev('hardware', "Memória de {$gb($x)} GB para {$gb($y)} GB");
            if ($y < $x) {
                $this->abrir($m, 'ram:'.$y, 'media', "Memória diminuiu de {$gb($x)} GB para {$gb($y)} GB", 'seguranca');
            }
        }
    }

    /** O computador voltou e contou que tinha desligado sem ser pelo Windows. */
    public function queda(Maquina $m, ?array $q): void
    {
        if (! $q) {
            return;
        }
        $em = now()->setTimestamp((int) $q['em']);
        if ($em->isFuture() || $em->lt(now()->subDays(30))) {
            $em = now();
        }
        $hora = ($q['aprox'] ?? false ? 'antes de ' : '').$em->format('d/m H:i');
        $azul = ! empty($q['codigo']);
        $c = config('telaazul.'.($q['codigo'] ?? ''));
        $det = $azul ? $q['codigo'].($c ? " {$c[0]}. Comece por: {$c[1]}" : '') : (($q['botao'] ?? false) ? 'Botão de ligar segurado' : 'Queda de energia, travamento ou tomada');
        $tipo = $azul ? 'tela_azul' : 'desligou';
        if (Evento::where('maquina_id', $m->id)->where('tipo', $tipo)->where('ocorrido_em', $em)->exists()) {
            return;
        }
        Evento::create(['cliente_id' => $m->cliente_id, 'maquina_id' => $m->id, 'tipo' => $tipo, 'detalhe' => $det, 'quantidade' => 1, 'ocorrido_em' => $em]);

        // Vários do mesmo lugar ao mesmo tempo: foi a energia, não o computador.
        if (! $azul && ! ($q['botao'] ?? false)) {
            $juntas = Maquina::emUso()->where('cliente_id', $m->cliente_id)->where('unidade_id', $m->unidade_id)
                ->whereIn('id', Evento::where('tipo', 'desligou')->where('cliente_id', $m->cliente_id)->whereBetween('ocorrido_em', [$em->copy()->subMinutes(5), $em->copy()->addMinutes(5)])->select('maquina_id'))->get();
            if ($juntas->count() >= 2) {
                $k = 'energia:'.$m->cliente_id.':'.(int) $m->unidade_id;
                $t = 'Queda de energia em '.($m->unidade?->nome ?? $m->cliente->nome)." $hora ({$juntas->count()} computadores)";
                if (! $this->abrirChave($k, ['cliente_id' => $m->cliente_id], 'energia', $juntas->contains('tipo', 'servidor') ? 'alta' : 'media', $t, 'monitoramento', $m->unidade_id)) {
                    Incidente::where('chave_aberta', $k)->update(['titulo' => mb_substr($t, 0, 200)]);
                }
                // Não conta como defeito do computador.
                Evento::where('tipo', 'desligou')->whereIn('maquina_id', $juntas->pluck('id'))->whereBetween('ocorrido_em', [$em->copy()->subMinutes(5), $em->copy()->addMinutes(5)])->update(['detalhe' => self::ENERGIA]);
                Incidente::whereIn('maquina_id', $juntas->pluck('id'))->where('tipo', 'desligou')->whereNull('resolvido_em')->where('aberto_em', '>', now()->subHours(6))
                    ->update(['resolvido_em' => now(), 'chave_aberta' => null, 'nota' => 'Foi queda de energia no local.']);

                return;
            }
        }
        $n = Evento::where('maquina_id', $m->id)->whereIn('tipo', ['desligou', 'tela_azul'])->where('detalhe', '!=', self::ENERGIA)->where('ocorrido_em', '>=', now()->subWeek())->count();
        $srv = $m->tipo === 'servidor';
        if ($n >= 3) {
            $this->abrir($m, 'defeito', $srv ? 'critica' : 'alta', "Desligou sozinho ou deu tela azul $n vezes em 7 dias: verifique fonte, memória, disco e aquecimento");
            Incidente::where('chave_aberta', $this->chave($m, 'defeito'))->update(['titulo' => "Desligou sozinho ou deu tela azul $n vezes em 7 dias: verifique fonte, memória, disco e aquecimento"]);
        }
        $t = mb_substr($azul ? "Tela azul $hora: $det" : "Desligou sem aviso $hora: $det", 0, 200);
        if (! $this->abrir($m, $tipo, $azul || $srv ? 'alta' : 'media', $t)) {
            Incidente::where('chave_aberta', $this->chave($m, $tipo))->update(['titulo' => $t]);
        }
    }

    /** São avisos do que já passou: uma semana sem repetir e saem da lista. */
    public function encerrarQuedas(): void
    {
        foreach (Incidente::whereIn('tipo', ['desligou', 'tela_azul', 'defeito', 'energia'])->whereNull('resolvido_em')->where('aberto_em', '<', now()->subWeek())->get() as $i) {
            if (! $i->maquina_id || ! Evento::where('maquina_id', $i->maquina_id)->whereIn('tipo', ['desligou', 'tela_azul'])->where('ocorrido_em', '>', now()->subWeek())->exists()) {
                $i->update(['resolvido_em' => now(), 'chave_aberta' => null, 'nota' => 'Não se repetiu em 7 dias.']);
            }
        }
    }

    /** Disco físico dando sinal de que vai parar. */
    public function discos(Maquina $m, array $l): void
    {
        $vistos = [];
        foreach ($l as $d) {
            $k = 'hd:'.substr(sha1(($d['serie'] ?? '').'|'.$d['nome']), 0, 10);
            $vistos[] = $this->chave($m, $k);
            $antes = collect($m->inventario['discos_fisicos'] ?? [])->first(fn ($x) => $x['nome'] === $d['nome'] && ($x['serie'] ?? '') === ($d['serie'] ?? ''));
            $uso = $d['desgaste'] ?? null;
            [$sev, $t] = match (true) {
                ($d['situacao'] ?? '') === 'falha' => ['critica', 'vai falhar: copie os dados e troque'],
                ($d['situacao'] ?? '') === 'atencao' => ['alta', 'com sinal de defeito'],
                ($d['erros'] ?? 0) > 0 && $antes !== null && $d['erros'] > ($antes['erros'] ?? 0) => ['alta', "com erros de leitura aumentando ({$d['erros']})"],
                $uso !== null && $uso >= 90 => ['media', "com $uso% da vida útil usada"],
                default => [null, null],
            };
            if ($sev) {
                $this->abrir($m, $k, $sev, 'Disco '.mb_substr($d['nome'], 0, 80).' '.$t);
            } elseif (($d['situacao'] ?? '') === 'ok' && ! ($d['erros'] ?? 0)) {
                $this->resolver($m, $k);
            }
        }
        // Disco trocado: o alerta do antigo sai junto.
        if ($l) {
            Incidente::where('maquina_id', $m->id)->whereNull('resolvido_em')->where('tipo', 'like', 'hd:%')->whereNotIn('chave_aberta', $vistos)->pluck('chave_aberta')->each(fn ($k) => $this->resolverChave($k));
        }
    }

    public function atualizacoes(Maquina $m, ?array $a): void
    {
        if (! $a) {
            return;
        }
        ($a['seguranca'] ?? 0) > 0
            ? $this->abrir($m, 'upd', 'baixa', "{$a['seguranca']} atualização(ões) de segurança pendente(s)")
            : $this->resolver($m, 'upd');
    }

    public function eventos(Maquina $m, array $lista): void
    {
        $meus = $m->dispositivos()->pluck('id')->flip();
        foreach ($lista as $e) {
            $disp = ! empty($e['dispositivo']) && $meus->has($e['dispositivo']) ? $e['dispositivo'] : null;
            $this->registrarEvento($m->cliente_id, $disp ? null : $m->id, $disp, $e);
        }
    }

    public function registrarEvento(int $cliente, ?int $maquina, ?int $disp, array $e): void
    {
        $ev = Evento::create([
            'cliente_id' => $cliente, 'maquina_id' => $maquina, 'dispositivo_id' => $disp, 'tipo' => $e['tipo'], 'usuario' => ($e['usuario'] ?? '') ?: null,
            'ip' => ($e['ip'] ?? '') ?: null, 'detalhe' => ($e['detalhe'] ?? '') ?: null, 'quantidade' => $e['quantidade'] ?? 1, 'ocorrido_em' => now(),
        ]);
        $alvo = $maquina ? Maquina::find($maquina) : ($disp ? Dispositivo::find($disp) : Cliente::find($cliente));
        switch ($ev->tipo) {
            case 'login_falha':
                $this->forcaBruta($ev, $alvo);
                break;
            case 'login_ok':
                $antes = $ev->ip ? Evento::where('cliente_id', $cliente)->where('tipo', 'login_falha')->where('ip', $ev->ip)->where('ocorrido_em', '>=', now()->subHour())->sum('quantidade') : 0;
                if ($antes >= 5) {
                    $this->abrir($alvo, 'inv:'.substr(sha1($ev->ip), 0, 10), 'critica', "Acesso de {$ev->ip} após $antes senhas erradas", 'seguranca');
                }
                $this->acessoRemoto($alvo, (string) $ev->usuario, $ev->ip, now(), $ev->detalhe ?: 'Acesso remoto');
                break;
            case 'ransomware':
                $this->abrir($alvo, 'ransomware', 'critica', 'Sinal de ransomware: '.mb_substr((string) $ev->detalhe, 0, 150), 'seguranca');
                break;
            case 'acesso_local':
                // Por dez minutos a senha fixa não vale: o próximo acesso pelo painel a envia de novo.
                if ($maquina) {
                    Cache::put("senha_local:$maquina", true, now()->addMinutes(12));
                }
                break;
            case 'ransomware_desligou':
                $this->abrir($alvo, 'ransomware_off', 'critica', 'Computador desligado para parar a criptografia: '.mb_substr((string) $ev->detalhe, 0, 120), 'seguranca');
                break;
            case 'energia_desligou':
                $this->abrir($alvo, 'energia', 'critica', 'Desligado com segurança: '.mb_substr((string) $ev->detalhe, 0, 120));
                break;
            case 'energia_cancelou':
                $this->resolver($alvo, 'energia');
                break;
            case 'ameaca':
                $this->abrir($alvo, 'am:'.substr(sha1((string) $ev->detalhe), 0, 10), 'critica', 'Ameaça encontrada: '.mb_substr((string) $ev->detalhe, 0, 120), 'seguranca');
                break;
            case 'log_apagado':
                $this->abrir($alvo, 'log', 'critica', 'Registro de segurança do Windows foi apagado', 'seguranca');
                break;
            case 'varredura':
                // De fora é ruído comum da internet; de dentro, sinal de máquina comprometida.
                if ($ev->ip && ! filter_var($ev->ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                    $this->abrir($alvo, 'var:'.substr(sha1($ev->ip), 0, 10), 'alta', "Varredura de portas vinda de dentro da rede: {$ev->ip}", 'seguranca');
                }
                break;
            case 'admin_adicionado':
                $this->abrir($alvo, 'adm:'.$ev->id, 'alta', 'Novo administrador no computador', 'seguranca');
                break;
        }
    }

    /** Falta de energia e bateria ruim. Nulo: o nobreak não é mais lido. */
    public function nobreak(Maquina|Dispositivo $x, ?array $n): void
    {
        if (! $n || ! $n['bateria']) {
            $this->resolver($x, 'nobreak');
        } else {
            $pct = $n['pct'] ?? null;
            $min = $n['minutos'] ?? null;
            $grave = ! empty($n['fraca']) || ($pct !== null && $pct <= 30);
            $this->abrir($x, 'nobreak', $grave ? 'critica' : 'alta', ($grave ? 'Nobreak quase sem bateria' : 'Faltou energia: nobreak na bateria').($pct !== null ? ", carga em $pct%" : '').($min !== null ? ", resta(m) $min min" : ''));
        }
        ! empty($n['trocar']) ? $this->abrir($x, 'nb_trocar', 'media', 'O nobreak pede troca da bateria') : $this->resolver($x, 'nb_trocar');
    }

    /** Alguém entrou de outro país, ou fora do horário combinado com o cliente. */
    public function acessoRemoto(Maquina|Dispositivo|Cliente $alvo, string $usuario, ?string $ip, \DateTimeInterface $quando, string $por): void
    {
        $c = $alvo instanceof Cliente ? $alvo : $alvo->cliente;
        $livres = array_map('mb_strtolower', $c->acesso_livres ?? []);
        if (! $c->acesso_avisar || in_array(mb_strtolower($usuario), $livres, true) || ($ip && in_array(mb_strtolower($ip), $livres, true))) {
            return;
        }
        $quando = \Illuminate\Support\Carbon::instance($quando)->setTimezone(config('app.timezone'));
        $quem = ($usuario !== '' ? $usuario : 'usuário desconhecido').($ip ? " ($ip)" : '');
        $k = substr(sha1(mb_strtolower($usuario).'|'.$ip), 0, 10);
        $pais = app(Paises::class)->de($ip);
        if ($pais && $pais !== 'BR') {
            $this->abrir($alvo, "pais:$k", 'critica', "$por de outro país (".Paises::nome($pais)."): $quem", 'seguranca');
        }
        $h = $quando->format('H:i');
        [$i, $f] = [$c->acesso_ini, $c->acesso_fim];
        $dentro = $i <= $f ? $h >= $i && $h <= $f : $h >= $i || $h <= $f;
        if (! $dentro || (! $c->acesso_fds && $quando->isWeekend())) {
            $this->abrir($alvo, "hora:$k", $ip && Sonda::publico($ip) ? 'alta' : 'media', "$por fora do horário, às $h: $quem", 'seguranca');
        }
    }

    /** Correlaciona: muitas falhas de um IP, ou o mesmo IP em mais de um equipamento do cliente. */
    private function forcaBruta(Evento $ev, Maquina|Dispositivo|Cliente $alvo): void
    {
        $q = Evento::where('cliente_id', $ev->cliente_id)->where('tipo', 'login_falha')->where('ocorrido_em', '>=', now()->subMinutes(15))
            ->when($ev->ip, fn ($q) => $q->where('ip', $ev->ip), fn ($q) => $q->whereNull('ip')->where('maquina_id', $ev->maquina_id));
        $total = (int) (clone $q)->sum('quantidade');
        if ($total < config('sj.tentativas_login')) {
            return;
        }
        $onde = (clone $q)->get(['maquina_id', 'dispositivo_id'])->unique(fn ($x) => $x->maquina_id.'/'.$x->dispositivo_id)->count();
        $quem = $ev->ip ? " de {$ev->ip}" : '';
        $k = 'fb:'.substr(sha1((string) $ev->ip), 0, 10);
        if ($onde > 1) {
            $this->abrir(Cliente::find($ev->cliente_id), $k, 'critica', "Ataque de senha$quem em $onde equipamentos", 'seguranca');
        } else {
            $this->abrir($alvo, $k, 'alta', "$total tentativas de senha$quem", 'seguranca');
        }
        $c = Cliente::find($ev->cliente_id);
        app(Resposta::class)->ataqueDeSenha($c, $alvo, $ev->ip, "$total tentativas de senha em 15 minutos", Incidente::where('chave_aberta', $this->chave($onde > 1 ? $c : $alvo, $k))->first());
    }

    public function vizinhos(Maquina $m, array $lista): void
    {
        if (! $lista) {
            return;
        }
        $c = $m->cliente;
        if (! $c->rede_desde) {
            $c->forceFill(['rede_desde' => now()])->save();
        }
        // Nas primeiras 48 h o sistema aprende o que já existe na rede.
        $aprendendo = $c->rede_desde->gt(now()->subHours(48));
        $nomes = $m->dispositivos()->whereNotNull('dados')->get()->flatMap(fn ($d) => $d->dados['dhcp'] ?? [])->pluck('nome', 'mac');
        foreach ($lista as $v) {
            $mac = strtolower($v['mac']);
            $x = Vizinho::firstOrNew(['cliente_id' => $c->id, 'mac' => $mac]);
            $novo = ! $x->exists;
            $x->fill(['ip' => $v['ip'], 'visto_em' => now(), 'nome' => $x->nome ?: ($nomes[$mac] ?? null)]);
            if ($novo) {
                $x->fill(['primeiro_em' => now(), 'conhecido' => $aprendendo]);
            }
            $x->save();
            // Celular com MAC aleatório aparece na lista, mas não gera alerta.
            if ($novo && ! $aprendendo && ! $x->aleatorio()) {
                Evento::create(['cliente_id' => $c->id, 'maquina_id' => $m->id, 'tipo' => 'dispositivo_novo', 'ip' => $v['ip'], 'detalhe' => trim($mac.' '.$x->nome), 'quantidade' => 1, 'ocorrido_em' => now()]);
                $this->abrir($c, 'viz:'.$x->id, 'baixa', 'Dispositivo desconhecido na rede: '.($x->nome ?: $v['ip']), 'seguranca');
            }
        }
    }

    private function faixa()
    {
        return now()->setTimestamp(intdiv(now()->timestamp, 600) * 600);
    }

    private function chave(Maquina|Dispositivo|Cliente $x, string $tipo): string
    {
        return ($x instanceof Dispositivo ? 'd' : ($x instanceof Cliente ? 'c' : '')).$x->id.':'.$tipo;
    }

    /** DNS parado deixa a rede sem bloqueio, ou sem internet se não houver reserva. */
    public function dns(Maquina $m, DnsServidor $s, ?array $e): void
    {
        if (! $e) {
            return;
        }
        if ($s->porPc()) {
            $n = $e['ok'] ? 0 : min(($m->dns_estado['falhas'] ?? 0) + 1, 100);
            $m->forceFill(['dns_estado' => $e + ['falhas' => $n], 'dns_estado_em' => now()])->save();
            if ($e['ok']) {
                $this->resolver($m, 'dns');
            } elseif ($n >= 5) {
                $this->abrir($m, 'dns', 'media', 'Bloqueio de sites com problema: '.($e['erro'] ?? 'erro não informado'), 'rede');
            }

            return;
        }
        $s->falhas = $e['ok'] ? 0 : min($s->falhas + 1, 100);
        $s->fill(['estado' => $e, 'estado_em' => now()])->save();
        if ($e['ok']) {
            $this->resolver($m, 'dns');
        } elseif ($s->falhas >= 5) {
            $this->abrir($m, 'dns', 'alta', 'Bloqueio de sites com problema: '.($e['erro'] ?? 'erro não informado'), 'rede');
        }
    }

    /** Uma máquina parada é um incidente. Todas da unidade juntas é queda de internet ou energia: um só para o local. */
    public function verificarOffline(): int
    {
        $n = 0;
        $lim = now()->subMinutes(config('sj.minutos_offline'));
        $locais = [];
        $todas = Maquina::emUso()->whereNotNull('visto_em')->with('cliente', 'unidade')->get(['id', 'cliente_id', 'unidade_id', 'nome', 'apelido', 'tipo', 'visto_em', 'avisar_offline'])
            ->whereNotIn('id', Manutencao::valendo()->whereNotNull('maquina_id')->pluck('maquina_id'));
        foreach ($todas->groupBy(fn ($m) => $m->cliente_id.':'.(int) $m->unidade_id) as $k => $l) {
            $fora = $l->filter(fn ($m) => $m->avisar_offline && $m->visto_em->lte($lim));
            if ($fora->isEmpty()) {
                continue;
            }
            $ult = $l->max('visto_em');
            if ($ult->lte($lim)) {
                // Nenhuma responde. As que sumiram no mesmo momento caíram pela mesma causa.
                $juntas = $l->filter(fn ($m) => $m->visto_em->gte($ult->copy()->subMinutes(3)));
                if ($juntas->count() >= 2 && $juntas->contains('avisar_offline', true)) {
                    $m = $juntas->first();
                    $locais[] = $chave = "local:$k";
                    $n += (int) $this->abrirChave($chave, ['cliente_id' => $m->cliente_id], 'local', $juntas->contains('tipo', 'servidor') ? 'critica' : 'media',
                        ($m->unidade?->nome ?? $m->cliente->nome).' sem internet ou sem energia desde '.$ult->format('d/m H:i')." ({$juntas->count()} computadores)", 'monitoramento', $m->unidade_id);
                    $fora = $fora->diff($juntas);
                }
            } elseif (Incidente::where('chave_aberta', "local:$k")->exists() || Cache::has("voltou:$k")) {
                // Acabou de voltar: as outras ainda estão reconectando.
                Cache::add("voltou:$k", 1, now()->addMinutes(5));

                continue;
            } elseif ($ult->lte(now()->subMinutes(2))) {
                // As outras também parecem ter parado. Espera para saber se é o local inteiro.
                continue;
            }
            foreach ($fora as $m) {
                $n += (int) $this->abrir($m, 'offline', $m->tipo === 'servidor' || DnsServidor::where('maquina_id', $m->id)->where('ativo', true)->exists() ? 'critica' : 'media', 'Sem contato desde '.$m->visto_em->format('d/m H:i'));
            }
        }
        Incidente::where('tipo', 'local')->whereNull('resolvido_em')->whereNotIn('chave_aberta', $locais)->pluck('chave_aberta')->each(fn ($k) => $this->resolverChave($k));

        return $n;
    }

    public function abrir(Maquina|Dispositivo|Cliente $m, string $tipo, string $sev, string $titulo, string $categoria = 'monitoramento'): bool
    {
        $campo = match (true) {
            $m instanceof Maquina => ['maquina_id' => $m->id, 'cliente_id' => $m->cliente_id],
            $m instanceof Dispositivo => ['dispositivo_id' => $m->id, 'cliente_id' => $m->cliente_id],
            default => ['cliente_id' => $m->id],
        };

        return $this->abrirChave($this->chave($m, $tipo), $campo, $tipo, $sev, $titulo, $categoria);
    }

    public function abrirChave(string $chave, array $campo, string $tipo, string $sev, string $titulo, string $categoria, ?int $unidade = null): bool
    {
        // Em manutenção não abre. Se o problema continuar no fim dela, a próxima leitura abre.
        if ($categoria !== 'seguranca' && Manutencao::de($campo + ($unidade ? ['unidade_id' => $unidade] : []))) {
            return false;
        }
        $novo = Incidente::insertOrIgnore($campo + [
            'unidade_id' => $unidade,
            'tipo' => mb_substr($tipo, 0, 30), 'severidade' => $sev, 'titulo' => mb_substr($titulo, 0, 200), 'categoria' => $categoria,
            'chave_aberta' => $chave, 'aberto_em' => now(), 'prazo_em' => now()->addHours((int) Ajuste::ler('sla_'.$sev)), 'created_at' => now(), 'updated_at' => now(),
        ]) > 0;
        $i = Incidente::where('chave_aberta', $chave)->first();
        $agravou = ! $novo && $i && $sev === 'critica' && $i->severidade !== 'critica';
        if ($agravou) {
            $i->update(['severidade' => 'critica', 'titulo' => mb_substr($titulo, 0, 200), 'prazo_em' => min($i->prazo_em ?? now()->addYear(), now()->addHours((int) Ajuste::ler('sla_critica')))]);
        }
        if ($i && ($novo || $agravou)) {
            $this->avisos->abertura($i);
        }

        return $novo;
    }

    /** Registro de arquivos parado: ninguém pode descobrir isso só no dia em que precisar. */
    public function arquivos(Maquina $m): void
    {
        if ($m->pastas_registradas && ($m->arquivos_estado['ok'] ?? true) === false) {
            $this->abrir($m, 'arqreg', 'media', 'Registro de arquivos com problema: '.($m->arquivos_estado['erro'] ?? ''), 'seguranca');
        } else {
            $this->resolver($m, 'arqreg');
        }
    }

    public function resolver(Maquina|Dispositivo|Cliente $m, string $tipo): void
    {
        $this->resolverChave($this->chave($m, $tipo));
    }

    public function resolverChave(string $chave): void
    {
        if ($i = Incidente::where('chave_aberta', $chave)->first()) {
            $i->update(['resolvido_em' => now(), 'chave_aberta' => null, 'nota' => 'Normalizado automaticamente.']);
            $this->avisos->resolucao($i);
        }
    }
}

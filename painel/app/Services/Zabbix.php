<?php

namespace App\Services;

use App\Models\Ajuste;
use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\Maquina;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Motor de análise. O painel cadastra tudo no Zabbix e entrega as leituras que o app já coletou.
 * O Zabbix guarda o histórico longo e procura o que foge do normal; os alertas voltam pelo Conectores.
 */
class Zabbix
{
    /** Mude ao alterar itens ou regras abaixo: os modelos são refeitos no Zabbix. */
    private const VERSAO = '2';

    /** Leituras de 10 em 10 minutos: só o que as regras usam. As telas leem a média por hora, guardada por sj.dias_historico. */
    private const DETALHE = '14d';

    /** Nome técnico do host: sj-m-12 (máquina) ou sj-d-7 (dispositivo). */
    public const HOST = '/^sj-([md])-(\d+)$/';

    private const MODELOS = [
        'SJ Maquina' => [
            'itens' => ['sj.cpu' => ['Processador', '%'], 'sj.memoria' => ['Memória', '%'], 'sj.disco' => ['Disco mais cheio', '%']],
            'regras' => [
                ['Disco enche em menos de 14 dias no ritmo atual', 3, 'last(/H/sj.disco)>=60 and last(/H/sj.disco)<90 and count(/H/sj.disco,1h:now-3d)>0 and timeleft(/H/sj.disco,7d,97)>=0 and timeleft(/H/sj.disco,7d,97)<14d'],
                ['Processador muito acima do normal para este horário', 2, 'trendcount(/H/sj.cpu,1h:now/h-7d)>0 and trendavg(/H/sj.cpu,1h:now/h)>=60 and trendavg(/H/sj.cpu,1h:now/h)>2*baselinewma(/H/sj.cpu,1h:now/h,"d",7)'],
                ['Memória subindo há dias sem parar', 2, 'last(/H/sj.memoria)>=75 and trendcount(/H/sj.memoria,1d:now/d-3d)>0 and trendavg(/H/sj.memoria,1d:now/d)>trendavg(/H/sj.memoria,1d:now/d-1d)+3 and trendavg(/H/sj.memoria,1d:now/d-1d)>trendavg(/H/sj.memoria,1d:now/d-2d)+3 and trendavg(/H/sj.memoria,1d:now/d-2d)>trendavg(/H/sj.memoria,1d:now/d-3d)+3'],
            ],
        ],
        'SJ Dispositivo' => [
            'itens' => ['sj.ok' => ['Disponibilidade', '%'], 'sj.ms' => ['Latência', 'ms'], 'sj.perda' => ['Perda de pacotes', '%'], 'sj.rx' => ['Recebido', 'bps'], 'sj.tx' => ['Enviado', 'bps']],
            'regras' => [
                ['Latência muito acima do normal', 2, 'trendcount(/H/sj.ms,1h:now/h-7d)>0 and trendavg(/H/sj.ms,1h:now/h)>=30 and trendavg(/H/sj.ms,1h:now/h)>3*baselinewma(/H/sj.ms,1h:now/h,"d",7)'],
                ['Envio de dados muito acima do normal para este horário', 4, 'trendcount(/H/sj.tx,1h:now/h-7d)>0 and trendavg(/H/sj.tx,1h:now/h)>=5M and trendavg(/H/sj.tx,1h:now/h)>4*baselinewma(/H/sj.tx,1h:now/h,"d",7)'],
            ],
        ],
    ];

    public static function ligado(): bool
    {
        return Ajuste::ler('zbx_ativo') === '1' && Ajuste::ler('zbx_motor') === '1';
    }

    public function chamar(string $metodo, array $p = [], ?string $token = null, ?string $url = null): mixed
    {
        $h = Http::timeout(60)->acceptJson();
        if (Ajuste::ler('conectores_tls') !== '1') {
            $h = $h->withoutVerifying();
        }
        $token ??= Ajuste::ler('zbx_token');
        if ($token !== '' && ! in_array($metodo, ['user.login', 'apiinfo.version'], true)) {
            $h = $h->withToken($token);
        }
        $r = $h->post(rtrim($url ?? Ajuste::ler('zbx_url'), '/').'/api_jsonrpc.php', ['jsonrpc' => '2.0', 'method' => $metodo, 'params' => $p, 'id' => 1])->throw()->json();
        if (! is_array($r) || ! array_key_exists('result', $r)) {
            throw new RuntimeException('Zabbix: '.mb_substr((string) ($r['error']['data'] ?? 'resposta inesperada'), 0, 200));
        }

        return $r['result'];
    }

    // ---- primeira configuração

    /** Cria o acesso do painel e troca a senha padrão. Devolve a senha nova do Admin. */
    public function iniciar(string $url, string $senha = 'zabbix'): string
    {
        $v = $this->chamar('apiinfo.version', [], '', $url);
        if (version_compare($v, '7.0', '<')) {
            throw new RuntimeException("Precisa do Zabbix 7.0 ou mais novo. Este é o $v.");
        }
        $s = $this->chamar('user.login', ['username' => 'Admin', 'password' => $senha], '', $url);
        $c = fn ($m, $p) => $this->chamar($m, $p, $s, $url);
        $g = $c('usergroup.get', ['filter' => ['name' => 'SJ API'], 'output' => ['usrgrpid']])[0]['usrgrpid'] ?? $c('usergroup.create', ['name' => 'SJ API', 'gui_access' => 3])['usrgrpids'][0];
        $u = $c('user.get', ['filter' => ['username' => 'sj-painel'], 'output' => ['userid']])[0]['userid']
            ?? $c('user.create', ['username' => 'sj-painel', 'passwd' => bin2hex(random_bytes(20)).'aA1!', 'roleid' => '3', 'usrgrps' => [['usrgrpid' => $g]]])['userids'][0];
        foreach ($c('token.get', ['userids' => $u, 'output' => ['tokenid']]) as $t) {
            $c('token.delete', [$t['tokenid']]);
        }
        $id = $c('token.create', ['name' => 'Painel', 'userid' => $u])['tokenids'][0];
        $token = $c('token.generate', [$id])[0]['token'];
        // O host de fábrica vigia um agente que não existe aqui e só geraria alerta falso.
        foreach ($c('host.get', ['filter' => ['host' => 'Zabbix server'], 'output' => ['hostid']]) as $h) {
            $c('host.update', ['hostid' => $h['hostid'], 'status' => 1]);
        }
        Ajuste::gravar(['zbx_url' => $url, 'zbx_token' => $token, 'zbx_ativo' => '1', 'zbx_motor' => '1', 'zbx_versao' => '', 'zbx_cursor' => '']);
        $nova = bin2hex(random_bytes(9)).'Sj1!';
        $adm = $c('user.get', ['filter' => ['username' => 'Admin'], 'output' => ['userid']])[0]['userid'];
        $c('user.update', ['userid' => $adm, 'passwd' => $nova, 'current_passwd' => $senha]);

        return $nova;
    }

    private function modelos(): array
    {
        $versao = self::VERSAO.'/'.config('sj.dias_historico');
        $ids = array_column($this->chamar('template.get', ['filter' => ['host' => array_keys(self::MODELOS)], 'output' => ['templateid', 'host']]), 'templateid', 'host');
        if (count($ids) === count(self::MODELOS) && Ajuste::ler('zbx_versao') === $versao) {
            return $ids;
        }
        // Vale para tudo, inclusive os modelos prontos de SNMP, que pedem até um ano. O Zabbix apaga o excedente sozinho.
        $prazo = config('sj.dias_historico').'d';
        $this->chamar('housekeeping.update', ['hk_history_mode' => 1, 'hk_history_global' => 1, 'hk_history' => self::DETALHE, 'hk_trends_mode' => 1, 'hk_trends_global' => 1, 'hk_trends' => $prazo,
            'hk_events_mode' => 1, 'hk_events_trigger' => $prazo, 'hk_audit_mode' => 1, 'hk_audit' => $prazo]);
        $g = $this->chamar('templategroup.get', ['filter' => ['name' => 'SJ'], 'output' => ['groupid']])[0]['groupid'] ?? $this->chamar('templategroup.create', ['name' => 'SJ'])['groupids'][0];
        foreach (self::MODELOS as $nome => $m) {
            $t = $ids[$nome] ??= $this->chamar('template.create', ['host' => $nome, 'groups' => [['groupid' => $g]]])['templateids'][0];
            $tem = array_column($this->chamar('item.get', ['templateids' => $t, 'output' => ['itemid', 'key_']]), 'itemid', 'key_');
            foreach ($m['itens'] as $k => [$rot, $un]) {
                $x = ['name' => $rot, 'units' => $un, 'history' => self::DETALHE, 'trends' => $prazo];
                isset($tem[$k]) ? $this->chamar('item.update', ['itemid' => $tem[$k]] + $x) : $this->chamar('item.create', $x + ['hostid' => $t, 'key_' => $k, 'type' => 2, 'value_type' => 0]);
            }
            if ($v = array_column($this->chamar('trigger.get', ['templateids' => $t, 'output' => ['triggerid']]), 'triggerid')) {
                $this->chamar('trigger.delete', $v);
            }
            $this->chamar('trigger.create', array_map(fn ($r) => ['description' => $r[0], 'priority' => $r[1], 'expression' => str_replace('/H/', "/$nome/", $r[2])], $m['regras']));
        }
        Ajuste::gravar(['zbx_versao' => $versao]);

        return $ids;
    }

    // ---- cadastro

    private function grupos(): array
    {
        $tem = [];
        foreach ($this->chamar('hostgroup.get', ['search' => ['name' => 'SJ/'], 'startSearch' => true, 'output' => ['groupid', 'name']]) as $g) {
            if (preg_match('/\((\d+)\)$/', $g['name'], $m)) {
                $tem[$m[1]] = $g;
            }
        }
        $r = [];
        foreach (Cliente::where('ativo', true)->get(['id', 'nome']) as $c) {
            $n = 'SJ/'.mb_substr(trim(str_replace('/', '-', $c->nome)), 0, 100)." ({$c->id})";
            if (! isset($tem[$c->id])) {
                $r[$c->id] = $this->chamar('hostgroup.create', ['name' => $n])['groupids'][0];
            } else {
                $r[$c->id] = $tem[$c->id]['groupid'];
                if ($tem[$c->id]['name'] !== $n) {
                    $this->chamar('hostgroup.update', ['groupid' => $r[$c->id], 'name' => $n]);
                }
            }
        }

        return $r;
    }

    /** Deixa o Zabbix igual ao painel. Devolve [criados, alterados, removidos]. */
    public function sincronizar(): array
    {
        $mod = $this->modelos();
        $grupos = $this->grupos();
        $tem = [];
        foreach ($this->chamar('host.get', ['tags' => [['tag' => 'sj', 'value' => 'painel', 'operator' => 1]], 'output' => ['hostid', 'host', 'name'], 'selectHostGroups' => ['groupid'], 'selectParentTemplates' => ['templateid'], 'selectInterfaces' => ['interfaceid', 'ip', 'type'], 'selectMacros' => ['macro', 'description']]) as $h) {
            $tem[$h['host']] = $h;
        }
        $n = [0, 0, 0];
        $quer = [];
        $nome = fn ($x, $l) => mb_substr($x->cliente->nome.': '.$x->titulo(), 0, 110)." [$l{$x->id}]";
        foreach (Maquina::emUso()->with('cliente')->get() as $m) {
            $quer["sj-m-{$m->id}"] = [$m, ['name' => $nome($m, 'm'), 'groups' => [['groupid' => $grupos[$m->cliente_id]]], 'templates' => [['templateid' => $mod['SJ Maquina']]]]];
        }
        $prontos = $this->prontos();
        foreach (Dispositivo::emUso()->with('cliente')->get() as $d) {
            $x = ['name' => $nome($d, 'd'), 'groups' => [['groupid' => $grupos[$d->cliente_id]]], 'templates' => [['templateid' => $mod['SJ Dispositivo']]]];
            if ($d->zbx_modelo && isset($prontos[$d->zbx_modelo])) {
                $x['templates'][] = ['templateid' => $prontos[$d->zbx_modelo]];
                $x['interfaces'] = [['type' => 2, 'main' => 1, 'useip' => 1, 'ip' => $d->ip, 'dns' => '', 'port' => '161', 'details' => ['version' => 2, 'bulk' => 1, 'community' => '{$SNMP_COMMUNITY}']]];
                // A descrição guarda um resumo: a API não devolve o valor secreto para comparar.
                $x['macros'] = [['macro' => '{$SNMP_COMMUNITY}', 'value' => (string) $d->zbx_comunidade, 'type' => 1, 'description' => substr(hash_hmac('sha256', (string) $d->zbx_comunidade, config('app.key')), 0, 12)]];
            }
            $quer["sj-d-{$d->id}"] = [$d, $x];
        }
        foreach ($quer as $host => [$obj, $x]) {
            $erro = null;
            try {
                if (! isset($tem[$host])) {
                    $this->chamar('host.create', $x + ['host' => $host, 'tags' => [['tag' => 'sj', 'value' => 'painel']]]);
                    $n[0]++;
                } elseif ($this->resumo($tem[$host]) !== $this->resumo($x)) {
                    $h = $tem[$host];
                    $fora = array_diff(array_column($h['parentTemplates'], 'templateid'), array_column($x['templates'], 'templateid'));
                    // A interface só sai depois do modelo que a usa.
                    if ($fora) {
                        $this->chamar('host.update', ['hostid' => $h['hostid'], 'templates_clear' => array_map(fn ($t) => ['templateid' => $t], array_values($fora))]);
                    }
                    if (isset($x['interfaces'], $h['interfaces'][0])) {
                        $x['interfaces'][0]['interfaceid'] = $h['interfaces'][0]['interfaceid'];
                    }
                    $this->chamar('host.update', ['hostid' => $h['hostid']] + $x + ['interfaces' => [], 'macros' => []]);
                    $n[1]++;
                }
            } catch (Throwable $e) {
                $erro = mb_substr($e->getMessage(), 0, 250);
                if ($obj instanceof Maquina) {
                    throw $e;
                }
            }
            if ($obj instanceof Dispositivo && $obj->zbx_erro !== $erro) {
                Dispositivo::whereKey($obj->id)->update(['zbx_erro' => $erro]);
            }
        }
        if ($fora = array_column(array_diff_key($tem, $quer), 'hostid')) {
            $this->chamar('host.delete', array_values($fora));
            $n[2] = count($fora);
        }

        return $n;
    }

    private function resumo(array $h): string
    {
        $t = array_column($h['parentTemplates'] ?? $h['templates'], 'templateid');
        sort($t);

        return json_encode([$h['name'], array_column($h['hostgroups'] ?? $h['groups'], 'groupid'), $t, array_column($h['interfaces'] ?? [], 'ip'), array_column($h['macros'] ?? [], 'description')]);
    }

    /** Modelos por SNMP que já vêm com o Zabbix: nome => id. */
    public function prontos(): array
    {
        return Cache::remember('zbx.modelos', 3600, fn () => array_column($this->chamar('template.get', ['search' => ['name' => 'by SNMP'], 'output' => ['templateid', 'name'], 'sortfield' => 'name']), 'templateid', 'name'));
    }

    // ---- leituras

    /** Entrega as médias de 10 minutos ainda não enviadas, da mais antiga para a mais nova. */
    public function enviar(int $maximo = 288): int
    {
        $fim = intdiv(now()->timestamp, 600) * 600;
        $t = (int) Ajuste::ler('zbx_cursor');
        if (! $t) {
            // Na primeira vez leva também o histórico que o painel já tem.
            $pri = DB::table('metricas')->min('registrado_em') ?? DB::table('disponibilidade')->min('inicio');
            $t = max($pri ? intdiv(Carbon::parse($pri)->timestamp, 600) * 600 : $fim, $fim - config('sj.dias_metricas') * 86400);
        }
        $t = max($t, $fim - config('sj.dias_metricas') * 86400);
        $maqs = Maquina::emUso()->pluck('id')->flip();
        $disp = Dispositivo::emUso()->pluck('id')->flip();
        $enviados = 0;
        $lote = [];
        $descarrega = function () use (&$lote, &$enviados) {
            foreach (array_chunk($lote, 1000) as $l) {
                $r = $this->chamar('history.push', $l);
                if (($r['response'] ?? '') !== 'success') {
                    throw new RuntimeException('Zabbix não aceitou as leituras.');
                }
                $enviados += count(array_filter($r['data'], fn ($x) => empty($x['error'])));
            }
            $lote = [];
        };
        for (; $t < $fim && $maximo-- > 0; $t += 600) {
            $de = Carbon::createFromTimestamp($t, config('app.timezone'));
            $ate = $de->copy()->addMinutes(10);
            $por = function (string $host, array $v) use (&$lote, $t) {
                foreach ($v as $k => $x) {
                    if ($x !== null) {
                        $lote[] = ['host' => $host, 'key' => $k, 'value' => (string) round((float) $x, 2), 'clock' => $t + 599];
                    }
                }
            };
            foreach (DB::table('metricas')->where('registrado_em', '>=', $de)->where('registrado_em', '<', $ate)->groupBy('maquina_id')->selectRaw('maquina_id, avg(cpu) as c, avg(memoria) as m, max(disco) as d')->get() as $x) {
                if (isset($maqs[$x->maquina_id])) {
                    $por("sj-m-{$x->maquina_id}", ['sj.cpu' => $x->c, 'sj.memoria' => $x->m, 'sj.disco' => $x->d]);
                }
            }
            foreach (DB::table('disponibilidade')->where('inicio', $de)->where('total', '>', 0)->get() as $x) {
                if (isset($disp[$x->dispositivo_id])) {
                    $por("sj-d-{$x->dispositivo_id}", ['sj.ok' => $x->ok / $x->total * 100, 'sj.ms' => $x->com_ms ? $x->soma_ms / $x->com_ms : null, 'sj.perda' => $x->com_perda ? $x->soma_perda / $x->com_perda : null]);
                }
            }
            foreach (DB::table('trafego')->where('inicio', $de)->where('amostras', '>', 0)->get() as $x) {
                if (isset($disp[$x->dispositivo_id])) {
                    $por("sj-d-{$x->dispositivo_id}", ['sj.rx' => $x->rx / $x->amostras, 'sj.tx' => $x->tx / $x->amostras]);
                }
            }
            if (count($lote) >= 1000) {
                $descarrega();
                Ajuste::gravar(['zbx_cursor' => (string) ($t + 600)]);
            }
        }
        $descarrega();
        Ajuste::gravar(['zbx_cursor' => (string) $t, 'zbx_enviado_em' => now()->toDateTimeString()]);

        return $enviados;
    }

    // ---- consulta

    private function host(Maquina|Dispositivo $x): string
    {
        return ($x instanceof Maquina ? 'sj-m-' : 'sj-d-').$x->id;
    }

    /** [rótulo => [unidade, valores, datas]] com a média de cada trecho do período. */
    public function historico(Maquina|Dispositivo $x, int $dias): array
    {
        $itens = $this->chamar('item.get', ['host' => $this->host($x), 'search' => ['key_' => 'sj.'], 'startSearch' => true, 'output' => ['itemid', 'name', 'key_', 'units']]);
        if (! $itens) {
            return [];
        }
        $ordem = array_flip(array_merge(...array_map(fn ($m) => array_keys($m['itens']), array_values(self::MODELOS))));
        usort($itens, fn ($a, $b) => $ordem[$a['key_']] <=> $ordem[$b['key_']]);
        $passo = max(3600, (int) ceil($dias * 86400 / 150 / 3600) * 3600);
        $ini = intdiv(now()->timestamp - $dias * 86400, $passo) * $passo;
        $n = intdiv(now()->timestamp - $ini, $passo) + 1;
        $soma = [];
        foreach ($this->chamar('trend.get', ['itemids' => array_column($itens, 'itemid'), 'time_from' => $ini, 'output' => ['itemid', 'clock', 'num', 'value_avg']]) as $p) {
            $k = intdiv($p['clock'] - $ini, $passo);
            $soma[$p['itemid']][$k] ??= [0, 0];
            $soma[$p['itemid']][$k][0] += $p['value_avg'] * $p['num'];
            $soma[$p['itemid']][$k][1] += $p['num'];
        }
        $datas = array_map(fn ($i) => date($passo >= 86400 ? 'd/m/Y' : 'd/m H\h', $ini + $i * $passo), range(0, $n - 1));
        $r = [];
        foreach ($itens as $i) {
            $s = $soma[$i['itemid']] ?? [];
            if (! $s) {
                continue;
            }
            $div = $i['units'] === 'bps' ? 1e6 : 1;
            $r[$i['key_']] = ['nome' => $i['name'], 'un' => $i['units'] === 'bps' ? 'Mbps' : $i['units'], 'valores' => array_map(fn ($k) => isset($s[$k]) ? round($s[$k][0] / $s[$k][1] / $div, 2) : null, range(0, $n - 1)), 'datas' => $datas];
        }

        return $r;
    }

    /** Dias até o disco chegar a 100%, pela reta dos últimos 30 dias. Nulo = estável ou poucos dados. */
    public static function previsao(array $valores, float $diasTotal): ?int
    {
        $p = array_filter($valores, fn ($v) => $v !== null);
        if (count($p) < 10) {
            return null;
        }
        $passo = $diasTotal / max(1, count($valores) - 1);
        $x = array_map(fn ($k) => $k * $passo, array_keys($p));
        if (max($x) - min($x) < 7) {
            return null;
        }
        $mx = array_sum($x) / count($x);
        $my = array_sum($p) / count($p);
        $num = $den = 0;
        foreach (array_values($p) as $i => $y) {
            $num += ($x[$i] - $mx) * ($y - $my);
            $den += ($x[$i] - $mx) ** 2;
        }
        $porDia = $num / $den;
        $agora = end($p);

        return $porDia < 0.05 ? null : (int) max(0, round((100 - $agora) / $porDia));
    }

    /** Leituras do modelo SNMP: [nome, valor, quando, erro]. */
    public function leituras(Dispositivo $d, string $busca = ''): array
    {
        $l = $this->chamar('item.get', ['host' => $this->host($d), 'output' => ['name', 'key_', 'lastvalue', 'lastclock', 'units', 'state', 'error', 'value_type'], 'selectValueMap' => ['mappings'], 'sortfield' => 'name', 'monitored' => true]
            + ($busca !== '' ? ['search' => ['name' => $busca]] : []));
        $r = [];
        foreach ($l as $i) {
            if (str_starts_with($i['key_'], 'sj.') || count($r) >= 400) {
                continue;
            }
            $r[] = ['nome' => $i['name'], 'valor' => $i['lastclock'] ? $this->texto($i) : null, 'em' => $i['lastclock'] ? date('d/m H:i', $i['lastclock']) : null, 'erro' => $i['state'] === '1' ? $i['error'] : null];
        }

        return $r;
    }

    private function texto(array $i): string
    {
        $v = $i['lastvalue'];
        foreach ($i['valuemap']['mappings'] ?? [] as $m) {
            if ((string) $m['value'] === (string) $v && in_array($m['type'] ?? '0', ['0', 0], true)) {
                return $m['newvalue'];
            }
        }
        if (! is_numeric($v) || in_array($i['value_type'], ['1', '2', '4'], true)) {
            return mb_substr($v, 0, 200);
        }
        $v = (float) $v;
        $u = ltrim($i['units'], '!');
        if ($u === 'uptime' || $u === 's' && $v > 3600) {
            return intdiv((int) $v, 86400).' d '.intdiv((int) $v % 86400, 3600).' h';
        }
        if ($u === 'unixtime') {
            return date('d/m/Y H:i', (int) $v);
        }
        $p = '';
        if (in_array($u, ['B', 'Bps', 'bps'], true)) {
            $base = $u === 'bps' ? 1000 : 1024;
            foreach (['', 'K', 'M', 'G', 'T'] as $p) {
                if (abs($v) < $base || $p === 'T') {
                    break;
                }
                $v /= $base;
            }
        }

        return rtrim(rtrim(number_format($v, 2, ',', '.'), '0'), ',').($u ? " $p$u" : '');
    }
}

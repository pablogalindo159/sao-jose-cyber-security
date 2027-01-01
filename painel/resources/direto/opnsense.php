<?php
// São José Cyber Security: leitura do OPNsense. Só lê; a saída tem o mesmo formato da leitura do pfSense.
error_reporting(0);
ini_set('display_errors', '0');
set_time_limit(45);
ob_start();
$d = ['versao' => trim((string) shell_exec('/usr/local/sbin/opnsense-version -v 2>/dev/null')), 'erros' => []];
$ler = function ($nome, $fn) use (&$d) {
    try {
        $fn();
    } catch (Throwable $e) {
        $d['erros'][] = $nome;
    }
};
$cmd = function ($c) {
    $j = json_decode((string) shell_exec('/usr/local/sbin/configctl '.$c.' 2>/dev/null'), true);

    return is_array($j) ? $j : null;
};
$ctl = function ($n) {
    return trim((string) shell_exec('/sbin/sysctl -n '.$n.' 2>/dev/null'));
};
$num = function ($v) {
    return (float) preg_replace('/[^0-9.]/', '', (string) $v);
};
$cfg = @simplexml_load_file('/conf/config.xml');
$ler('sistema', function () use (&$d, $ctl) {
    $a = array_map('floatval', preg_split('/\s+/', $ctl('kern.cp_time')));
    usleep(500000);
    $b = array_map('floatval', preg_split('/\s+/', $ctl('kern.cp_time')));
    if (count($a) === 5 && count($b) === 5 && ($t = array_sum($b) - array_sum($a)) > 0) {
        $d['cpu'] = round(100 - ($b[4] - $a[4]) * 100 / $t, 1);
    }
    if (($t = (float) $ctl('vm.stats.vm.v_page_count')) > 0) {
        $livre = 0;
        foreach (['inactive', 'laundry', 'free'] as $k) {
            $livre += (float) $ctl("vm.stats.vm.v_{$k}_count");
        }
        $d['memoria'] = round(($t - $livre) * 100 / $t, 1);
    }
    if (($t = (float) disk_total_space('/')) > 0) {
        $d['disco'] = round(($t - disk_free_space('/')) * 100 / $t, 1);
    }
    if (preg_match('/sec = (\d+)/', $ctl('kern.boottime'), $m)) {
        $d['ligado_ha'] = time() - (int) $m[1];
    }
    $d['modelo'] = $ctl('hw.model');
});
$ler('interfaces', function () use (&$d, $cmd) {
    $r = $cmd('interface show traffic');
    foreach ($r['interfaces'] ?? [] as $k => $i) {
        $d['interfaces'][] = ['nome' => (string) ($i['name'] ?? $k), 'tipo' => (string) ($i['device'] ?? ''), 'ativa' => true, 'rx' => (float) $i['bytes received'], 'tx' => (float) $i['bytes transmitted']];
    }
});
$st = $cmd('interface gateways status');
$ler('gateways', function () use (&$d, $st, $num) {
    foreach ($st ?? [] as $g) {
        $mon = (string) ($g['monitor'] ?? '');
        $d['gateways'][] = ['nome' => (string) $g['name'], 'ip' => $g['address'] === '~' ? '' : (string) $g['address'], 'estado' => (string) $g['status'], 'detalhe' => '', 'ms' => $num($g['delay'] ?? ''), 'perda' => $num($g['loss'] ?? ''), 'sem_monitor' => $mon === '~' || $mon === ''];
    }
});
$ler('links', function () use (&$d, $st, $cfg) {
    $rota = (string) shell_exec('/sbin/route -n get -inet default 2>/dev/null');
    $gw = preg_match('/gateway: (\S+)/', $rota, $m) ? $m[1] : '';
    $if = preg_match('/interface: (\S+)/', $rota, $m) ? $m[1] : '';
    require_once '/usr/local/opnsense/mvc/script/load_phalcon.php';
    $l = [];
    foreach ((new OPNsense\Routing\Gateways)->gatewaysIndexedByName() as $n => $g) {
        $real = (string) ($g['if'] ?? '');
        if (($g['ipprotocol'] ?? '') !== 'inet' || $real === '' || ! empty($g['is_loopback']) || preg_match('/^(ovpn|wg|gif|gre|ipsec|lo|enc|tun)/', $real)) {
            continue;
        }
        $x = (string) ($g['interface'] ?? '');
        $nome = $cfg && $x !== '' ? (string) $cfg->interfaces->{$x}->descr : '';
        $ip = (string) ($g['gateway'] ?? '');
        $l[] = ['id' => (string) $n, 'nome' => ($nome !== '' ? $nome : strtoupper($x)).' ('.$n.')', 'gateway' => $ip, 'ok' => strpos((string) ($st[$n]['status'] ?? ''), 'down') === false, 'uso' => $real === $if && ($ip === $gw || ! filter_var($ip, FILTER_VALIDATE_IP)), 'principal' => false, 'o' => [empty($g['defaultgw']) ? 1 : 0, (int) ($g['priority'] ?? 255)]];
    }
    if ($l) {
        $m = 0;
        foreach ($l as $i => $x) {
            if ($x['o'] < $l[$m]['o']) {
                $m = $i;
            }
        }
        $l[$m]['principal'] = true;
    }
    $d['links'] = array_map(function ($x) {
        unset($x['o']);

        return $x;
    }, $l);
});
$ler('servicos', function () use (&$d, $cmd) {
    foreach ($cmd('service list') ?? [] as $s) {
        $d['servicos'][] = ['nome' => (string) (! empty($s['description']) ? $s['description'] : $s['name']), 'ativo' => strpos((string) $s['status'], 'is running') !== false];
    }
});
$ler('openvpn', function () use (&$d, $cmd, $cfg) {
    $r = $cmd('openvpn connections client,server');
    if ($r === null) {
        throw new RuntimeException('sem resposta');
    }
    $nomes = $quer = [];
    if ($cfg) {
        foreach ($cfg->OPNsense->OpenVPN->Instances->Instance ?? [] as $i) {
            $nomes[(string) $i['uuid']] = (string) $i->description;
            if ((string) $i->enabled === '1') {
                $quer[(string) $i['uuid']] = (string) $i->role;
            }
        }
        foreach (['server', 'client'] as $p) {
            foreach ($cfg->openvpn->{"openvpn-$p"} ?? [] as $i) {
                $nomes[(string) $i->vpnid] = (string) $i->description;
                if (! isset($i->disable)) {
                    $quer[(string) $i->vpnid] = $p;
                }
            }
        }
    }
    $t = $u = [];
    foreach (['server', 'client'] as $p) {
        foreach ($r[$p] ?? [] as $id => $s) {
            unset($quer[$id]);
            $nome = ! empty($nomes[$id]) ? $nomes[$id] : 'OpenVPN '.$id;
            $e = strtolower((string) ($s['status'] ?? ''));
            $ponto = $p === 'client' || ! in_array($e, ['ok', 'failed', ''], true);
            $ip = (string) ($s['real_address'] ?? '');
            $t[] = ['nome' => $nome, 'papel' => $p === 'client' ? 'cliente' : ($ponto ? 'ponto' : 'servidor'), 'ativo' => $ponto ? $e === 'connected' || ($e === 'ok' && $ip !== '') : $e === 'ok', 'estado' => $e, 'ip' => $ponto ? $ip : '', 'desde' => $ponto ? (int) ($s['timestamp'] ?? 0) : 0, 'rx' => (float) ($s['bytes_received'] ?? 0), 'tx' => (float) ($s['bytes_sent'] ?? 0)];
            foreach ($s['client_list'] ?? [] as $c) {
                $q = (string) ($c['username'] ?? '');
                $q = $q === '' || $q === 'UNDEF' ? (string) ($c['common_name'] ?? '') : $q;
                if ($q !== '' && $q !== 'UNDEF') {
                    $u[] = ['servidor' => $nome, 'nome' => $q, 'ip' => (string) ($c['real_address'] ?? ''), 'ip_vpn' => (string) ($c['virtual_address'] ?? ''), 'desde' => (int) ($c['connected_since__time_t_'] ?? 0), 'rx' => (float) ($c['bytes_received'] ?? 0), 'tx' => (float) ($c['bytes_sent'] ?? 0)];
                }
            }
        }
    }
    // Ligado na configuração, mas parado.
    foreach ($quer as $id => $p) {
        $t[] = ['nome' => ! empty($nomes[$id]) ? $nomes[$id] : 'OpenVPN '.$id, 'papel' => $p === 'client' ? 'cliente' : 'servidor', 'ativo' => false, 'estado' => '', 'ip' => '', 'desde' => 0, 'rx' => 0, 'tx' => 0];
    }
    $d['ovpn'] = $t;
    $d['ovpn_usuarios'] = $u;
});
$ler('wireguard', function () use (&$d, $cmd, $cfg) {
    $nomes = [];
    foreach ($cfg ? ($cfg->OPNsense->wireguard->client->clients->client ?? []) : [] as $c) {
        $nomes[(string) $c->pubkey] = (string) $c->name;
    }
    $r = $cmd('wireguard show');
    foreach ($r['records'] ?? [] as $p) {
        if (($p['type'] ?? '') === 'peer') {
            $d['peers'][] = ['nome' => ! empty($nomes[$p['public-key']]) ? $nomes[$p['public-key']] : (string) $p['allowed-ips'], 'interface' => (string) $p['if'], 'chave' => (string) $p['public-key'], 'endpoint' => $p['endpoint'] === '(none)' ? '' : (string) $p['endpoint'], 'handshake' => (int) $p['latest-handshake'], 'rx' => (float) $p['transfer-rx'], 'tx' => (float) $p['transfer-tx']];
        }
    }
});
$d['agora'] = time();
ob_end_clean();
echo 'SJ1', json_encode($d, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR), "\n";

<?php
// São José Cyber Security: leitura do pfSense. Não abre terminal e ignora qualquer pedido fora dos três abaixo.
$trocar = false; // o painel só liga isto quando o equipamento tem ações permitidas
$q = (string) getenv('SSH_ORIGINAL_COMMAND');
if ($q === 'copia') {
    readfile('/cf/conf/config.xml');
    exit;
}
$link = $trocar && preg_match('/^link ([A-Za-z0-9_\-]{1,32})$/', $q, $m) ? $m[1] : null;
if ($q !== 'dados' && $link === null) {
    fwrite(STDERR, "comando nao permitido\n");
    exit(1);
}
error_reporting(0);
ini_set('display_errors', '0');
set_time_limit(40);
ob_start();
foreach (['config.inc', 'util.inc', 'pfsense-utils.inc', 'interfaces.inc', 'gwlb.inc', 'openvpn.inc', 'service-utils.inc', 'system.inc', 'filter.inc', 'shaper.inc'] as $f) {
    @include_once $f;
}
global $config;
$cfg = function_exists('config_get_path') ? config_get_path('') : null;
if (! is_array($cfg)) {
    $cfg = is_array($config) ? $config : [];
}
$d = ['versao' => trim((string) @file_get_contents('/etc/version')), 'erros' => []];
// Um item que falhe nesta versão não impede os outros.
$ler = function ($nome, $fn) use (&$d) {
    try {
        $fn();
    } catch (Throwable $e) {
        $d['erros'][] = $nome;
    }
};
$lista = function ($x) {
    return is_array($x) ? array_values(array_filter($x, 'is_array')) : [];
};
$ctl = function ($n) {
    return trim((string) shell_exec('/sbin/sysctl -n '.$n.' 2>/dev/null'));
};
$ver = function ($p) use (&$cfg) {
    $x = $cfg;
    foreach (explode('/', $p) as $k) {
        $x = is_array($x) && isset($x[$k]) ? $x[$k] : null;
    }

    return $x;
};
// Links de internet IPv4, na ordem em que o pfSense os escolhe.
$links = function () use ($ver, $lista) {
    $rota = (string) shell_exec('/sbin/route -n get -inet default 2>/dev/null');
    $gw = preg_match('/gateway: (\S+)/', $rota, $m) ? $m[1] : '';
    $if = preg_match('/interface: (\S+)/', $rota, $m) ? $m[1] : '';
    $st = return_gateways_status(true);
    $r = [];
    foreach (return_gateways_array(false) as $n => $g) {
        $real = isset($g['interface']) ? (string) $g['interface'] : '';
        if ($g['ipprotocol'] !== 'inet' || $real === '' || preg_match('/^(lo|ovpn|tun_wg|wg|ipsec|gif|gre)/', $real)) {
            continue;
        }
        $nome = isset($g['friendlyifdescr']) ? (string) $g['friendlyifdescr'] : '';
        $r[(string) $n] = ['id' => (string) $n, 'nome' => $nome !== '' && $nome !== $n ? "$nome ($n)" : (string) $n, 'gateway' => (string) $g['gateway'], 'ok' => ! isset($st[$n]) || strpos((string) $st[$n]['status'], 'down') === false, 'uso' => $real === $if && ($g['gateway'] === $gw || ! filter_var($g['gateway'], FILTER_VALIDATE_IP)), 'principal' => false];
    }
    $p = (string) $ver('gateways/defaultgw4');
    foreach ($lista($ver('gateways/gateway_group')) as $x) {
        if ($x['name'] === $p) {
            foreach ((array) $x['item'] as $i) {
                $i = explode('|', $i);
                if (isset($i[1]) && $i[1] === '1') {
                    $p = $i[0];
                    break;
                }
            }
        }
    }
    if (! isset($r[$p])) {
        $p = (string) key($r);
    }
    if (isset($r[$p])) {
        $r[$p]['principal'] = true;
    }

    return $r;
};
if ($link !== null) {
    // Troca o gateway padrão entre os que já existem. O escolhido vira o primeiro de um grupo com os outros na reserva: se ele cair, a internet segue.
    $fim = function ($x) {
        ob_end_clean();
        echo 'SJ1', json_encode($x), "\n";
        exit;
    };
    try {
        $l = $links();
        if (! isset($l[$link])) {
            $fim(['erro' => 'link não encontrado no pfSense']);
        }
        if (! $l[$link]['ok']) {
            $fim(['erro' => 'este link está fora do ar']);
        }
        $arq = '/cf/conf/sj_link.json';
        $antes = is_file($arq) ? json_decode((string) file_get_contents($arq), true) : null;
        $grupos = array_values(array_filter($lista($ver('gateways/gateway_group')), function ($g) {
            return $g['name'] !== 'SJ_LINK';
        }));
        if (is_array($antes) && $antes['link'] === $link) {
            $padrao = (string) $antes['padrao'];
            @unlink($arq);
        } else {
            if (! is_array($antes)) {
                $ini = key(array_filter($l, function ($x) {
                    return $x['principal'];
                }));
                if ($ini === $link) {
                    $fim(['ok' => true]);
                }
                file_put_contents($arq, json_encode(['link' => $ini, 'padrao' => (string) $ver('gateways/defaultgw4')]));
            }
            $it = ["$link|1|address"];
            foreach (array_keys($l) as $n) {
                if ((string) $n !== $link) {
                    $it[] = "$n|2|address";
                }
            }
            $grupos[] = ['name' => 'SJ_LINK', 'item' => $it, 'trigger' => 'down', 'descr' => 'Link escolhido no painel da Informatica Sao Jose'];
            $padrao = 'SJ_LINK';
        }
        if (function_exists('config_set_path')) {
            config_set_path('gateways/gateway_group', $grupos);
            config_set_path('gateways/defaultgw4', $padrao);
        } else {
            $config['gateways']['gateway_group'] = $grupos;
            $config['gateways']['defaultgw4'] = $padrao;
        }
        write_config('Painel Sao Jose: link padrao '.$link);
        setup_gateways_monitor();
        system_routing_configure();
        filter_configure();
        $fim(['ok' => true]);
    } catch (Throwable $e) {
        $fim(['erro' => 'o pfSense não aceitou a mudança: '.$e->getMessage()]);
    }
}
$ler('links', function () use (&$d, $links, $lista, $ver) {
    $d['links'] = array_values($links());
    // Regra com gateway próprio ignora o padrão.
    $d['regras_gw'] = count(array_filter($lista($ver('filter/rule')), function ($r) {
        return ! empty($r['gateway']) && ! isset($r['disabled']);
    }));
});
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
$ler('interfaces', function () use (&$d) {
    foreach (get_configured_interface_with_descr() as $k => $nome) {
        $i = get_interface_info($k);
        if (! is_array($i)) {
            continue;
        }
        $d['interfaces'][] = ['nome' => (string) $nome, 'tipo' => (string) $i['if'], 'ativa' => in_array($i['status'], ['up', 'associated'], true), 'rx' => (float) $i['inbytes'], 'tx' => (float) $i['outbytes']];
    }
});
$ler('gateways', function () use (&$d) {
    foreach (return_gateways_status(true) as $n => $g) {
        $d['gateways'][] = ['nome' => (string) $n, 'ip' => (string) $g['monitorip'], 'estado' => (string) $g['status'], 'detalhe' => (string) (isset($g['substatus']) ? $g['substatus'] : ''), 'ms' => (float) $g['delay'], 'perda' => (float) $g['loss'], 'sem_monitor' => ! empty($g['monitor_disable'])];
    }
});
$ler('servicos', function () use (&$d) {
    foreach (get_services() as $s) {
        if (empty($s['name'])) {
            continue;
        }
        $d['servicos'][] = ['nome' => html_entity_decode(strip_tags((string) (! empty($s['description']) ? $s['description'] : $s['name']))), 'ativo' => (bool) get_service_status($s)];
    }
});
$ler('dhcp', function () use (&$d) {
    $l = system_get_dhcpleases();
    foreach (array_slice($l['lease'], 0, 1000) as $x) {
        $d['dhcp'][] = ['ip' => (string) $x['ip'], 'mac' => (string) $x['mac'], 'nome' => (string) (isset($x['hostname']) ? $x['hostname'] : ''), 'estado' => (string) (isset($x['act']) ? $x['act'] : '')];
    }
});
$ler('openvpn', function () use (&$d) {
    $t = $u = [];
    foreach (openvpn_get_active_servers() as $s) {
        $ok = true;
        foreach ($s['conns'] as $c) {
            if ($c['common_name'] === '[error]') {
                $ok = false;
                continue;
            }
            $nome = isset($c['user_name']) && trim($c['user_name']) !== '' && trim($c['user_name']) !== 'UNDEF' ? $c['user_name'] : $c['common_name'];
            if (trim($nome) === 'UNDEF') {
                continue; // ainda autenticando
            }
            $u[] = ['servidor' => (string) $s['name'], 'nome' => trim($nome), 'ip' => (string) $c['remote_host'], 'ip_vpn' => (string) ($c['virtual_addr'] ? $c['virtual_addr'] : $c['virtual_addr6']), 'desde' => (int) $c['connect_time_unix'], 'rx' => (float) $c['bytes_recv'], 'tx' => (float) $c['bytes_sent']];
        }
        $t[] = ['nome' => (string) $s['name'], 'papel' => 'servidor', 'ativo' => $ok];
    }
    foreach (['ponto' => openvpn_get_active_servers('p2p'), 'cliente' => openvpn_get_active_clients()] as $papel => $l) {
        foreach ($l as $c) {
            $t[] = ['nome' => (string) $c['name'], 'papel' => $papel, 'ativo' => isset($c['state']) && $c['state'] === 'CONNECTED', 'estado' => (string) (isset($c['state']) ? $c['state'] : ''), 'ip' => (string) (isset($c['remote_host']) ? $c['remote_host'] : ''), 'desde' => isset($c['connect_time']) ? (int) strtotime((string) $c['connect_time']) : 0,
                'rx' => (float) (isset($c['bytes_recv']) ? $c['bytes_recv'] : 0), 'tx' => (float) (isset($c['bytes_sent']) ? $c['bytes_sent'] : 0)];
        }
    }
    $d['ovpn'] = $t;
    $d['ovpn_usuarios'] = $u;
});
$ler('certificados', function () use (&$d, $cfg, $lista) {
    $usa = [];
    foreach (['openvpn-server', 'openvpn-client'] as $k) {
        foreach ($lista(isset($cfg['openvpn'][$k]) ? $cfg['openvpn'][$k] : []) as $s) {
            if (! isset($s['disable'])) {
                foreach (['certref', 'caref'] as $r) {
                    if (! empty($s[$r])) {
                        $usa[$s[$r]] = 1;
                    }
                }
            }
        }
    }
    foreach (['cert', 'ca'] as $k) {
        foreach ($lista(isset($cfg[$k]) ? $cfg[$k] : []) as $c) {
            if (isset($c['refid'], $c['crt'], $usa[$c['refid']]) && ($x = openssl_x509_parse(base64_decode($c['crt'])))) {
                $d['certificados'][] = ['nome' => (string) $c['descr'], 'vence' => (int) $x['validTo_time_t']];
            }
        }
    }
});
$ler('wireguard', function () use (&$d, $cfg, $lista) {
    foreach (['/usr/bin/wg', '/usr/local/bin/wg'] as $wg) {
        if (! is_executable($wg)) {
            continue;
        }
        $nomes = [];
        foreach ($lista(isset($cfg['installedpackages']['wireguard']['peers']['item']) ? $cfg['installedpackages']['wireguard']['peers']['item'] : []) as $p) {
            $nomes[$p['publickey']] = (string) $p['descr'];
        }
        // A chave privada da interface vem na mesma saída: só as linhas de peer são usadas.
        foreach (explode("\n", (string) shell_exec($wg.' show all dump 2>/dev/null')) as $l) {
            $c = explode("\t", trim($l));
            if (count($c) === 9) {
                $d['peers'][] = ['nome' => ! empty($nomes[$c[1]]) ? $nomes[$c[1]] : $c[4], 'interface' => $c[0], 'chave' => $c[1], 'endpoint' => $c[3] === '(none)' ? '' : $c[3], 'handshake' => (int) $c[5], 'rx' => (float) $c[6], 'tx' => (float) $c[7]];
            }
        }
        break;
    }
});
$ler('registros', function () use (&$d) {
    $l = explode("\n", (string) shell_exec('/usr/bin/tail -n 400 /var/log/auth.log 2>/dev/null'));
    // O próprio acesso do painel, uma vez por minuto, encheria a lista.
    $d['logs'] = array_values(array_slice(array_filter($l, function ($x) {
        return preg_match('/authentication error for|Successful login for|Failed (password|keyboard)|Invalid user|Accepted password/', $x);
    }), -60));
});
$d['agora'] = time();
ob_end_clean();
echo "SJ1", json_encode($d, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR), "\n";

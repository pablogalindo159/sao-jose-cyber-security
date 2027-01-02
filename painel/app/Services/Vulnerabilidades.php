<?php

namespace App\Services;

use App\Models\AnaliseConfig;
use App\Models\Copia;
use App\Models\Dispositivo;
use SimpleXMLElement;

/** Confere a configuração copiada do MikroTik, do OPNsense e do pfSense com regras fixas. Não depende da IA. */
class Vulnerabilidades
{
    private const PESO = ['critica' => 35, 'alta' => 20, 'media' => 10, 'baixa' => 4];

    /** Portas que ninguém deveria encontrar abertas para a internet. */
    private const PERIGOSAS = [3389 => 'Área de Trabalho Remota', 445 => 'compartilhamento de arquivos', 139 => 'compartilhamento de arquivos', 1433 => 'SQL Server', 3306 => 'MySQL', 5432 => 'PostgreSQL', 3050 => 'Firebird', 1521 => 'Oracle', 5900 => 'VNC', 23 => 'Telnet', 22 => 'SSH', 21 => 'FTP', 5985 => 'WinRM', 27017 => 'MongoDB', 6379 => 'Redis'];

    private array $l = [];

    private function achar(string $codigo, string $sev, string $titulo, string $risco, string $corrigir = '', string $desfazer = ''): void
    {
        $this->l[] = compact('codigo', 'sev', 'titulo', 'risco', 'corrigir', 'desfazer');
    }

    public function analisar(Dispositivo $d): ?AnaliseConfig
    {
        $c = Copia::where('dispositivo_id', $d->id)->latest('id')->first();
        if (! $c || ! in_array($d->integracao, Dispositivo::COPIA, true)) {
            return null;
        }
        $l = $d->integracao === 'routeros' ? $this->mikrotik($c->conteudo) : $this->opnsense($c->conteudo, $d->integracao);
        $nota = max(0, 100 - array_sum(array_map(fn ($x) => self::PESO[$x['sev']], $l)));
        $a = AnaliseConfig::firstOrNew(['dispositivo_id' => $d->id]);
        $antes = $a->exists ? array_column($a->achados, 'codigo') : null;
        $a->fill(['copia_id' => $c->id, 'nota' => $nota, 'achados' => $l])->save();
        $av = app(Avaliador::class);
        $graves = array_filter($l, fn ($x) => in_array($x['sev'], ['critica', 'alta'], true));
        if (! $graves) {
            $av->resolver($d, 'vuln');
        } elseif ($antes === null || array_diff(array_column($graves, 'codigo'), $antes)) {
            // Falha nova reabre o aviso; as antigas não repetem.
            $av->resolver($d, 'vuln');
            $av->abrir($d, 'vuln', 'alta', 'Configuração vulnerável, nota '.$nota.': '.implode('; ', array_slice(array_column($graves, 'titulo'), 0, 3)), 'vulnerabilidade');
        }
        app(Resposta::class)->corrigir($d, array_column($l, 'codigo'));

        return $a;
    }

    // ---- MikroTik

    /** "/ip firewall filter" => [[comando, alvo, [chave => valor], linha]] */
    public static function lerExport(string $t): array
    {
        $t = preg_replace('/\\\\\r?\n\s*/', '', $t);
        $r = [];
        $s = '';
        foreach (preg_split('/\R/', $t) as $l) {
            $l = trim($l);
            if ($l === '' || $l[0] === '#') {
                continue;
            }
            if ($l[0] === '/') {
                // "/ip dns set a=b" numa linha só também existe.
                if (preg_match('#^(/[a-z0-9 -]+?)\s+(add|set)\s(.*)$#', $l, $m)) {
                    $s = $m[1];
                    $l = $m[2].' '.$m[3];
                } else {
                    $s = $l;

                    continue;
                }
            }
            if (! preg_match('/^(add|set)\s+(.*)$/', $l, $m)) {
                continue;
            }
            $a = [];
            preg_match_all('/([a-z0-9-]+)=("(?:[^"\\\\]|\\\\.)*"|\[[^\]]*\]|\S*)/i', preg_replace('/^\[[^\]]*\]\s*/', '', $m[2]), $p, PREG_SET_ORDER);
            foreach ($p as $x) {
                $a[$x[1]] = trim($x[2], '"');
            }
            $alvo = $m[1] === 'set' && preg_match('/^(?!\[)([^\s=]+)(\s|$)/', $m[2], $n) ? $n[1] : '';
            $r[$s][] = [$m[1], $alvo, $a, $l];
        }

        return $r;
    }

    private static function temPorta(string $lista, int $p): bool
    {
        foreach (explode(',', $lista) as $x) {
            [$a, $b] = array_pad(explode('-', $x), 2, null);
            if ($p >= (int) $a && $p <= (int) ($b ?? $a)) {
                return true;
            }
        }

        return false;
    }

    public function mikrotik(string $t): array
    {
        $this->l = [];
        $x = self::lerExport($t);
        $um = fn ($s, $alvo = '') => array_merge(...array_map(fn ($c) => $c[2], array_filter($x[$s] ?? [], fn ($c) => $c[0] === 'set' && $c[1] === $alvo)) ?: [[]]);
        $ativas = fn ($s) => array_values(array_filter(array_map(fn ($c) => $c[0] === 'add' ? $c[2] + ['linha' => $c[3]] : null, $x[$s] ?? []), fn ($r) => $r && ($r['disabled'] ?? 'no') !== 'yes'));
        $filtro = $ativas('/ip firewall filter');
        $entrada = array_values(array_filter($filtro, fn ($r) => ($r['chain'] ?? '') === 'input'));
        $cru = $ativas('/ip firewall raw');
        $deFora = fn ($r) => str_starts_with($r['in-interface-list'] ?? '', '!LAN') || preg_match('/wan|internet|link|pppoe|fibra/i', ($r['in-interface-list'] ?? '').' '.($r['in-interface'] ?? '')) || str_starts_with($r['src-address-list'] ?? '', '!') || str_starts_with($r['src-address'] ?? '', '!');
        $soFiltros = ['chain' => 1, 'action' => 1, 'comment' => 1, 'log' => 1, 'log-prefix' => 1, 'linha' => 1, 'disabled' => 1];
        $barra = fn ($r) => in_array($r['action'] ?? 'accept', ['drop', 'reject', 'tarpit'], true);
        $geral = fn ($r) => $barra($r) && (! array_diff_key($r, $soFiltros) || (! array_diff_key($r, $soFiltros + ['in-interface' => 1, 'in-interface-list' => 1, 'src-address-list' => 1, 'src-address' => 1]) && $deFora($r)));

        // Porta do próprio roteador alcançável pela internet?
        $aberta = function (string $prot, int $p) use ($entrada, $cru, $geral, $barra, $deFora) {
            foreach ($cru as $r) {
                if ($barra($r) && ($r['protocol'] ?? $prot) === $prot && isset($r['dst-port']) && self::temPorta($r['dst-port'], $p) && $deFora($r)) {
                    return false;
                }
            }
            foreach ($entrada as $r) {
                if ($geral($r)) {
                    return false;
                }
                $serve = ($r['protocol'] ?? $prot) === $prot && (! isset($r['dst-port']) || self::temPorta($r['dst-port'], $p));
                if (! $serve || isset($r['connection-state'])) {
                    continue;
                }
                if ($barra($r) && isset($r['dst-port']) && ($deFora($r) || ! isset($r['src-address'], $r['in-interface']))) {
                    return false;
                }
                $restrita = isset($r['src-address']) || isset($r['src-address-list']) || (isset($r['in-interface-list']) && ! $deFora($r)) || (isset($r['in-interface']) && ! $deFora($r));
                if (($r['action'] ?? 'accept') === 'accept' && isset($r['dst-port']) && ! $restrita) {
                    return true;
                }
            }

            return true;
        };
        $semBarreira = ! array_filter($entrada, $geral);
        if ($semBarreira) {
            $this->achar('sem_firewall', 'critica', 'Firewall não protege o próprio roteador', 'Não há regra que barre o que chega da internet para o roteador.',
                "# Rode dentro da rede do cliente. Troque LAN pela lista das interfaces internas e VPN.\n/ip firewall filter add chain=input action=accept connection-state=established,related,untracked comment=\"SJ-1\"\n/ip firewall filter add chain=input action=accept protocol=icmp comment=\"SJ-2\"\n/ip firewall filter add chain=input action=accept protocol=udp dst-port=13231 comment=\"SJ-3 WireGuard, confira a porta\"\n/ip firewall filter add chain=input action=drop in-interface-list=!LAN comment=\"SJ-4\"",
                '/ip firewall filter remove [find comment~"^SJ-[1-4]"]');
        }
        $portas = ['telnet' => 23, 'ftp' => 21, 'www' => 80, 'ssh' => 22, 'winbox' => 8291, 'api' => 8728, 'www-ssl' => 443, 'api-ssl' => 8729];
        $exp = [];
        foreach ($portas as $s => $p) {
            $c = $um('/ip service', $s);
            $ligado = ($c['disabled'] ?? ($s === 'www-ssl' ? 'yes' : 'no')) !== 'yes';
            if ($ligado && in_array($s, ['telnet', 'ftp'], true)) {
                $this->achar($s, 'media', strtoupper($s).' ligado no roteador', 'Usuário e senha passam sem criptografia.', "/ip service set $s disabled=yes", "/ip service set $s disabled=no");
            }
            $p = (int) ($c['port'] ?? $p);
            if ($ligado && empty($c['address']) && $aberta('tcp', $p)) {
                $exp[] = "$s ($p)";
            }
        }
        if ($exp) {
            $this->achar('gestao_aberta', 'critica', 'Administração do roteador aberta para a internet', 'Qualquer pessoa pode tentar senha ou explorar falhas em: '.implode(', ', $exp).'.',
                '/ip service set winbox address=10.0.0.0/8,172.16.0.0/12,192.168.0.0/16   # repita para os outros serviços', '/ip service set winbox address=""');
        }
        if (($um('/ip dns')['allow-remote-requests'] ?? 'no') === 'yes' && $aberta('udp', 53)) {
            $this->achar('dns_aberto', 'alta', 'DNS do roteador aberto para a internet', 'É usado para atacar terceiros e consome o link do cliente.',
                '/ip firewall raw add chain=prerouting action=drop protocol=udp dst-port=53 dst-address-type=local in-interface-list=WAN comment="SJ-DNS-WAN"', '/ip firewall raw remove [find comment="SJ-DNS-WAN"]');
        }
        foreach (['socks' => ['/ip socks', 'alta', 'Proxy SOCKS ligado', 'Raramente é usado e é marca comum de MikroTik invadido.'], 'proxy' => ['/ip proxy', 'media', 'Proxy web ligado', 'Se estiver aberto, vira ponte para terceiros.'], 'upnp' => ['/ip upnp', 'media', 'UPnP ligado', 'Um programa qualquer da rede pode abrir portas para a internet.']] as $k => [$s, $sev, $tit, $ris]) {
            if (($um($s)['enabled'] ?? 'no') === 'yes') {
                $this->achar($k, $sev, $tit, $ris, "$s set enabled=no", "$s set enabled=yes");
            }
        }
        if (($um('/tool bandwidth-server')['enabled'] ?? 'yes') === 'yes') {
            $this->achar('bandwidth', 'baixa', 'Teste de banda ligado', 'Pode ser usado para encher o link.', '/tool bandwidth-server set enabled=no', '/tool bandwidth-server set enabled=yes');
        }
        if (($um('/snmp')['enabled'] ?? 'no') === 'yes' && ! array_filter($x['/snmp community'] ?? [], fn ($c) => ! empty($c[2]['addresses']) || (! empty($c[2]['name']) && $c[2]['name'] !== 'public')) && $aberta('udp', 161)) {
            $this->achar('snmp_publico', 'media', 'SNMP com a comunidade padrão', 'Mostra detalhes da rede para quem perguntar.', '/snmp community set [find default=yes] name=NOME-SECRETO addresses=IP-DO-MONITOR/32', '/snmp community set [find default=yes] name=public addresses=::/0');
        }
        $this->redirecionamentos(array_map(fn ($r) => ['porta' => $r['to-ports'] ?? $r['dst-port'] ?? '', 'fora' => $r['dst-port'] ?? '', 'destino' => $r['to-addresses'] ?? '', 'restrito' => isset($r['src-address']) || isset($r['src-address-list'])],
            array_filter($ativas('/ip firewall nat'), fn ($r) => ($r['chain'] ?? '') === 'dstnat' && in_array($r['action'] ?? '', ['dst-nat', 'netmap'], true) && ! preg_match('/lan|bridge/i', ($r['in-interface'] ?? '').($r['in-interface-list'] ?? '')))));
        // Regras que não fazem nada.
        $iguais = array_filter(array_count_values(array_map(fn ($r) => preg_replace('/\s*comment=("[^"]*"|\S+)/', '', $r['linha']), $filtro)), fn ($n) => $n > 1);
        if ($iguais) {
            $this->achar('regra_repetida', 'baixa', count($iguais).' regra(s) repetida(s) no firewall', 'Não abre falha, mas atrapalha a manutenção: '.mb_substr(array_key_first($iguais), 0, 150));
        }
        foreach (['input', 'forward'] as $ch) {
            $l = array_values(array_filter($filtro, fn ($r) => ($r['chain'] ?? '') === $ch));
            foreach ($l as $i => $r) {
                if ($barra($r) && ! array_diff_key($r, $soFiltros) && ($n = count($l) - $i - 1) > 0) {
                    $this->achar('regra_morta', 'media', "$n regra(s) de $ch nunca são usadas", 'Estão depois de uma regra que barra tudo. Confira a ordem.');
                    break;
                }
            }
        }
        if (preg_match('/RouterOS (\d+)\.(\d+)/', $t, $m) && (int) $m[1] < 7 && ((int) $m[1] < 6 || (int) $m[2] < 49)) {
            $this->achar('versao', 'alta', "RouterOS antigo ({$m[1]}.{$m[2]})", 'Versões antigas têm falhas conhecidas e exploradas. Atualize com uma cópia da configuração em mãos.', '/system package update check-for-updates');
        }

        return $this->l;
    }

    private function redirecionamentos(array $l): void
    {
        $ruins = [];
        foreach ($l as $r) {
            foreach ($r['restrito'] ? [] : self::PERIGOSAS as $p => $n) {
                if ($r['porta'] !== '' && self::temPorta(str_replace(':', '-', $r['porta']), $p)) {
                    $ruins[] = "$n em {$r['destino']}".($r['fora'] !== '' && $r['fora'] !== $r['porta'] ? " (porta externa {$r['fora']})" : '');
                }
            }
        }
        if ($ruins) {
            $this->achar('porta_perigosa', 'critica', 'Serviço sensível aberto para a internet', implode('; ', array_unique($ruins)).'. É o caminho mais comum de ransomware. Tire o redirecionamento e use VPN, ou limite a um IP de origem.');
        }
    }

    // ---- OPNsense e pfSense, que nasceram do mesmo projeto e guardam a configuração quase igual

    public function opnsense(string $t, string $raiz = 'opnsense'): array
    {
        $pf = $raiz === 'pfsense';
        $adm = $pf ? 'System > Advanced > Admin Access' : 'Sistema > Configurações > Administração';
        $this->l = [];
        // Entidade externa não é carregada; DOCTYPE nem deveria existir aqui.
        $x = str_contains($t, '<!DOCTYPE') ? false : @simplexml_load_string($t, SimpleXMLElement::class, LIBXML_NONET);
        if (! $x || $x->getName() !== $raiz) {
            return $this->l;
        }
        $s = $x->system;
        $gui = (string) $s->webgui->protocol;
        $pgui = (int) ((string) $s->webgui->port ?: ($gui === 'http' ? 80 : 443));
        if ($gui === 'http') {
            $this->achar('gui_http', 'alta', 'Tela de administração sem criptografia', 'A senha passa aberta na rede.', "$adm: escolha HTTPS.", 'No mesmo lugar, volte para HTTP.');
        }
        $ssh = (string) $s->ssh->enabled === 'enabled' || isset($s->enablesshd);
        if ($pf && (string) $s->ssh->enable === 'enabled' && (string) $s->ssh->sshdkeyonly === '') {
            $this->achar('ssh_senha', 'media', 'SSH aceita só a senha', 'Permite tentar senhas. Com chave, isso deixa de funcionar.', "$adm: em SSHd Key Only, escolha Public Key Only. Antes, confirme que a sua chave entra.", 'No mesmo lugar, volte para Password or Public Key.');
        }
        if ($ssh && isset($s->ssh->permitrootlogin) && isset($s->ssh->passwordauth)) {
            $this->achar('ssh_root', 'alta', 'SSH aceita root com senha', 'Alvo comum de ataque de senha.', "$adm: desmarque login de root e login por senha.", 'Marque de novo as duas opções.');
        }
        $wan = fn ($i) => in_array('wan', explode(',', strtolower((string) $i)), true);
        $qualquer = fn ($n) => isset($n->any) || (string) $n->network === 'any';
        $ab = [];
        $tudo = false;
        foreach ($x->filter->rule ?? [] as $r) {
            if (isset($r->disabled) || ! $wan($r->interface) || ((string) $r->type ?: 'pass') !== 'pass' || ! $qualquer($r->source) || isset($r->{'associated-rule-id'})) {
                continue;
            }
            $dst = strtolower((string) $r->destination->network);
            $p = (string) $r->destination->port;
            if ($qualquer($r->destination) && $p === '') {
                $tudo = true;
            } elseif (in_array($dst, ['wanip', '(self)', 'any'], true) || $qualquer($r->destination)) {
                foreach ([$pgui => 'tela de administração', (int) ((string) $s->ssh->port ?: 22) => 'SSH', 53 => 'DNS'] as $n => $nome) {
                    if ($p === '' || self::temPorta(str_replace(':', '-', $p), $n)) {
                        $ab[$nome] = "$nome ($n)";
                    }
                }
            }
        }
        if ($tudo) {
            $this->achar('wan_liberada', 'critica', 'Regra libera tudo que vem da internet', 'O firewall não está filtrando a WAN.', 'Firewall > Regras > WAN: desative a regra de origem e destino "any".', 'Reative a mesma regra.');
        }
        if ($ab) {
            $this->achar('gestao_aberta', 'critica', 'Administração do firewall aberta para a internet', 'Acessível de fora: '.implode(', ', $ab).'.', 'Firewall > Regras > WAN: desative estas regras e acesse pela VPN.', 'Reative as regras.');
        }
        $nat = [];
        foreach ($x->nat->rule ?? [] as $r) {
            if (! isset($r->disabled) && $wan($r->interface)) {
                $nat[] = ['porta' => (string) $r->{'local-port'}, 'fora' => (string) $r->destination->port, 'destino' => (string) $r->target, 'restrito' => ! $qualquer($r->source)];
            }
        }
        $this->redirecionamentos($nat);
        foreach ($x->openvpn->{'openvpn-server'} ?? [] as $v) {
            if (isset($v->disable)) {
                continue;
            }
            $n = (string) $v->description ?: 'porta '.$v->local_port;
            if ((string) $v->mode === 'server_user') {
                $this->achar('ovpn_senha', 'media', "OpenVPN só com senha: $n", 'Quem descobrir uma senha entra na rede. O certificado por usuário barra isso.', 'VPN > OpenVPN > Servers: use Remote Access (SSL/TLS + User Auth). Todos os usuários precisam de um arquivo novo.', 'Volte o modo anterior.');
            }
            if (preg_match('/shared_key/', (string) $v->mode)) {
                $this->achar('ovpn_chave', 'media', "OpenVPN com chave compartilhada: $n", 'O OpenVPN está aposentando este modo, e ele pode parar em uma atualização.', 'Recrie o túnel com SSL/TLS, ou use WireGuard.');
            }
            if (preg_match('/\b(BF-CBC|DES|RC2)/i', $v->data_ciphers.' '.$v->data_ciphers_fallback.' '.$v->crypto)) {
                $this->achar('ovpn_cifra', 'media', "OpenVPN com criptografia antiga: $n", 'BF-CBC e DES têm falhas conhecidas.', 'Deixe só AES-256-GCM, AES-128-GCM e CHACHA20-POLY1305. Confira antes se os clientes antigos aceitam.', 'Adicione de novo a cifra anterior.');
            }
        }
        if ($pf) {
            if ((string) ($x->installedpackages->miniupnpd->config->enable ?? '') !== '') {
                $this->achar('upnp', 'media', 'UPnP ligado', 'Um programa qualquer da rede pode abrir portas para a internet.', 'Services > UPnP: desmarque Enable.', 'Marque de novo.');
            }
            if (isset($x->snmpd->enable) && in_array((string) $x->snmpd->rocommunity, ['', 'public'], true)) {
                $this->achar('snmp_publico', 'media', 'SNMP com a comunidade padrão', 'Mostra detalhes da rede para quem perguntar.', 'Services > SNMP: troque a Read Community String.', 'Volte o nome anterior.');
            }

            return $this->l;
        }
        if ((string) ($x->OPNsense->IDS->general->enabled ?? '') !== '1') {
            $this->achar('sem_ids', 'baixa', 'Detecção de intrusão desligada', 'O OPNsense já traz o Suricata, que reconhece ataques conhecidos.', 'Serviços > Detecção de intrusão: ative e baixe as regras. Consome processador e memória.', 'Desative no mesmo lugar.');
        }

        return $this->l;
    }

    /** O export do RouterOS quebra a linha no meio do valor. */
    public static function juntar(string $t): string
    {
        return preg_replace('/\\\\\r?\n\s*/', '', $t);
    }

    /** Para mostrar na tela: a configuração inteira, sem senhas nem chaves privadas. */
    public static function mascarar(string $t): string
    {
        $t = preg_replace_callback('/(?<![\w-])([a-z0-9-]*(?:password|secret|key|psk|passphrase|community|token)[a-z0-9-]*)=("(?:[^"\\\\]|\\\\.)*"|[^\s"]+)/i', fn ($m) => in_array(strtolower($m[1]), ['public-key', 'host-key', 'host-key-type'], true) || in_array($m[2], ['""', 'yes', 'no'], true) ? $m[0] : $m[1].'=***', self::juntar($t));

        return preg_replace('#<([a-z0-9_-]*(?:pass|passwd|password|secret|key|psk|tls|prv|token|bcrypt|hash)[a-z0-9_-]*)>[^<]+</\1>#i', '<$1>***</$1>', $t);
    }

    /** Para mandar à IA: sem senhas, chaves, usuários nem IP público. */
    public static function limpar(string $t): string
    {
        $t = preg_replace('/\\\\\r?\n\s*/', '', $t);
        $t = preg_replace('/\b([a-z0-9-]*(?:password|secret|key|psk|passphrase|community|user|username|token|serial|software id)[a-z0-9-]*)=("(?:[^"\\\\]|\\\\.)*"|\S+)/i', '$1=***', $t);
        $t = preg_replace('/^#.*(serial|software id).*$/mi', '#', $t);
        $t = preg_replace('#<([a-z0-9_-]*(?:pass|passwd|password|secret|key|psk|tls|prv|crt|apikeys|authorizedkeys|username|token|bcrypt|hash)[a-z0-9_-]*)>.*?</\1>#is', '<$1>***</$1>', $t);
        $t = preg_replace('#<(user|cert|ca)>.*?</\1>#s', '', $t);
        $t = preg_replace_callback('/\b\d{1,3}(?:\.\d{1,3}){3}\b/', fn ($m) => filter_var($m[0], FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) ? 'IP-PUBLICO' : $m[0], $t);
        $t = preg_replace('/\b[\w.+-]+@[\w-]+\.[\w.]+\b/', 'EMAIL', $t);

        return mb_substr($t, 0, 60000);
    }
}

<?php

namespace App\Services;

use App\Models\Dispositivo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Modo direto: o próprio roteador envia a leitura. Só recebe, nunca manda ordem. */
class LeituraDireta
{
    public const INTEGRACAO = ['mikrotik' => 'routeros', 'pfsense' => 'pfsense', 'opnsense' => 'opnsense'];

    public function __construct(private Avaliador $a) {}

    // ---------- Instalação ----------

    public static function url(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    private static function arquivo(string $n, string $token, int $min = 1): string
    {
        $seguro = str_starts_with(self::url(), 'https://');

        return strtr(file_get_contents(resource_path("direto/$n")), ['@MIN@' => (string) $min, '@URL@' => self::url(), '@TOKEN@' => $token, '@CERT@' => $seguro ? ' check-certificate=yes-without-crl' : '']);
    }

    /** O que o técnico cola no equipamento. */
    public static function comando(Dispositivo $d, string $token): string
    {
        $u = self::url().'/api/v1/direto/instalar';
        if ($d->tipo !== 'mikrotik') {
            return "curl -fsS -H \"Authorization: Bearer $token\" $u | sh";
        }
        $pega = fn ($c) => "/tool fetch url=\"$u\" http-header-field=\"Authorization: Bearer $token\" dst-path=sjcyber.rsc$c; :delay 1s; /import file-name=sjcyber.rsc; :do {/file remove sjcyber.rsc} on-error={}";
        if (! str_starts_with($u, 'https://')) {
            return $pega('');
        }
        // O roteador precisa confiar no certificado do painel. A raiz é pública, e só fica se a digital for a certa.
        $f = config('direto.raiz_digital');

        return ":if ([:len [/certificate find where fingerprint=\"$f\"]] = 0) do={/tool fetch url=\"".config('direto.raiz_url')."\" dst-path=sjraiz.pem; :delay 1s; /certificate import file-name=sjraiz.pem passphrase=\"\"; :do {/file remove sjraiz.pem} on-error={}; :if ([:len [/certificate find where fingerprint=\"$f\"]] = 0) do={/certificate remove [find where name~\"sjraiz\"]; :error \"certificado raiz errado\"}}; ".$pega(' check-certificate=yes-without-crl');
    }

    public static function instalador(Dispositivo $d, string $token): string
    {
        return $d->tipo === 'mikrotik' ? self::instaladorRos($d, $token) : self::instaladorBsd($d, $token);
    }

    private static function ros(string $s): string
    {
        return '"'.strtr($s, ['\\' => '\\\\', '"' => '\\"', '$' => '\\$', "\t" => '\\t', "\r" => '', "\n" => '\\r\\n']).'"';
    }

    private static function instaladorRos(Dispositivo $d, string $token): string
    {
        $min = $d->direto_min ?: 1;
        $base = self::arquivo('routeros.rsc', $token, $min);
        $v6 = self::ros(str_replace("#7#\n", '', $base));
        $v7 = self::ros(str_replace("#7#\n", self::arquivo('routeros7.rsc', $token), $base));
        $r = [
            '/system scheduler remove [find where name~"^SJ-DIRETO"]', '/system script remove [find where name~"^SJ-DIRETO"]',
            ':local v [/system resource get version]', ':local m [:tonum [:pick $v 0 [:find $v "."]]]',
            ':if ($m >= 7) do={/system script add name=SJ-DIRETO policy=read,write,test,policy source='.$v7.'} else={/system script add name=SJ-DIRETO policy=read,write,test,policy,ftp source='.$v6.'}',
            '/system scheduler add name=SJ-DIRETO interval='.$min.'m policy=read,write,test,policy,ftp on-event="/system script run SJ-DIRETO"',
        ];
        if ($d->fazer_backup) {
            $h = sprintf('03:%02d:00', $d->id % 60);
            // Chaves e senhas só saem do roteador se o administrador pediu a cópia completa.
            $pol = 'read,write,test,policy,ftp'.($d->copia_completa ? ',sensitive' : '');
            $copia = strtr(self::arquivo('routeros-copia.rsc', $token), ['@SEGREDOS@' => $d->copia_completa ? ' show-sensitive' : '', "#SISTEMA#\n" => $d->copia_completa ? self::arquivo('routeros-sistema.rsc', $token) : '']);
            $r[] = ':local r [:pick $v ([:find $v "."] + 1) [:len $v]]';
            $r[] = ':local n [:tonum [:pick $r 0 2]]';
            $r[] = ':if ([:typeof $n] != "num") do={:set n [:tonum [:pick $r 0 1]]}';
            // Só a partir da 7.13 o roteador consegue ler um arquivo grande em partes.
            $r[] = ':if (($m > 7) or (($m = 7) and ($n >= 13))) do={/system script add name=SJ-DIRETO-COPIA policy='.$pol.' source='.self::ros($copia).'; /system scheduler add name=SJ-DIRETO-COPIA interval=1d start-time='.$h.' policy='.$pol.' on-event="/system script run SJ-DIRETO-COPIA"; :do {/system script run SJ-DIRETO-COPIA} on-error={:put "A copia da configuracao falhou"}} else={:put "A copia da configuracao precisa do RouterOS 7.13"}';
        }
        $r[] = '/system script run SJ-DIRETO';
        $r[] = ':put "Pronto: o roteador ja envia os dados ao painel."';

        return implode("\n", $r)."\n";
    }

    private static function instaladorBsd(Dispositivo $d, string $token): string
    {
        $pf = $d->tipo === 'pfsense';
        $arq = [
            'leitura.php' => file_get_contents($pf ? resource_path('pfsense/leitura.php') : resource_path('direto/opnsense.php')),
            'enviar.sh' => self::arquivo('enviar.sh', $token),
            'chave' => "Authorization: Bearer $token\n",
            'cron.php' => file_get_contents(resource_path('direto/pfsense-cron.php')),
        ];
        $min = $d->id % 60;
        $cada = ($d->direto_min ?: 1) > 1 ? '*/'.$d->direto_min : '*';
        $copia = $d->fazer_backup ? "$min" : 'nao';
        $s = "#!/bin/sh\nset -e\numask 077\n".($pf ? "test -f /etc/inc/config.inc || { echo 'Este comando e para o pfSense.'; exit 1; }\n" : "test -d /usr/local/opnsense || { echo 'Este comando e para o OPNsense.'; exit 1; }\n");
        $s .= "mkdir -p /usr/local/sjcyber\ncd /usr/local/sjcyber\n";
        foreach ($arq as $n => $t) {
            if ($n !== 'cron.php' || $pf) {
                $s .= "/usr/local/bin/php -r 'file_put_contents(\"$n\", gzinflate(base64_decode(\"".base64_encode(gzdeflate($t, 9))."\")));'\n";
            }
        }
        if ($pf) {
            $s .= "printf '#!/bin/sh\\n/usr/local/bin/php /usr/local/sjcyber/cron.php nao nao x && rm -rf /usr/local/sjcyber && echo Removido.\\n' > remover.sh\n/usr/local/bin/php cron.php sim $copia '$cada'\n";
        } else {
            $s .= "{ echo 'PATH=/sbin:/bin:/usr/sbin:/usr/bin:/usr/local/sbin:/usr/local/bin'; echo '$cada * * * * root /bin/sh /usr/local/sjcyber/enviar.sh dados >/dev/null 2>&1'; ".($d->fazer_backup ? "echo '$min 3 * * * root /bin/sh /usr/local/sjcyber/enviar.sh copia >/dev/null 2>&1'; " : '')."} > /tmp/sjcyber.cron\nmkdir -p /usr/local/etc/cron.d\nmv /tmp/sjcyber.cron /usr/local/etc/cron.d/sjcyber\nchmod 600 /usr/local/etc/cron.d/sjcyber\n";
            $s .= "printf '#!/bin/sh\\nrm -f /usr/local/etc/cron.d/sjcyber && rm -rf /usr/local/sjcyber && echo Removido.\\n' > remover.sh\n";
        }

        return $s."/bin/sh enviar.sh dados || { echo 'Instalado, mas o primeiro envio falhou. Confira se este firewall acessa a internet.'; exit 1; }\n".($d->fazer_backup ? "/bin/sh enviar.sh copia || echo 'A copia da configuracao falhou.'\n" : '')."echo 'Pronto: este firewall ja envia os dados ao painel.'\n";
    }

    // ---------- Recepção ----------

    /** O app da rede está lendo este equipamento? Se sim, ele manda: lê mais e também age. */
    public static function appLe(Dispositivo $d): bool
    {
        return $d->dados_app_em && $d->dados_app_em->gt(now()->subMinutes(3));
    }

    private static function appVerifica(Dispositivo $d): bool
    {
        return (bool) $d->maquina?->visto_em?->gt(now()->subMinutes(3));
    }

    public function receber(Dispositivo $d, string $corpo, ?string $ip): void
    {
        $i = strpos($corpo, 'SJ1');
        $ros = $d->tipo === 'mikrotik';
        $j = $i === false ? null : ($ros ? substr($corpo, $i + 4) : json_decode(substr($corpo, $i + 3), true));
        if (! $j || ($ros && ! str_contains($j, "\nfim"))) {
            throw new RuntimeException('Leitura incompleta.');
        }
        $cont = $d->direto_cont ?? [];
        [$dados, $falhas] = $ros ? self::routeros(mb_scrub($j, 'UTF-8'), $cont) : self::firewall($j, $d->tipo, $cont);
        if ($ros && ! isset($dados['dhcp']) && ! str_contains($j, "\nlease_ok")) {
            // Não veio desta vez: vale a última lista.
            $dados += array_intersect_key($d->dados ?? [], ['dhcp' => 1]);
        }
        $this->taxas($dados, $cont);
        DB::transaction(function () use ($d, $dados, $cont, $ip, $falhas) {
            $d->fill(['direto_em' => now(), 'direto_ip' => $ip, 'direto_cont' => $cont]);
            if (! self::appVerifica($d)) {
                $d->fill(['verificado_em' => now(), 'respondeu_em' => now(), 'falhas' => 0, 'resposta_ms' => null, 'perda' => null, 'perdas_seguidas' => 0]);
                $this->presenca($d, true);
                $this->a->resolver($d, 'offline');
            }
            if (! self::appLe($d)) {
                $d->erro_integracao = null;
                $this->a->receberDados($d, $dados);
                foreach ($falhas as $e) {
                    $this->a->registrarEvento($d->cliente_id, null, $d->id, $e + ['tipo' => 'login_falha', 'quantidade' => 1]);
                }
            }
            $d->save();
            $this->a->resolver($d, 'direto');
        });
    }

    private function presenca(Dispositivo $d, bool $ok): void
    {
        $f = ['dispositivo_id' => $d->id, 'inicio' => now()->setTimestamp(intdiv(now()->timestamp, 600) * 600)];
        DB::table('disponibilidade')->insertOrIgnore($f);
        DB::table('disponibilidade')->where($f)->incrementEach(['total' => 1, 'ok' => (int) $ok]);
    }

    /** Todo minuto: quem parou de enviar. */
    public function vigiar(): void
    {
        foreach (Dispositivo::emUso()->with('maquina')->whereNotNull('direto_hash')->whereNotNull('direto_em')->where('direto_em', '<', now()->subSeconds(150))->get() as $d) {
            if (! $d->diretoAtrasado()) {
                continue;
            }
            if (self::appVerifica($d)) {
                // O computador da rede confere se ele está no ar; aqui só faltou o envio.
                $d->direto_em->lt(now()->subMinutes(max(10, 3 * $d->direto_min))) && $d->falhas === 0 && $this->a->abrir($d, 'direto', 'media', 'O envio direto parou: o servidor da rede segue lendo');

                continue;
            }
            $d->update(['verificado_em' => now(), 'falhas' => min($d->falhas + 1, 1000000)]);
            $this->presenca($d, false);
            if ($d->falhas >= Dispositivo::FALHAS) {
                [$nome, , $sev] = Dispositivo::TIPOS[$d->tipo];
                $this->a->abrir($d, 'offline', $sev, "$nome sem contato desde ".$d->direto_em->format('d/m H:i').': sem internet, sem energia ou envio parado');
            }
        }
    }

    /** Bits por segundo, pela diferença entre dois envios. */
    private function taxas(array &$dados, array &$cont): void
    {
        $em = now()->getPreciseTimestamp(3) / 1000;
        $ant = $cont['if'] ?? [];
        $s = $em - ($cont['em'] ?? $em);
        $cont['if'] = [];
        foreach ($dados['interfaces'] as &$i) {
            [$rx, $tx] = $ant[$i['nome']] ?? [null, null];
            $vale = $rx !== null && $s > 1 && $s < 900 && $i['rx'] >= $rx && $i['tx'] >= $tx;
            $i += ['rx_bps' => $vale ? floor(($i['rx'] - $rx) * 8 / $s) : 0, 'tx_bps' => $vale ? floor(($i['tx'] - $tx) * 8 / $s) : 0] + ($vale ? [] : ['nova' => true]);
            $cont['if'][$i['nome']] = [$i['rx'], $i['tx']];
        }
        $cont['em'] = $em;
    }

    // ---------- pfSense e OPNsense ----------

    private static function t(mixed $v, int $n = 100): string
    {
        return is_scalar($v) ? mb_substr(trim((string) $v), 0, $n) : '';
    }

    private static function lista(mixed $v, int $n): array
    {
        return is_array($v) ? array_slice(array_values(array_filter($v, 'is_array')), 0, $n) : [];
    }

    private static function soIp(mixed $s): string
    {
        $s = preg_replace('/^(udp|tcp)[a-z0-9_-]*:/', '', self::t($s));
        if (preg_match('/^\[(.+)\]:\d+$/', $s, $m) || preg_match('/^([\d.]+):\d+$/', $s, $m)) {
            $s = $m[1];
        }

        return filter_var($s, FILTER_VALIDATE_IP) ?: '';
    }

    private static function firewall(array $r, string $tipo, array &$cont): array
    {
        $n = fn ($v) => is_numeric($v) ? max(0, (float) $v) : 0;
        $agora = (int) $n($r['agora'] ?? 0) ?: now()->timestamp;
        $d = ['versao' => Dispositivo::TIPOS[$tipo][0].' '.preg_replace('/^OPNsense\s+/i', '', self::t($r['versao'] ?? '', 80)), 'modelo' => self::t($r['modelo'] ?? ''), 'ligado_ha' => (int) $n($r['ligado_ha'] ?? 0), 'interfaces' => []];
        foreach (['cpu', 'memoria', 'disco'] as $k) {
            if (is_numeric($r[$k] ?? null)) {
                $d[$k] = min(100, $n($r[$k]));
            }
        }
        foreach (self::lista($r['interfaces'] ?? null, 200) as $i) {
            $d['interfaces'][] = ['nome' => self::t($i['nome'] ?? ''), 'tipo' => self::t($i['tipo'] ?? '', 40), 'ativa' => (bool) ($i['ativa'] ?? false), 'rx' => $n($i['rx'] ?? 0), 'tx' => $n($i['tx'] ?? 0)];
        }
        foreach (self::lista($r['gateways'] ?? null, 50) as $g) {
            $e = strtolower(self::t($g['estado'] ?? '').' '.self::t($g['detalhe'] ?? ''));
            $ok = ! str_contains($e, 'down');
            $al = $ok ? (str_contains($e, 'loss') ? 'perda de pacotes' : (str_contains($e, 'delay') ? 'latência alta' : null)) : null;
            $d['gateways'][] = ['nome' => self::t($g['nome'] ?? ''), 'ip' => self::t($g['ip'] ?? '', 60), 'ok' => $ok, 'ms' => $n($g['ms'] ?? 0), 'perda' => $n($g['perda'] ?? 0), 'sem_monitor' => ! empty($g['sem_monitor'])] + ($al ? ['alerta' => $al] : []);
        }
        if (is_array($r['links'] ?? null)) {
            $d['links'] = array_map(fn ($l) => ['nome' => self::t($l['nome'] ?? ''), 'id' => self::t($l['id'] ?? '', 60), 'gateway' => self::t($l['gateway'] ?? '', 60), 'ok' => ! empty($l['ok']), 'uso' => ! empty($l['uso']), 'principal' => ! empty($l['principal'])], self::lista($r['links'], 30));
        }
        if (! empty($r['regras_gw'])) {
            $d['regras_gw'] = (int) $n($r['regras_gw']);
        }
        foreach (self::lista($r['servicos'] ?? null, 200) as $s) {
            $d['servicos'][] = ['nome' => self::t($s['nome'] ?? ''), 'ativo' => ! empty($s['ativo'])];
        }
        foreach (self::lista($r['dhcp'] ?? null, 1000) as $x) {
            $d['dhcp'][] = ['ip' => self::t($x['ip'] ?? '', 45), 'mac' => strtolower(self::t($x['mac'] ?? '', 20)), 'nome' => self::t($x['nome'] ?? ''), 'estado' => self::t($x['estado'] ?? '', 20)];
        }
        if (is_array($r['ovpn'] ?? null)) {
            $d['ovpn_lido'] = true;
            foreach (self::lista($r['ovpn'], 100) as $t) {
                $d['ovpn'][] = ['nome' => self::t($t['nome'] ?? ''), 'papel' => in_array($t['papel'] ?? '', ['cliente', 'ponto'], true) ? $t['papel'] : 'servidor', 'ativo' => ! empty($t['ativo']), 'estado' => self::t($t['estado'] ?? '', 40), 'ip' => self::soIp($t['ip'] ?? ''), 'desde' => (int) $n($t['desde'] ?? 0), 'rx' => $n($t['rx'] ?? 0), 'tx' => $n($t['tx'] ?? 0)];
            }
            foreach (self::lista($r['ovpn_usuarios'] ?? null, 500) as $u) {
                $d['ovpn_usuarios'][] = ['servidor' => self::t($u['servidor'] ?? ''), 'tipo' => 'OpenVPN', 'nome' => self::t($u['nome'] ?? ''), 'ip' => self::soIp($u['ip'] ?? ''), 'ip_vpn' => self::t($u['ip_vpn'] ?? '', 45), 'desde' => (int) $n($u['desde'] ?? 0), 'rx' => $n($u['rx'] ?? 0), 'tx' => $n($u['tx'] ?? 0)];
            }
        }
        foreach (self::lista($r['certificados'] ?? null, 50) as $c) {
            $d['certificados'][] = ['nome' => self::t($c['nome'] ?? ''), 'dias' => intdiv((int) ($c['vence'] ?? 0) - $agora, 86400)];
        }
        foreach (self::lista($r['peers'] ?? null, 300) as $p) {
            $h = (int) $n($p['handshake'] ?? 0);
            $d['peers'][] = ['nome' => self::t($p['nome'] ?? ''), 'interface' => self::t($p['interface'] ?? '', 60), 'chave' => self::t($p['chave'] ?? '', 60), 'endpoint' => self::t($p['endpoint'] ?? '', 60), 'handshake_ha' => $h ? max(0, $agora - $h) : null, 'rx' => $n($p['rx'] ?? 0), 'tx' => $n($p['tx'] ?? 0)];
        }
        $l = array_slice(array_filter(is_array($r['logs'] ?? null) ? $r['logs'] : [], 'is_string'), -60);
        $ev = [];
        if ($l) {
            $d['logs'] = array_map(fn ($x) => self::t($x, 300), $l);
            // Só as linhas novas desde o último envio; na primeira vez, o histórico não vira alerta.
            $novas = ($cont['log'] ?? null) === null ? [] : array_slice($l, ($p = array_search($cont['log'], array_map('sha1', $l), true)) === false ? 0 : $p + 1);
            foreach ($novas as $x) {
                if (preg_match('/authentication error for user \'([^\']*)\' from:? ([0-9a-fA-F.:]+)|Failed \S+ for (?:invalid user )?(\S*) from ([0-9a-fA-F.:]+)/', $x, $m)) {
                    $ev[] = ['usuario' => self::t($m[1].($m[3] ?? '')), 'ip' => self::soIp($m[2].($m[4] ?? '')), 'detalhe' => Dispositivo::TIPOS[$tipo][0]];
                }
            }
            $cont['log'] = sha1(end($l));
        }

        return [$d, $ev];
    }

    // ---------- MikroTik ----------

    /** "1w2d03:04:05" do script e "1w2d3h4m5s" da API. */
    public static function duracao(string $s): int
    {
        $t = 0;
        preg_match_all('/(\d+)(w|d|h|m|s)(?![a-z])/', $s, $l, PREG_SET_ORDER);
        foreach ($l as $x) {
            $t += $x[1] * ['w' => 604800, 'd' => 86400, 'h' => 3600, 'm' => 60, 's' => 1][$x[2]];
        }

        return preg_match('/(\d+):(\d+):(\d+)/', $s, $m) ? $t + $m[1] * 3600 + $m[2] * 60 + $m[3] : $t;
    }

    private static function routeros(string $t, array &$cont): array
    {
        $g = [];
        foreach (explode("\n", $t) as $x) {
            $c = explode("\t", rtrim($x, "\r"));
            $g[$c[0]][] = array_pad(array_slice($c, 1), 12, '');
        }
        $sim = fn ($s) => $s === 'true' || $s === 'yes';
        $n = fn ($s) => is_numeric($s) ? max(0, (float) $s) : 0;
        $d = ['interfaces' => []];
        if ($s = $g['sys'][0] ?? null) {
            $d += ['versao' => 'RouterOS '.self::t($s[0], 80), 'modelo' => self::t($s[1]), 'cpu' => min(100, $n($s[2])), 'ligado_ha' => self::duracao($s[7])];
            foreach (['memoria' => 3, 'disco' => 5] as $k => $p) {
                if ($n($s[$p]) > 0) {
                    $d[$k] = round(($n($s[$p]) - $n($s[$p + 1])) * 100 / $n($s[$p]), 1);
                }
            }
        }
        $nomes = $if = [];
        foreach ($g['if'] ?? [] as $i) {
            $nomes[$i[0]] = $i[6];
            $if[$i[0]] = $i;
            $d['interfaces'][] = ['nome' => self::t($i[0]), 'tipo' => self::t($i[1], 40), 'ativa' => $sim($i[2]), 'desligada' => $sim($i[3]), 'rx' => $n($i[4]), 'tx' => $n($i[5])];
        }
        $d['links'] = self::links($g, $nomes, $sim, $n);
        if (isset($g['ppp_ok'])) {
            $d['ovpn_lido'] = true;
            foreach ($g['ppp'] ?? [] as $p) {
                if (! $tipo = ['ovpn' => 'OpenVPN', 'l2tp' => 'L2TP', 'pptp' => 'PPTP', 'sstp' => 'SSTP'][$p[0]] ?? null) {
                    continue;
                }
                $i = $if["<{$p[0]}-{$p[1]}>"] ?? null;
                $d['ovpn_usuarios'][] = ['servidor' => $tipo, 'tipo' => $tipo, 'nome' => self::t($p[1]), 'ip' => self::soIp($p[2]), 'ip_vpn' => self::t($p[3], 45), 'desde' => now()->timestamp - self::duracao($p[4]), 'rx' => $n($i[4] ?? 0), 'tx' => $n($i[5] ?? 0)];
            }
        }
        foreach ($g['ovpnc'] ?? [] as $o) {
            if (! $sim($o[2])) {
                $d['ovpn'][] = ['nome' => self::t($o[0]), 'papel' => 'cliente', 'ativo' => $sim($o[1]), 'ip' => self::soIp($o[3]), 'rx' => $n($if[$o[0]][4] ?? 0), 'tx' => $n($if[$o[0]][5] ?? 0)];
            }
        }
        foreach ($g['peer'] ?? [] as $p) {
            $d['peers'][] = ['nome' => self::t($p[1] ?: ($p[0] ?: $p[2])), 'chave' => self::t($p[3], 60), 'interface' => self::t($p[4], 60), 'endpoint' => self::t($p[5], 60), 'rx' => $n($p[6]), 'tx' => $n($p[7]), 'handshake_ha' => $p[8] !== '' ? self::duracao($p[8]) : null];
        }
        foreach ($g['lease'] ?? [] as $l) {
            $d['dhcp'][] = ['ip' => self::t($l[0], 45), 'mac' => strtolower(self::t($l[1], 20)), 'nome' => self::t($l[2]), 'estado' => self::t($l[3], 20)];
        }
        $ev = [];
        $visto = $cont['log'] ?? null;
        $maior = $visto ?? 0;
        foreach ($g['log'] ?? [] as $l) {
            $id = hexdec(preg_replace('/[^0-9A-Fa-f]/', '', $l[0]) ?: '0');
            $maior = max($maior, $id);
            // Numeração menor: o roteador reiniciou e começou de novo.
            if ($visto !== null && $id > $visto && preg_match('/login failure for user (.*) from ([0-9a-fA-F.:]+)/', $l[3], $m)) {
                $ev[] = ['usuario' => self::t($m[1]), 'ip' => self::soIp($m[2]), 'detalhe' => 'MikroTik'];
            }
            // O próprio envio deixaria uma linha por minuto.
            if (! str_contains($l[3], '/api/v1/direto') && ! preg_match('/^(Download from|fetch:)/i', $l[3])) {
                $d['logs'][] = self::t($l[1].' '.ltrim($l[2], ',').': '.$l[3], 300);
            }
        }
        $ids = array_map(fn ($l) => hexdec(preg_replace('/[^0-9A-Fa-f]/', '', $l[0]) ?: '0'), $g['log'] ?? []);
        $cont['log'] = $ids && max($ids) < $maior ? max($ids) : $maior;

        return [$d, $ev];
    }

    /** As mesmas regras do app: rotas padrão, mais os links que sumiram por terem caído. */
    private static function links(array $g, array $nomes, callable $sim, callable $n): array
    {
        $por = [];
        foreach ($g['rota'] ?? [] as $r) {
            [$gw, $prox, $dist, $ativa, $des, $ina, $tab, $marca, $st, $com] = $r;
            if (($tab !== '' && $tab !== 'main') || $marca !== '' || $sim($des) || str_starts_with($com, 'SJ-LINK')) {
                continue;
            }
            $ifc = str_contains($prox, '%') ? substr(strrchr($prox, '%'), 1) : (preg_match('/ via +(\S+)/', $st, $m) ? $m[1] : ($prox !== '' ? $prox : ltrim((string) strrchr($gw, '%'), '%')));
            if (! isset($nomes[$ifc])) {
                $ifc = $gw;
            }
            $x = ['id' => $ifc, 'gateway' => $gw, 'ok' => ! $sim($ina) && ($sim($ativa) || $prox !== '' || $st !== ''), 'uso' => $sim($ativa), 'd' => (int) $n($dist)];
            $a = $por[$ifc] ?? null;
            if (! $a || ($x['uso'] && ! $a['uso']) || ($x['uso'] === $a['uso'] && $x['d'] < $a['d'])) {
                $por[$ifc] = $x;
            }
        }
        foreach ($g['dhcpc'] ?? [] as [$i, $des, $add, $dist]) {
            if (! $sim($des) && ! in_array($add, ['no', 'false'], true)) {
                $por[$i] ??= ['id' => $i, 'gateway' => '', 'ok' => false, 'uso' => false, 'd' => max(1, (int) $n($dist))];
            }
        }
        foreach ($g['pppoe'] ?? [] as [$i, $des, $add, $dist]) {
            if (! $sim($des) && $sim($add)) {
                $por[$i] ??= ['id' => $i, 'gateway' => '', 'ok' => false, 'uso' => false, 'd' => max(1, (int) $n($dist))];
            }
        }
        usort($por, fn ($a, $b) => [$a['d'], $a['id']] <=> [$b['d'], $b['id']]);

        return array_map(fn ($x, $k) => ['nome' => self::t(! empty($nomes[$x['id']]) ? $nomes[$x['id']]." ({$x['id']})" : $x['id']), 'id' => self::t($x['id'], 60), 'gateway' => self::t($x['gateway'], 60), 'ok' => $x['ok'], 'uso' => $x['uso'], 'principal' => $k === 0], $por, array_keys($por));
    }

    public static function novaChave(Dispositivo $d): string
    {
        $t = Str::random(48);
        $d->update(['direto_hash' => hash('sha256', $t), 'direto_desde' => now(), 'direto_em' => null, 'direto_ip' => null, 'direto_cont' => null, 'integracao' => self::INTEGRACAO[$d->tipo]]);

        return $t;
    }
}

<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Throwable;

/** Consultas feitas do servidor do painel para a internet. Nunca para dentro da rede dele. */
class Sonda
{
    public static function publico(string $ip): bool
    {
        // 100.64.0.0/10 é o CGNAT: o PHP não o trata como privado.
        return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) && ! preg_match('/^(100\.(6[4-9]|[7-9]\d|1[01]\d|12[0-7])\.|22[4-9]\.|23\d\.)/', $ip) && ! preg_match('/^(::|f[cdef])/i', $ip);
    }

    /** Só devolve endereço público: assim ninguém usa o painel para alcançar a rede interna da VPS. */
    public function ip(string $nome): ?string
    {
        if (filter_var($nome, FILTER_VALIDATE_IP)) {
            return self::publico($nome) ? $nome : null;
        }
        foreach ([DNS_A => 'ip', DNS_AAAA => 'ipv6'] as $tipo => $campo) {
            $l = $this->dns($nome, $tipo) ?: [];
            $ips = array_column($l, $campo);
            if ($ips) {
                return array_filter($ips, fn ($i) => ! self::publico($i)) ? null : $ips[0];
            }
        }

        return null;
    }

    /** Nulo quando o DNS não respondeu; lista vazia quando o registro não existe. */
    public function dns(string $nome, int $tipo): ?array
    {
        $l = @dns_get_record(rtrim($nome, '.').'.', $tipo);

        return $l === false ? null : $l;
    }

    public function txt(string $nome): ?array
    {
        $l = $this->dns($nome, DNS_TXT);

        return $l === null ? null : array_values(array_filter(array_map(fn ($x) => trim((string) ($x['txt'] ?? '')), $l)));
    }

    /** Portas TCP que aceitam conexão. Todas de uma vez, sem enviar nenhum dado. */
    public function portas(string $ip, array $portas, float $segundos = 4): array
    {
        $h = str_contains($ip, ':') ? "[$ip]" : $ip;
        $s = [];
        foreach ($portas as $p) {
            if ($c = @stream_socket_client("tcp://$h:$p", $e, $m, $segundos, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT)) {
                $s[$p] = $c;
            }
        }
        $abertas = [];
        $fim = microtime(true) + $segundos;
        while ($s && ($falta = $fim - microtime(true)) > 0) {
            $r = null;
            $w = $x = $s;
            if (! @stream_select($r, $w, $x, (int) $falta, (int) (fmod($falta, 1) * 1e6))) {
                break;
            }
            foreach ($w + $x as $p => $c) {
                if (@stream_socket_get_name($c, true)) {
                    $abertas[] = $p;
                }
                fclose($c);
                unset($s[$p]);
            }
        }
        array_map('fclose', $s);
        sort($abertas);

        return $abertas;
    }

    /** O próprio painel está com internet? Sem isso, todo site pareceria fora do ar. */
    public function temInternet(): bool
    {
        return $this->portas('1.1.1.1', [443], 3) || $this->portas('8.8.8.8', [443], 3);
    }

    /** @return array{ok: bool, ms: ?int, erro: ?string} */
    public function site(string $host): array
    {
        if (! $ip = $this->ip($host)) {
            return ['ok' => false, 'ms' => null, 'erro' => 'O endereço não existe no DNS'];
        }
        $t = microtime(true);
        try {
            $r = Http::timeout(20)->connectTimeout(8)->withUserAgent('Mozilla/5.0 (compatible; SaoJoseMonitor)')
                ->withOptions(['allow_redirects' => false, 'curl' => [CURLOPT_RESOLVE => ["$host:443:".(str_contains($ip, ':') ? "[$ip]" : $ip)]], 'progress' => function ($total, $lido) {
                    // Página enorme não interessa: já respondeu.
                    return $lido > 3_000_000 ? 1 : 0;
                }])->get("https://$host/");
        } catch (Throwable $e) {
            $m = $e->getMessage();

            return ['ok' => str_contains($m, 'error 42:'), 'ms' => null, 'erro' => match (true) {
                str_contains($m, 'error 42:') => null,
                str_contains($m, 'error 28:') => 'Demorou demais para responder',
                (bool) preg_match('/error (60|51|35|58|83):/', $m) => 'Certificado inválido ou vencido',
                str_contains($m, 'error 7:') => 'O servidor não aceita conexão',
                default => 'Não abriu',
            }];
        }
        $c = $r->status();

        return ['ok' => $c < 500 && $c !== 404, 'ms' => (int) ((microtime(true) - $t) * 1000), 'erro' => $c >= 500 ? "O site responde com erro $c" : ($c === 404 ? 'Página inicial não encontrada (erro 404)' : null)];
    }

    /** Vencimento do certificado, mesmo que ele já esteja vencido. */
    public function certificado(string $host): ?string
    {
        if (! $ip = $this->ip($host)) {
            return null;
        }
        $x = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => false, 'verify_peer_name' => false, 'peer_name' => $host, 'SNI_enabled' => true]]);
        $s = @stream_socket_client('ssl://'.(str_contains($ip, ':') ? "[$ip]" : $ip).':443', $e, $m, 10, STREAM_CLIENT_CONNECT, $x);
        if (! $s) {
            return null;
        }
        $c = openssl_x509_parse(stream_context_get_params($s)['options']['ssl']['peer_certificate']);
        fclose($s);

        return isset($c['validTo_time_t']) ? date('Y-m-d H:i:s', $c['validTo_time_t']) : null;
    }

    /** Vencimento do registro do domínio, pelo serviço público dos registros (RDAP). */
    public function vencimento(string $dominio): ?string
    {
        $base = str_ends_with($dominio, '.br') ? 'https://rdap.registro.br/domain/' : 'https://rdap.org/domain/';
        try {
            $r = Http::timeout(20)->connectTimeout(8)->accept('application/rdap+json')->get($base.$dominio);
        } catch (Throwable) {
            return null;
        }
        $v = collect($r->ok() ? $r->json('events') : [])->firstWhere('eventAction', 'expiration')['eventDate'] ?? null;

        return $v && ($t = strtotime($v)) ? date('Y-m-d H:i:s', $t) : null;
    }
}

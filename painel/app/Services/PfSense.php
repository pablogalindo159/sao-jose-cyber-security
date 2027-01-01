<?php

namespace App\Services;

use App\Models\Dispositivo;

/** Chave de acesso do pfSense: lê a situação e, com ações permitidas, troca o link padrão. Só vale a partir da máquina do cliente. */
class PfSense
{
    public const PREFIXO = 'ed25519:';

    public static function novaChave(): string
    {
        return self::PREFIXO.base64_encode(random_bytes(32));
    }

    private static function campo(string $s): string
    {
        return pack('N', strlen($s)).$s;
    }

    /** IPs da rede interna da máquina que consulta. */
    public static function origens(Dispositivo $d): array
    {
        return collect($d->maquina?->inventario['rede'] ?? [])->flatMap(fn ($r) => $r['ips'] ?? [])
            ->filter(fn ($ip) => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE))->unique()->values()->all();
    }

    /** Linha para o campo "Authorized SSH Keys". O comando fica preso à chave: ela não abre terminal. */
    public static function linha(Dispositivo $d, array $origens): string
    {
        $pub = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair(base64_decode(substr((string) $d->int_senha, strlen(self::PREFIXO)))));
        $php = preg_replace('/^<\?php\s*/', '', file_get_contents(resource_path('pfsense/leitura.php')));
        if ($d->permite_acoes) {
            $php = str_replace('$trocar = false;', '$trocar = true;', $php);
        }
        $cmd = '/usr/local/bin/php -r \"eval(gzinflate(base64_decode(\''.base64_encode(gzdeflate($php, 9)).'\')));\"';

        return 'restrict,from="'.implode(',', $origens).'",command="'.$cmd.'" ssh-ed25519 '.base64_encode(self::campo('ssh-ed25519').self::campo($pub)).' sao-jose-cyber-security';
    }
}

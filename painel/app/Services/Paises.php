<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * País em que um IPv4 está registrado, pelas listas públicas dos cinco registros da internet.
 * Consulta local: nenhum IP de cliente é enviado para fora.
 */
class Paises
{
    private const TAM = 10; // início, fim e sigla

    public static function arquivo(): string
    {
        return config('externo.paises') ?: storage_path('app/paises.bin');
    }

    public function baixar(): int
    {
        $l = [];
        foreach (config('externo.registros') as $r) {
            // Em disco: cada lista tem dezenas de megabytes.
            $tmp = tempnam(sys_get_temp_dir(), 'sj');
            Http::timeout(180)->connectTimeout(20)->retry(2, 2000)->sink($tmp)->get("https://ftp.lacnic.net/pub/stats/$r/delegated-$r-extended-latest")->throw();
            $n = count($l);
            $f = fopen($tmp, 'rb');
            while (($x = fgets($f)) !== false) {
                $c = explode('|', rtrim($x));
                // A lista completa traz também os blocos livres, sem dono.
                if (($c[2] ?? '') === 'ipv4' && in_array($c[6] ?? '', ['allocated', 'assigned'], true) && preg_match('/^[A-Z]{2}$/', $c[1]) && ($i = ip2long($c[3] ?? '')) !== false && (int) $c[4] > 0) {
                    $l[] = pack('NN', $i, $i + (int) $c[4] - 1).$c[1]; // ordena igual aos números
                }
            }
            fclose($f);
            unlink($tmp);
            if (count($l) === $n) {
                throw new RuntimeException("A lista $r veio vazia.");
            }
        }
        sort($l, SORT_STRING);
        // Troca de uma vez: quem estiver lendo nunca vê o arquivo pela metade.
        file_put_contents(self::arquivo().'.novo', implode('', $l));
        rename(self::arquivo().'.novo', self::arquivo());

        return count($l);
    }

    public function de(?string $ip): ?string
    {
        $n = $ip ? ip2long($ip) : false;
        if ($n === false || ! Sonda::publico($ip) || ! $f = @fopen(self::arquivo(), 'rb')) {
            return null;
        }
        $ini = 0;
        $fim = intdiv(fstat($f)['size'], self::TAM) - 1;
        $r = null;
        while ($ini <= $fim) {
            $m = intdiv($ini + $fim, 2);
            fseek($f, $m * self::TAM);
            $x = unpack('Ni/Nf/a2p', fread($f, self::TAM));
            if ($n < $x['i']) {
                $fim = $m - 1;
            } elseif ($n > $x['f']) {
                $ini = $m + 1;
            } else {
                $r = $x['p'];
                break;
            }
        }
        fclose($f);

        return $r;
    }

    public static function nome(string $sigla): string
    {
        return \Locale::getDisplayRegion("-$sigla", 'pt_BR') ?: $sigla;
    }
}

<?php

namespace App\Services;

use App\Models\Ajuste;
use App\Models\Maquina;
use Illuminate\Support\Carbon;

/** Backup do próprio painel: feito pelo backup.sh na VPS, já cifrado, e guardado também em uma máquina de fora. */
class CopiaPainel
{
    public const NOME = '/^sjcyber-\d{8}-\d{4}\.tar\.gpg$/';

    public static function pasta(): string
    {
        return config('sj.copias') ?: base_path('copias');
    }

    /** @return array{arquivo: string, sha256: string, tamanho: int, em: Carbon}|null */
    public function ultima(): ?array
    {
        $f = self::pasta().'/ultimo.json';
        $d = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
        if (! preg_match(self::NOME, $d['arquivo'] ?? '') || ! is_file(self::pasta().'/'.$d['arquivo'])) {
            return null;
        }

        return ['arquivo' => $d['arquivo'], 'sha256' => (string) $d['sha256'], 'tamanho' => (int) filesize(self::pasta().'/'.$d['arquivo']), 'em' => Carbon::createFromTimestamp((int) $d['em'])];
    }

    public function para(Maquina $m): ?array
    {
        return (int) Ajuste::ler('copia_maquina') === $m->id && ($u = $this->ultima()) ? ['arquivo' => $u['arquivo'], 'sha256' => $u['sha256']] : null;
    }

    public function receber(Maquina $m, ?array $e): void
    {
        if (! $e || (int) Ajuste::ler('copia_maquina') !== $m->id) {
            return;
        }
        $n = ['copia_erro' => $e['erro'] ?? '', 'copia_pasta' => $e['pasta'] ?? ''];
        if (! empty($e['arquivo']) && $e['arquivo'] !== Ajuste::ler('copia_arquivo')) {
            $n += ['copia_arquivo' => $e['arquivo'], 'copia_em' => now()->toIso8601String()];
        }
        if (collect($n)->contains(fn ($v, $k) => Ajuste::ler($k) !== $v)) {
            Ajuste::gravar($n);
        }
    }

    public function conferir(Avaliador $a): void
    {
        $u = $this->ultima();
        $velho = ! $u || $u['em']->lt(now()->subHours(36));
        $velho ? $a->abrirChave('painel:backup', [], 'painel_bkp', 'alta', 'Backup deste painel '.($u ? 'parado desde '.$u['em']->format('d/m H:i') : 'não está ligado'), 'monitoramento') : $a->resolverChave('painel:backup');
        $em = Ajuste::ler('copia_em') ?: Ajuste::ler('copia_desde');
        Ajuste::ler('copia_maquina') && $em && Carbon::parse($em)->lt(now()->subHours(50))
            ? $a->abrirChave('painel:copia', [], 'painel_copia', 'alta', 'Cópia do painel fora da VPS parada há mais de 2 dias', 'monitoramento') : $a->resolverChave('painel:copia');
    }
}

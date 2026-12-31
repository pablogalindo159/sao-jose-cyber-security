<?php

namespace App\Services;

use App\Models\Copia;
use App\Models\Dispositivo;
use App\Models\Evento;

/** Guarda as versões da configuração dos roteadores e avisa quando algo muda. */
class Copiador
{
    public function __construct(private Avaliador $avaliador) {}

    public function receber(Dispositivo $d, string $conteudo, ?string $chaveSsh): array
    {
        if (strlen($conteudo) < 50) {
            return ['ok' => false, 'texto' => 'A configuração veio vazia.'];
        }
        if (! mb_check_encoding($conteudo, 'UTF-8')) {
            $conteudo = mb_convert_encoding($conteudo, 'UTF-8', 'Windows-1252');
        }
        // O OPNsense grava data e autor em <revision> a cada mudança; isso sozinho não é diferença.
        $hash = hash('sha256', preg_replace('#<revision>.*?</revision>#s', '', $conteudo));
        $ant = Copia::where('dispositivo_id', $d->id)->latest('id')->first();
        $d->update(['backup_em' => now(), 'ssh_fixado' => $d->ssh_fixado ?? ($chaveSsh ? strtolower($chaveSsh) : null)]);
        if ($ant?->hash === $hash) {
            return ['ok' => true, 'texto' => 'Sem mudanças desde a última cópia.'];
        }
        Copia::create(['dispositivo_id' => $d->id, 'hash' => $hash, 'conteudo' => $conteudo, 'tamanho' => strlen($conteudo)]);
        $manter = Copia::where('dispositivo_id', $d->id)->latest('id')->limit(config('sj.copias_guardadas'))->pluck('id');
        Copia::where('dispositivo_id', $d->id)->whereNotIn('id', $manter)->delete();
        rescue(fn () => app(Vulnerabilidades::class)->analisar($d));
        if (! $ant) {
            return ['ok' => true, 'texto' => 'Primeira cópia guardada.'];
        }
        Evento::create(['cliente_id' => $d->cliente_id, 'dispositivo_id' => $d->id, 'tipo' => 'config_alterada', 'detalhe' => 'Diferente da cópia de '.$ant->created_at->format('d/m/Y H:i'), 'quantidade' => 1, 'ocorrido_em' => now()]);
        $this->avaliador->abrir($d, 'cfg', 'baixa', 'Configuração alterada: confira se foi a sua equipe', 'seguranca');

        return ['ok' => true, 'texto' => 'Nova versão guardada: a configuração mudou.'];
    }

    /** Linhas que saíram e entraram entre duas versões. */
    public static function diferenca(string $a, string $b): array
    {
        $x = preg_split('/\R/', $a);
        $y = preg_split('/\R/', $b);
        $cx = array_count_values($x);
        $cy = array_count_values($y);
        $so = function (array $l, array $outro) {
            $r = [];
            foreach ($l as $n => $t) {
                if (($outro[$t] ?? 0) > 0) {
                    $outro[$t]--;
                } elseif (trim($t) !== '') {
                    $r[] = [$n + 1, $t];
                }
            }

            return array_slice($r, 0, 500);
        };

        return ['saiu' => $so($x, $cy), 'entrou' => $so($y, $cx)];
    }
}

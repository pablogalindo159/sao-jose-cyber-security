<?php

namespace App\Services;

use App\Models\Copia;
use App\Models\Dispositivo;
use App\Models\Evento;

/** Guarda as versões da configuração dos roteadores e avisa quando algo muda. */
class Copiador
{
    public function __construct(private Avaliador $avaliador) {}

    public function receber(Dispositivo $d, string $conteudo, ?string $chaveSsh, bool $completa = false): array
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
        Copia::create(['dispositivo_id' => $d->id, 'hash' => $hash, 'conteudo' => $conteudo, 'tamanho' => strlen($conteudo), 'completa' => $completa]);
        $manter = Copia::where('dispositivo_id', $d->id)->latest('id')->limit(config('sj.copias_guardadas'))->pluck('id');
        Copia::where('dispositivo_id', $d->id)->whereNotIn('id', $manter)->delete();
        rescue(fn () => app(Vulnerabilidades::class)->analisar($d));
        if (! $ant) {
            return ['ok' => true, 'texto' => 'Primeira cópia guardada.'];
        }
        if ($ant->completa !== $completa) {
            // Só passou a vir com as senhas, ou deixou de vir: ninguém mexeu no roteador.
            return ['ok' => true, 'texto' => 'Nova versão guardada.'];
        }
        Evento::create(['cliente_id' => $d->cliente_id, 'dispositivo_id' => $d->id, 'tipo' => 'config_alterada', 'detalhe' => 'Diferente da cópia de '.$ant->created_at->format('d/m/Y H:i'), 'quantidade' => 1, 'ocorrido_em' => now()]);
        $this->avaliador->abrir($d, 'cfg', 'baixa', 'Configuração alterada: confira se foi a sua equipe', 'seguranca');

        return ['ok' => true, 'texto' => 'Nova versão guardada: a configuração mudou.'];
    }

    /** Arquivo de restauração do MikroTik. Muda todo dia, mesmo sem mexerem em nada: acompanha a versão mais nova. */
    public function sistema(Dispositivo $d, string $b): array
    {
        // Cabeçalho do arquivo sem senha: assinatura e tamanho total. Se cortou no caminho, o tamanho não bate.
        if (strlen($b) < 100 || substr($b, 0, 4) !== "\x88\xAC\xA1\xB1" || unpack('V', $b, 4)[1] !== strlen($b)) {
            return ['ok' => false, 'texto' => 'Arquivo de restauração incompleto.'];
        }
        if (! $c = Copia::where('dispositivo_id', $d->id)->latest('id')->first()) {
            return ['ok' => false, 'texto' => 'Falta a cópia da configuração.'];
        }
        $c->update(['sistema' => base64_encode($b), 'sistema_tam' => strlen($b), 'sistema_em' => now()]);
        $manter = Copia::where('dispositivo_id', $d->id)->whereNotNull('sistema_em')->latest('id')->limit(10)->pluck('id');
        Copia::where('dispositivo_id', $d->id)->whereNotNull('sistema_em')->whereNotIn('id', $manter)->update(['sistema' => null, 'sistema_tam' => null, 'sistema_em' => null]);

        return ['ok' => true, 'texto' => 'Arquivo de restauração guardado.'];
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

<?php

namespace App\Services;

use App\Models\Ajuste;
use App\Models\Auditoria;
use App\Models\Maquina;
use Illuminate\Support\Carbon;

/** Versão nova do app: primeiro em poucas máquinas, um dia depois nas outras. */
class Versoes
{
    private const ESPERA = 24;

    public static function arquivo(): array
    {
        $f = config('sj.versoes') ?: base_path('instaladores/versao.json');

        return is_file($f) ? (json_decode(file_get_contents($f), true) ?: []) : [];
    }

    public static function nova(): ?string
    {
        return collect(self::arquivo())->pluck('versao')->filter()->first();
    }

    /** O que esta máquina deve instalar agora, ou null. */
    public function para(Maquina $m, string $versao): ?array
    {
        $arq = ($m->inventario['arquitetura'] ?? 'amd64') === 'arm64' ? 'arm64' : 'amd64';
        $v = self::arquivo()[$m->sistema.'-'.$arq] ?? null;
        if (! $v || ! version_compare($v['versao'], $versao, '>')) {
            return null;
        }
        $this->conhecer($v['versao']);
        if (Ajuste::ler('upd_forcar') === $v['versao'].':'.$m->id) {
            return $v + ['forcar' => true];
        }

        return $m->recusou_versao !== $v['versao'] && ($this->liberada($v['versao']) || (Ajuste::ler('upd_pausada') !== $v['versao'] && $this->primeira($m))) ? $v : null;
    }

    private function conhecer(string $v): void
    {
        if (Ajuste::ler('upd_versao') !== $v) {
            Ajuste::gravar(['upd_versao' => $v, 'upd_vista_em' => now()->toIso8601String(), 'upd_liberada' => '', 'upd_pausada' => '', 'upd_forcar' => '']);
        }
    }

    public function liberada(string $v): bool
    {
        if (Ajuste::ler('upd_liberada') === $v) {
            return true;
        }
        if (Ajuste::ler('upd_pausada') === $v || Ajuste::ler('upd_versao') !== $v || Carbon::parse(Ajuste::ler('upd_vista_em'))->gt(now()->subHours(self::ESPERA))) {
            return false;
        }
        // Só libera sozinha se alguma das primeiras já está usando há um tempo.
        if (! Maquina::emUso()->where('versao_app', $v)->where('visto_em', '>', now()->subHours(self::ESPERA))->exists()) {
            return false;
        }
        Ajuste::gravar(['upd_liberada' => $v]);
        Auditoria::registrar('Versão do app liberada', $v, [], 'Sistema');

        return true;
    }

    /** As marcadas como teste. Sem nenhuma marcada, uma em cada dez, e sempre pelo menos uma estação. */
    private function primeira(Maquina $m): bool
    {
        if ($m->piloto) {
            return true;
        }
        if (Maquina::emUso()->where('piloto', true)->exists() || $m->tipo === 'servidor') {
            return false;
        }

        return $m->id % 10 === 0 || $m->id === Maquina::emUso()->where('tipo', 'estacao')->where('visto_em', '>', now()->subMinutes(10))->min('id');
    }

    /** O app contou que uma versão não funcionou ali e voltou à anterior. */
    public function recusa(Maquina $m, ?string $v, string $atual, Avaliador $a): void
    {
        if ($v && $v !== $m->recusou_versao) {
            $m->recusou_versao = $v;
            if (Ajuste::ler('upd_versao') === $v && Ajuste::ler('upd_liberada') !== $v) {
                Ajuste::gravar(['upd_pausada' => $v]);
            }
            Auditoria::registrar('Atualização do app recusada', $m->cliente->nome.' / '.$m->titulo(), ['versao' => $v, 'ficou_em' => $atual], 'App no cliente');
            $a->abrir($m, 'upd_app', 'alta', "A versão $v do app não funcionou aqui; ficou na $atual");
        } elseif (! $v && $m->recusou_versao && version_compare($atual, $m->recusou_versao, '>=')) {
            $m->recusou_versao = null;
            $a->resolver($m, 'upd_app');
        }
    }
}

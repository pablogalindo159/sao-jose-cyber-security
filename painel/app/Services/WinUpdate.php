<?php

namespace App\Services;

use App\Models\AtualizacaoWindows;
use App\Models\Auditoria;
use App\Models\Manutencao;
use App\Models\Maquina;

/** Agenda e acompanha a instalação das atualizações do Windows. Quem instala é o app. */
class WinUpdate
{
    private const MOTIVO = 'Atualização do Windows';

    public function __construct(private Avaliador $avaliador) {}

    /** O pedido que vale agora para esta máquina. */
    public function para(Maquina $m, string $versao): ?array
    {
        $a = AtualizacaoWindows::vivas()->where('maquina_id', $m->id)->where('quando', '<=', now())->orderBy('quando')->first();
        if (! $a || ($a->estado === 'agendada' && ($a->limite->isPast() || version_compare($versao, AtualizacaoWindows::VERSAO_APP, '<')))) {
            return null;
        }

        return ['id' => $a->id, 'que' => $a->que, 'reiniciar' => $a->reiniciar, 'limite' => $a->limite->timestamp];
    }

    public function receber(Maquina $m, ?array $e): void
    {
        $a = $e ? AtualizacaoWindows::vivas()->where('maquina_id', $m->id)->find($e['id']) : null;
        if (! $a) {
            return;
        }
        $antes = $a->estado;
        $a->update(['visto_em' => now(), 'dados' => collect($e)->only(['feitas', 'total', 'itens', 'falta', 'reiniciou', 'erro'])->all(),
            'estado' => ['buscando' => 'rodando', 'instalando' => 'rodando', 'reiniciando' => 'reiniciando', 'pronto' => 'pronta', 'erro' => 'erro'][$e['fase']]]);
        if ($a->estado === 'reiniciando' && $antes !== 'reiniciando') {
            // Dez minutos de aviso na tela e o tempo do reinício: nesse período, sumir é esperado.
            Manutencao::create(['cliente_id' => $m->cliente_id, 'maquina_id' => $m->id, 'motivo' => self::MOTIVO, 'ate' => now()->addMinutes(50)]);
        }
        if (in_array($a->estado, ['pronta', 'erro'], true)) {
            $this->encerrar($a);
        }
    }

    /** Fecha, avisa se falhou e marca a próxima semana. */
    private function encerrar(AtualizacaoWindows $a): void
    {
        $m = $a->maquina;
        Manutencao::valendo()->where('maquina_id', $m->id)->where('motivo', self::MOTIVO)->whereNull('user_id')->update(['ate' => now()]);
        $this->avaliador->resolver($m, 'winvolta');
        if ($a->estado === 'pronta' && ! $a->falhas()) {
            $this->avaliador->resolver($m, 'winupd');
        } elseif ($a->estado !== 'perdida') {
            $this->avaliador->abrir($m, 'winupd', 'media', 'Atualização do Windows: '.($a->resumo() ?: 'falhou'));
        }
        Auditoria::registrar('Atualização do Windows: '.AtualizacaoWindows::ESTADOS[$a->estado][1], $m->cliente->nome.' / '.$m->titulo(), ['resultado' => $a->resumo()], 'Sistema');
        if ($a->semanal && ! $m->desvinculada_em) {
            $q = $a->quando->copy();
            do {
                $q->addWeek();
            } while ($q->isPast());
            AtualizacaoWindows::create($a->only(['maquina_id', 'user_id', 'que', 'reiniciar', 'semanal']) + ['quando' => $q, 'limite' => $q->copy()->addHours(AtualizacaoWindows::HORAS)]);
        }
    }

    public function cancelar(AtualizacaoWindows $a): bool
    {
        if ($a->estado === 'rodando') {
            // Cortar no meio estraga o Windows: termina de instalar, mas não reinicia nem repete.
            $a->update(['reiniciar' => false, 'semanal' => false]);

            return false;
        }
        if ($a->estado === 'reiniciando') {
            Manutencao::valendo()->where('maquina_id', $a->maquina_id)->where('motivo', self::MOTIVO)->whereNull('user_id')->update(['ate' => now()]);
        }
        $a->update(['estado' => 'cancelada', 'semanal' => false]);

        return true;
    }

    public function conferir(): void
    {
        foreach (AtualizacaoWindows::vivas()->with('maquina.cliente')->where('quando', '<=', now())->get() as $a) {
            $visto = $a->visto_em ?? $a->quando;
            if ($a->maquina->desvinculada_em) {
                $a->update(['estado' => 'cancelada', 'semanal' => false]);
            } elseif ($a->estado === 'agendada' && $a->limite->isPast()) {
                $a->update(['estado' => 'perdida']);
                $this->encerrar($a);
            } elseif ($a->estado === 'rodando' && $visto->lt(now()->subHours(6))) {
                $a->update(['estado' => 'erro', 'dados' => ['erro' => 'O computador parou de responder durante a instalação.'] + ($a->dados ?? [])]);
                $this->encerrar($a);
            } elseif ($a->estado === 'reiniciando' && $visto->lt(now()->subMinutes(45)) && ! $a->maquina->online()) {
                $this->avaliador->abrir($a->maquina, 'winvolta', $a->maquina->tipo === 'servidor' ? 'critica' : 'alta', 'Não voltou depois de reiniciar para atualizar o Windows', 'seguranca');
            }
        }
    }
}

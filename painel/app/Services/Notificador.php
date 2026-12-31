<?php

namespace App\Services;

use App\Models\Ajuste;
use App\Models\Aviso;
use App\Models\EnvioExterno;
use App\Models\Incidente;
use App\Models\Plantao;
use App\Models\Protecao;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** Coloca avisos na fila e envia por WhatsApp (Evolution API) e e-mail. */
class Notificador
{
    private const PESO = ['critica' => 0, 'alta' => 1, 'media' => 2, 'baixa' => 3];

    public function abertura(Incidente $i): void
    {
        $this->externo('incidente.aberto', $i);
        foreach (['wa', 'mail'] as $canal) {
            // Falta de link não é urgente, mas foi pedido para avisar sempre: no máximo um aviso até resolver.
            $sempre = $i->tipo === 'link_contratar';
            if (Ajuste::ler($canal.'_ativo') !== '1' || (! $sempre && self::PESO[$i->severidade] > self::PESO[Ajuste::ler($canal.'_severidade') ?: 'alta'])) {
                continue;
            }
            foreach (array_unique([...Ajuste::lista($canal.'_destinos'), ...($canal === 'wa' ? Plantao::numeros() : [])]) as $d) {
                Aviso::create(['incidente_id' => $i->id, 'canal' => $canal, 'destino' => $d, 'texto' => $this->texto($i, true)]);
            }
        }
    }

    /** O sistema agiu sozinho: avisa sempre, para alguém decidir se volta ou mantém. */
    public function protecao(Protecao $p): void
    {
        // Um ataque bloqueado em vários equipamentos é um aviso só.
        if ($p->tipo === 'bloquear_ip' && Protecao::where('cliente_id', $p->cliente_id)->where('tipo', 'bloquear_ip')->where('valor', $p->valor)->where('id', '!=', $p->id)->where('created_at', '>', now()->subHour())->exists()) {
            return;
        }
        $t = implode("\n", array_filter([($p->tipo === 'isolar' ? '🚨' : '🛡️').' Ação automática: '.$p->nome(), $p->cliente->nome.($p->alvo() ? ' / '.$p->alvo()->titulo() : ''), 'Motivo: '.$p->motivo,
            $p->expira_em ? 'Volta sozinho em '.$p->expira_em->format('d/m H:i').' se ninguém decidir.' : null, 'Voltar ou manter: '.rtrim(config('app.url'), '/').'/protecao']));
        foreach (['wa', 'mail'] as $canal) {
            if (Ajuste::ler($canal.'_ativo') === '1') {
                foreach (array_unique([...Ajuste::lista($canal.'_destinos'), ...($canal === 'wa' ? Plantao::numeros() : [])]) as $d) {
                    Aviso::create(['incidente_id' => $p->incidente_id, 'canal' => $canal, 'destino' => $d, 'texto' => $t]);
                }
            }
        }
    }

    /** Avisa a normalização só a quem recebeu a abertura. */
    public function resolucao(Incidente $i): void
    {
        $this->externo('incidente.resolvido', $i);
        foreach (Aviso::where('incidente_id', $i->id)->get()->unique(fn ($a) => $a->canal.$a->destino) as $a) {
            Aviso::create(['incidente_id' => $i->id, 'canal' => $a->canal, 'destino' => $a->destino, 'texto' => $this->texto($i, false)]);
        }
    }

    /** Crítico ou alto que ninguém assumiu dentro do prazo: chama a lista de escalonamento uma vez. */
    public function escalar(): int
    {
        $lista = Ajuste::lista('esc_destinos');
        if (! $lista || Ajuste::ler('wa_ativo') !== '1') {
            return 0;
        }
        $l = Incidente::with('cliente', 'maquina.unidade', 'dispositivo.unidade')->whereNull('resolvido_em')->whereNull('assumido_em')->whereNull('escalado_em')->whereIn('severidade', ['critica', 'alta'])
            ->where('aberto_em', '<=', now()->subMinutes((int) Ajuste::ler('esc_minutos')))->limit(50)->get();
        foreach ($l as $i) {
            foreach ($lista as $d) {
                Aviso::create(['incidente_id' => $i->id, 'canal' => 'wa', 'destino' => $d, 'texto' => '⏰ Ninguém assumiu em '.Ajuste::ler('esc_minutos')." min\n".$this->texto($i, true)]);
            }
            $i->update(['escalado_em' => now()]);
        }

        return $l->count();
    }

    /** Fila de avisos para o infosjp-novo. */
    private function externo(string $evento, Incidente $i): void
    {
        if (Ajuste::ler('int_ativo') === '1' && Ajuste::ler('int_url')) {
            EnvioExterno::create(['evento' => $evento, 'dados' => self::resumo($i->loadMissing('cliente'))]);
        }
    }

    public static function resumo(Incidente $i): array
    {
        $o = $i->maquina ?? $i->dispositivo;

        return [
            'id' => $i->id, 'titulo' => $i->titulo, 'descricao' => $i->descricao, 'severidade' => $i->severidade, 'categoria' => $i->categoria, 'cliente_codigo' => $i->cliente?->codigo_externo, 'cliente' => $i->cliente?->nome,
            'equipamento' => $o?->titulo(), 'aberto_em' => $i->aberto_em->toIso8601String(), 'resolvido_em' => $i->resolvido_em?->toIso8601String(), 'solucao' => $i->nota, 'os' => $i->os_externa,
            'minutos_remoto' => (int) $i->itens()->where('modalidade', 'remoto')->sum('minutos'), 'minutos_visita' => (int) $i->itens()->where('modalidade', 'externo')->sum('minutos'),
            'link' => rtrim(config('app.url'), '/').'/incidentes/'.$i->id,
        ];
    }

    public function enviarExternos(): int
    {
        $n = 0;
        if (Ajuste::ler('int_ativo') !== '1' || ! Ajuste::ler('int_url')) {
            return 0;
        }
        foreach (EnvioExterno::where('estado', 'pendente')->orderBy('id')->limit(50)->get() as $e) {
            $corpo = json_encode(['id' => $e->id, 'evento' => $e->evento, 'dados' => $e->dados], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $t = (string) now()->timestamp;
            try {
                Http::timeout(15)->withHeaders(['X-SJ-Data' => $t, 'X-SJ-Assinatura' => hash_hmac('sha256', "$t.$corpo", Ajuste::ler('int_segredo'))])
                    ->withBody($corpo, 'application/json')->post(Ajuste::ler('int_url'))->throw();
                $e->update(['estado' => 'enviado', 'erro' => null]);
                $n++;
            } catch (Throwable $x) {
                $e->update(['tentativas' => $e->tentativas + 1, 'erro' => mb_substr($x->getMessage(), 0, 240), 'estado' => $e->tentativas + 1 >= 10 ? 'falhou' : 'pendente']);
                // Mantém a ordem: sem o anterior, não manda o próximo.
                break;
            }
        }

        return $n;
    }

    private function texto(Incidente $i, bool $abriu): string
    {
        $o = $i->origem();
        $local = collect([$i->cliente?->nome, $o?->unidade?->nome ?? null])->filter()->join(' / ');
        $cab = $abriu ? ['critica' => '🔴', 'alta' => '🟠', 'media' => '🟡', 'baixa' => '🔵'][$i->severidade].' '.Incidente::SEVERIDADES[$i->severidade] : '✅ Resolvido';

        return implode("\n", array_filter([
            "$cab: {$i->titulo}", $local, $o && $o->titulo() !== $i->cliente?->nome ? 'Equipamento: '.$o->titulo() : null,
            $abriu ? 'Início: '.$i->aberto_em->format('d/m H:i') : 'Duração: '.$i->aberto_em->diffForHumans($i->resolvido_em, true),
            rtrim(config('app.url'), '/').'/incidentes/'.$i->id,
        ]));
    }

    public function enviarFila(): int
    {
        $n = 0;
        $fila = Aviso::where('estado', 'pendente')->orderBy('id')->limit(200)->get()->groupBy(fn ($a) => $a->canal.'|'.$a->destino);
        foreach ($fila as $grupo) {
            // Muitos de uma vez (queda geral) viram uma mensagem só.
            $lotes = $grupo->count() > 3 ? [$grupo] : $grupo->map(fn ($a) => collect([$a]));
            foreach ($lotes as $l) {
                $texto = $l->count() > 1 ? $l->count()." avisos:\n\n".$l->pluck('texto')->join("\n\n") : $l[0]->texto;
                try {
                    $this->enviar($l[0]->canal, $l[0]->destino, mb_substr($texto, 0, 3500));
                    Aviso::whereKey($l->pluck('id'))->update(['estado' => 'enviado', 'erro' => null]);
                    $n += $l->count();
                } catch (Throwable $e) {
                    foreach ($l as $a) {
                        $a->update(['tentativas' => $a->tentativas + 1, 'erro' => mb_substr($e->getMessage(), 0, 240), 'estado' => $a->tentativas + 1 >= 5 ? 'falhou' : 'pendente']);
                    }
                }
            }
        }

        return $n;
    }

    public function enviar(string $canal, string $destino, string $texto): void
    {
        if ($canal === 'wa') {
            $r = Http::timeout(15)->withHeaders(['apikey' => Ajuste::ler('wa_chave')])
                ->post(rtrim(Ajuste::ler('wa_url'), '/').'/message/sendText/'.rawurlencode(Ajuste::ler('wa_instancia')),
                    ['number' => $destino] + (Ajuste::ler('wa_versao') === '1' ? ['textMessage' => ['text' => $texto]] : ['text' => $texto]));
            if (! $r->successful()) {
                throw new \RuntimeException('Evolution API respondeu '.$r->status().': '.mb_substr($r->body(), 0, 150));
            }

            return;
        }
        $this->email($destino, mb_substr(strtok($texto, "\n"), 0, 150), $texto);
    }

    public function email(string $destino, string $assunto, string $texto, ?string $pdf = null, string $nome = 'relatorio.pdf'): void
    {
        $porta = (int) Ajuste::ler('mail_porta');
        config(['mail.mailers.sj' => ['transport' => 'smtp', 'scheme' => $porta === 465 ? 'smtps' : 'smtp', 'host' => Ajuste::ler('mail_host'), 'port' => $porta, 'username' => Ajuste::ler('mail_usuario') ?: null, 'password' => Ajuste::ler('mail_senha') ?: null, 'timeout' => 15]]);
        app('mail.manager')->purge('sj');
        Mail::mailer(app()->runningUnitTests() ? 'array' : 'sj')->raw($texto, function ($m) use ($destino, $assunto, $pdf, $nome) {
            $m->to($destino)->from(Ajuste::ler('mail_de'), config('sj.nome'))->subject($assunto);
            if ($pdf) {
                $m->attachData($pdf, $nome, ['mime' => 'application/pdf']);
            }
        });
    }
}

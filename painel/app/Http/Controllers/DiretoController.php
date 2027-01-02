<?php

namespace App\Http\Controllers;

use App\Models\Auditoria;
use App\Models\Dispositivo;
use App\Services\Avaliador;
use App\Services\Copiador;
use App\Services\LeituraDireta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;

class DiretoController extends Controller
{
    // ---------- Telas ----------

    public function index(Dispositivo $dispositivo)
    {
        abort_unless(isset(LeituraDireta::INTEGRACAO[$dispositivo->tipo]), 404);

        return view('dispositivos.direto', ['d' => $dispositivo->load('cliente', 'maquina')]);
    }

    public function gerar(Dispositivo $dispositivo)
    {
        abort_unless(isset(LeituraDireta::INTEGRACAO[$dispositivo->tipo]) && $dispositivo->cliente->ativo && ($dispositivo->integracao === null || $dispositivo->integracao === 'snmp' || $dispositivo->integracao === LeituraDireta::INTEGRACAO[$dispositivo->tipo]), 404);
        if (! str_starts_with(LeituraDireta::url(), 'https://') && ! config('sj.credenciais_sem_https')) {
            return back()->withErrors(['direto' => 'O painel precisa de HTTPS para usar o envio direto.']);
        }
        if ($dispositivo->integracao === 'snmp') {
            return back()->withErrors(['direto' => 'Este equipamento usa SNMP. Edite e tire a integração antes.']);
        }
        $t = LeituraDireta::novaChave($dispositivo);
        Auditoria::registrar('Modo direto: chave criada', $dispositivo->cliente->nome.' / '.$dispositivo->nome);

        return redirect("/dispositivos/{$dispositivo->id}/direto")->with('comando', LeituraDireta::comando($dispositivo, $t));
    }

    public function desligar(Dispositivo $dispositivo, Avaliador $a)
    {
        $dispositivo->update(['direto_hash' => null, 'direto_em' => null, 'direto_ip' => null, 'direto_desde' => null, 'direto_cont' => null] + ($dispositivo->maquina_id ? [] : ['verificado_em' => null, 'falhas' => 0]));
        $a->resolver($dispositivo, 'direto');
        if (! $dispositivo->maquina_id) {
            $a->resolver($dispositivo, 'offline');
        }
        Auditoria::registrar('Modo direto desligado', $dispositivo->cliente->nome.' / '.$dispositivo->nome);

        return back()->with('ok', 'Modo direto desligado. Falta remover do equipamento.')->with('remover', true);
    }

    // ---------- Equipamento ----------

    private function equipamento(Request $r): Dispositivo
    {
        $t = (string) $r->bearerToken();
        $d = strlen($t) === 48 ? Dispositivo::with('cliente', 'maquina')->where('direto_hash', hash('sha256', $t))->first() : null;
        abort_unless($d && $d->cliente->ativo, 401);

        return $d;
    }

    /** O MikroTik repete o script, com a chave, no registro e no export. Ela não fica guardada no painel. */
    private function semChave(Request $r, string $s): string
    {
        // O export quebra linha no meio do texto.
        $p = implode('(?:\\\\\\r?\\n\\s*)?', str_split((string) $r->bearerToken()));

        return preg_replace("/$p/", '[chave]', $s) ?? $s;
    }

    public function instalar(Request $r)
    {
        $d = $this->equipamento($r);
        Auditoria::registrar('Modo direto: instalação baixada', $d->cliente->nome.' / '.$d->nome, ['ip' => $r->ip()], 'Roteador');

        return response(LeituraDireta::instalador($d, $r->bearerToken()))->header('Content-Type', 'text/plain')->header('Cache-Control', 'no-store');
    }

    public function receber(Request $r, LeituraDireta $l)
    {
        $d = $this->equipamento($r);
        $b = $r->getContent();
        abort_if(strlen($b) > 4_000_000, 413);
        try {
            $l->receber($d, $this->semChave($r, $b), $r->ip());
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Recebido.']);
    }

    /** O arquivo vem em partes: o MikroTik não envia nada grande de uma vez. Devolve o texto inteiro na última. */
    private function juntar(Dispositivo $d, string $qual, int $parte, int $fim, string $b): JsonResponse|string
    {
        $k = "direto:$qual:{$d->id}";
        $antes = $parte === 0 ? ['n' => 0, 't' => ''] : rescue(fn () => Crypt::decrypt(Cache::get($k)), null, false);
        if (! $antes || $antes['n'] !== $parte || strlen($antes['t']) + strlen($b) > 8_000_000) {
            Cache::forget($k);

            return response()->json(['message' => 'Parte fora de ordem.'], 422);
        }
        $t = $antes['t'].$b;
        if (! $fim) {
            // Fica poucos minutos, e cifrada como as cópias prontas.
            Cache::put($k, Crypt::encrypt(['n' => $parte + 1, 't' => $t]), now()->addMinutes(5));

            return response()->json(['message' => 'Parte recebida.']);
        }
        Cache::forget($k);

        return $t;
    }

    public function copia(Request $r, Copiador $c, int $parte, int $fim)
    {
        $d = $this->equipamento($r);
        // Quem não pediu cópia não recebe a configuração aqui.
        abort_unless($d->fazer_backup, 403);
        $t = $this->juntar($d, 'copia', $parte, $fim, $r->getContent());
        if (! is_string($t)) {
            return $t;
        }
        $ok = $d->tipo === 'mikrotik' ? str_contains($t, 'RouterOS') : str_contains($t, $d->tipo === 'pfsense' ? '</pfsense>' : '</opnsense>');
        if (! $ok) {
            return response()->json(['message' => 'Cópia incompleta.'], 422);
        }
        $x = $c->receber($d, $this->semChave($r, preg_replace('/^# .*by RouterOS.*\r?\n/m', '', $t)), null, $d->tipo !== 'mikrotik' || $d->copia_completa);

        return response()->json(['message' => $x['texto']], $x['ok'] ? 200 : 422);
    }

    /** Arquivo de restauração do MikroTik, em base64. */
    public function sistema(Request $r, Copiador $c, int $parte, int $fim)
    {
        $d = $this->equipamento($r);
        abort_unless($d->fazer_backup && $d->copia_completa && $d->tipo === 'mikrotik', 403);
        $b = base64_decode(trim($r->getContent()), true);
        if (! $b) {
            return response()->json(['message' => 'Parte inválida.'], 422);
        }
        $t = $this->juntar($d, 'sistema', $parte, $fim, $b);
        if (! is_string($t)) {
            return $t;
        }
        $x = $c->sistema($d, $t);

        return response()->json(['message' => $x['texto']], $x['ok'] ? 200 : 422);
    }
}

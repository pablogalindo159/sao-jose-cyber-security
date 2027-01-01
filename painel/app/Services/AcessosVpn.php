<?php

namespace App\Services;

use App\Models\Dispositivo;
use Illuminate\Support\Facades\DB;

/** Histórico de quem conectou na VPN, montado a partir das leituras. */
class AcessosVpn
{
    public function registrar(Dispositivo $d, array $agora): void
    {
        $abertas = DB::table('vpn_sessoes')->where('dispositivo_id', $d->id)->whereNull('fim')->get()->keyBy('id');
        foreach ($agora as $u) {
            if (empty($u['nome']) || ! is_string($u['nome'])) {
                continue;
            }
            $ini = min((int) ($u['desde'] ?? 0) ?: now()->timestamp, now()->timestamp);
            $c = ['servidor' => mb_substr((string) ($u['servidor'] ?? ''), 0, 100), 'usuario' => mb_substr($u['nome'], 0, 100), 'ip' => filter_var($u['ip'] ?? '', FILTER_VALIDATE_IP) ?: null];
            $v = ['ip_vpn' => mb_substr((string) ($u['ip_vpn'] ?? ''), 0, 45) ?: null, 'visto_em' => now(), 'rx' => max(0, (int) ($u['rx'] ?? 0)), 'tx' => max(0, (int) ($u['tx'] ?? 0))];
            // O MikroTik só diz há quanto tempo conectou, então o começo varia alguns segundos.
            $s = $abertas->first(fn ($x) => $x->servidor === $c['servidor'] && $x->usuario === $c['usuario'] && $x->ip === $c['ip'] && abs(strtotime($x->inicio) - $ini) <= 120);
            if ($s) {
                DB::table('vpn_sessoes')->where('id', $s->id)->update($v);
                $abertas->forget($s->id);
            } else {
                DB::table('vpn_sessoes')->insert($c + $v + ['dispositivo_id' => $d->id, 'tipo' => mb_substr((string) ($u['tipo'] ?? 'OpenVPN'), 0, 12), 'inicio' => now()->setTimestamp($ini)]);
                // Conexão antiga, vista só agora (primeira leitura), não é novidade.
                if ($ini > now()->subHour()->timestamp) {
                    app(Avaliador::class)->acessoRemoto($d, $c['usuario'], $c['ip'], now()->setTimestamp($ini), 'VPN');
                }
            }
        }
        // Saiu entre uma leitura e outra: vale a última vez em que foi visto.
        if ($abertas->isNotEmpty()) {
            DB::table('vpn_sessoes')->whereIn('id', $abertas->keys())->update(['fim' => DB::raw('visto_em')]);
        }
    }
}

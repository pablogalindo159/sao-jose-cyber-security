<?php

namespace App\Services;

use App\Models\Ajuste;
use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\Incidente;
use App\Models\Maquina;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/** Importa problemas do Zabbix e alertas do Wazuh, quando esses servidores existirem. */
class Conectores
{
    public function __construct(private Avaliador $avaliador) {}

    private function http(): PendingRequest
    {
        $h = Http::timeout(20)->acceptJson();

        return Ajuste::ler('conectores_tls') === '1' ? $h : $h->withoutVerifying();
    }

    /** Procura o equipamento pelo nome; sem correspondência, o incidente fica sem cliente. */
    private function dono(string $nome): Maquina|Dispositivo|null
    {
        return Maquina::whereNull('desvinculada_em')->where(fn ($q) => $q->whereLike('nome', $nome)->orWhereLike('apelido', $nome))->first() ?? Dispositivo::whereLike('nome', $nome)->first();
    }

    public function zabbix(): int
    {
        if (Ajuste::ler('zbx_ativo') !== '1') {
            return 0;
        }
        $r = $this->http()->withToken(Ajuste::ler('zbx_token'))->post(rtrim(Ajuste::ler('zbx_url'), '/').'/api_jsonrpc.php', [
            'jsonrpc' => '2.0', 'method' => 'trigger.get', 'id' => 1,
            'params' => ['output' => ['triggerid', 'description', 'priority'], 'selectHosts' => ['host', 'name'], 'filter' => ['value' => 1], 'monitored' => true, 'skipDependent' => true, 'expandDescription' => true, 'limit' => 500],
        ])->throw()->json();
        if (! is_array($r['result'] ?? null)) {
            throw new \RuntimeException('Zabbix: '.($r['error']['data'] ?? 'resposta inesperada'));
        }
        $chaves = [];
        foreach ($r['result'] as $t) {
            $host = $t['hosts'][0]['name'] ?? 'desconhecido';
            // Cadastrados pelo painel já vêm com o número; os outros são achados pelo nome.
            if (preg_match(Zabbix::HOST, $t['hosts'][0]['host'] ?? '', $m)) {
                $d = $m[1] === 'm' ? Maquina::find($m[2]) : Dispositivo::find($m[2]);
                // Queda e perda o painel já mede de dentro da rede do cliente: aqui seria alerta repetido ou falso.
                if (! $d || preg_match('/ICMP|No SNMP data/i', $t['description'])) {
                    continue;
                }
            } else {
                $d = $this->dono($host);
            }
            $chaves[] = $k = 'zbx:'.$t['triggerid'];
            $campo = $d ? [$d instanceof Maquina ? 'maquina_id' : 'dispositivo_id' => $d->id, 'cliente_id' => $d->cliente_id] : [];
            $sev = ['baixa', 'baixa', 'media', 'media', 'alta', 'critica'][(int) $t['priority']] ?? 'media';
            $this->avaliador->abrirChave($k, $campo, 'zabbix', $sev, $d ? $t['description'] : "$host: {$t['description']}", 'monitoramento');
        }
        // O que saiu da lista foi normalizado lá.
        Incidente::where('chave_aberta', 'like', 'zbx:%')->whereNotIn('chave_aberta', $chaves)->pluck('chave_aberta')->each(fn ($k) => $this->avaliador->resolverChave($k));

        return count($chaves);
    }

    public function wazuh(): int
    {
        if (Ajuste::ler('wzh_ativo') !== '1') {
            return 0;
        }
        $desde = Ajuste::ler('wzh_ultimo') ?: now()->subMinutes(10)->utc()->toIso8601ZuluString('millisecond');
        $r = $this->http()->withBasicAuth(Ajuste::ler('wzh_usuario'), Ajuste::ler('wzh_senha'))
            ->post(rtrim(Ajuste::ler('wzh_url'), '/').'/wazuh-alerts-*/_search', [
                'size' => 200, 'sort' => [['timestamp' => 'asc']],
                'query' => ['bool' => ['filter' => [['range' => ['timestamp' => ['gt' => $desde]]], ['range' => ['rule.level' => ['gte' => 7]]]]]],
            ])->throw()->json('hits.hits') ?? [];
        foreach ($r as $h) {
            $a = $h['_source'];
            $desde = $a['timestamp'];
            $d = $this->dono((string) ($a['agent']['name'] ?? ''));
            if (! $d) {
                continue;
            }
            $desc = mb_substr((string) ($a['rule']['description'] ?? 'Alerta'), 0, 150);
            $ip = filter_var($a['data']['srcip'] ?? '', FILTER_VALIDATE_IP) ?: null;
            $this->avaliador->registrarEvento($d->cliente_id, $d instanceof Maquina ? $d->id : null, $d instanceof Dispositivo ? $d->id : null, ['tipo' => 'wazuh', 'ip' => $ip, 'detalhe' => $desc]);
            $nivel = (int) ($a['rule']['level'] ?? 0);
            if ($nivel >= 12) {
                $this->avaliador->abrir($d, 'wzh:'.($a['rule']['id'] ?? '0'), $nivel >= 14 ? 'critica' : 'alta', "Wazuh: $desc", 'seguranca');
            }
        }
        Ajuste::gravar(['wzh_ultimo' => $desde]);

        return count($r);
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Ajuste;
use App\Models\Auditoria;
use App\Models\CodigoAtivacao;
use App\Models\Comando;
use App\Models\Dispositivo;
use App\Models\Maquina;
use App\Services\Avaliador;
use App\Services\BloqueioSites;
use App\Services\Copiador;
use App\Services\CopiaPainel;
use App\Services\Resposta;
use App\Services\Versoes;
use App\Services\WinUpdate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AgenteController extends Controller
{
    public function ativar(Request $request)
    {
        $d = $request->validate([
            'codigo' => 'required|string|max:40',
            'identificador' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'nome' => 'required|string|max:120',
            'sistema' => 'required|in:windows,linux',
            'sistema_versao' => 'nullable|string|max:150',
            'tipo' => 'required|in:estacao,servidor',
            'versao_app' => 'required|string|max:30',
        ]);

        $token = bin2hex(random_bytes(32));

        $maquina = DB::transaction(function () use ($d, $token, $request) {
            $c = CodigoAtivacao::with('cliente')->where('hash', CodigoAtivacao::hashDe($d['codigo']))->lockForUpdate()->first();
            if (! $c || $c->situacao() !== 'Válido' || ! $c->cliente->ativo) {
                return null;
            }
            $m = Maquina::firstOrNew(['cliente_id' => $c->cliente_id, 'identificador' => $d['identificador']]);
            $m->fill([
                'uuid' => $m->uuid ?? (string) Str::uuid(),
                'unidade_id' => $c->unidade_id ?? $m->unidade_id,
                'token_hash' => hash('sha256', $token),
                'nome' => $d['nome'], 'tipo' => $d['tipo'], 'sistema' => $d['sistema'],
                'sistema_versao' => $d['sistema_versao'] ?? null, 'versao_app' => $d['versao_app'],
                'avisar_offline' => $m->exists ? $m->avisar_offline : $d['tipo'] === 'servidor',
                'ip_publico' => $request->ip(), 'visto_em' => now(), 'desvinculada_em' => null,
            ])->save();
            $c->increment('usos');
            Auditoria::registrar('Máquina ativada', $c->cliente->nome.' / '.$m->nome, ['codigo_final' => $c->final], 'App no cliente');

            return $m;
        });

        if (! $maquina) {
            return response()->json(['message' => 'Código de ativação inválido, vencido ou já usado.'], 422);
        }

        return response()->json(['uuid' => $maquina->uuid, 'token' => $token, 'cliente' => $maquina->cliente->nome] + $this->ajustes(), 201);
    }

    public function status(Request $request, Avaliador $avaliador, Versoes $versoes)
    {
        $d = $request->validate([
            'versao_app' => 'required|string|max:30',
            'nome' => 'required|string|max:120',
            'cpu' => 'required|numeric|between:0,100',
            'memoria' => 'required|numeric|between:0,100',
            'trafego' => 'nullable|array', 'trafego.rx_bps' => 'required_with:trafego|numeric|between:0,1e12', 'trafego.tx_bps' => 'required_with:trafego|numeric|between:0,1e12',
            'ligada_ha' => 'required|integer|min:0',
            'recusada' => ['nullable', 'regex:/^\d{1,4}\.\d{1,4}\.\d{1,4}$/'],
            'win_update' => 'nullable|array', 'win_update.id' => 'required_with:win_update|integer', 'win_update.fase' => 'required_with:win_update|in:buscando,instalando,reiniciando,pronto,erro', 'win_update.feitas' => 'nullable|integer|min:0', 'win_update.total' => 'nullable|integer|min:0', 'win_update.falta' => 'nullable|boolean', 'win_update.reiniciou' => 'nullable|boolean', 'win_update.erro' => 'nullable|string|max:300',
            'win_update.itens' => 'nullable|array|max:200', 'win_update.itens.*.titulo' => 'required|string|max:200', 'win_update.itens.*.ok' => 'required|boolean', 'win_update.itens.*.codigo' => 'nullable|string|max:20',
            'queda' => 'nullable|array', 'queda.codigo' => ['nullable', 'regex:/^0x[0-9A-F]{8,16}$/'], 'queda.botao' => 'nullable|boolean', 'queda.em' => 'required_with:queda|integer', 'queda.aprox' => 'nullable|boolean',
            'nobreak' => 'nullable|array', 'nobreak.bateria' => 'required_with:nobreak|boolean', 'nobreak.pct' => 'nullable|integer|between:0,100', 'nobreak.minutos' => 'nullable|integer|min:0', 'nobreak.carga' => 'nullable|integer|between:0,1000', 'nobreak.fraca' => 'nullable|boolean', 'nobreak.trocar' => 'nullable|boolean',
            'copia' => 'nullable|array', 'copia.arquivo' => ['nullable', 'regex:'.CopiaPainel::NOME], 'copia.pasta' => 'nullable|string|max:300', 'copia.erro' => 'nullable|string|max:300',
            'discos' => 'required|array|max:32',
            'discos.*.nome' => 'required|string|max:100',
            'discos.*.total' => 'required|integer|min:1',
            'discos.*.uso' => 'required|numeric|between:0,100',
            'verificacoes' => 'nullable|array|max:500',
            'verificacoes.*.id' => 'required|integer',
            'verificacoes.*.ok' => 'required|boolean',
            'verificacoes.*.ms' => 'nullable|integer|between:0,60000', 'verificacoes.*.perda' => 'nullable|integer|between:0,100',
            'detalhes' => 'nullable|array|max:500', 'detalhes.*.id' => 'required|integer', 'detalhes.*.erro' => 'nullable|string|max:250',
            'detalhes.*.cert' => ['nullable', 'regex:/^[a-fA-F0-9]{64}$/'], 'detalhes.*.dados' => 'nullable|array',
            'eventos' => 'nullable|array|max:200', 'eventos.*.tipo' => ['required', Rule::in(['login_falha', 'login_ok', 'usuario_criado', 'admin_adicionado', 'log_apagado', 'servico_instalado', 'ameaca', 'varredura', 'bloqueio', 'ransomware', 'ransomware_desligou', 'acesso_local', 'energia_desligou', 'energia_cancelou'])],
            'eventos.*.usuario' => 'nullable|string|max:100', 'eventos.*.ip' => 'nullable|string|max:45', 'eventos.*.detalhe' => 'nullable|string|max:250',
            'eventos.*.quantidade' => 'required|integer|between:1,1000000', 'eventos.*.dispositivo' => 'nullable|integer',
            'vizinhos' => 'nullable|array|max:1000', 'vizinhos.*.ip' => 'required|ip', 'vizinhos.*.mac' => ['required', 'regex:/^([0-9a-fA-F]{2}:){5}[0-9a-fA-F]{2}$/'],
            'servicos' => 'nullable|array|max:50', 'servicos.*.nome' => 'required|string|max:100', 'servicos.*.ativo' => 'required|boolean',
            'vms' => 'nullable|array|max:200', 'vms.*.nome' => 'required|string|max:200', 'vms.*.estado' => 'required|string|max:40', 'vms.*.cpu' => 'required|integer', 'vms.*.memoria' => 'required|integer|min:0',
            'temperatura' => 'nullable|numeric|between:-50,200', 'rustdesk_id' => ['nullable', 'regex:/^[A-Za-z0-9_-]{6,32}$/'],
            'protecao' => 'nullable|array', 'protecao.isolada' => 'required_with:protecao|boolean', 'protecao.motivo' => 'nullable|string|max:300', 'protecao.local' => 'nullable|boolean', 'protecao.liberada' => 'nullable|boolean', 'protecao.erro' => 'nullable|string|max:300', 'protecao.pastas' => 'nullable|integer|min:0',
            'protecao.bloqueios' => 'nullable|array|max:1000', 'protecao.bloqueios.*' => 'ip', 'protecao.fraquezas' => 'nullable|array|max:30', 'protecao.fraquezas.*.codigo' => ['required', Rule::in(array_keys(config('protecao.fraquezas')))], 'protecao.fraquezas.*.fraco' => 'required|boolean',
            'arquivos' => 'nullable|array', 'arquivos.ok' => 'required_with:arquivos|boolean', 'arquivos.erro' => 'nullable|string|max:300', 'arquivos.pastas' => 'nullable|integer|min:0',
            'dns' => 'nullable|array', 'dns.ok' => 'required_with:dns|boolean', 'dns.erro' => 'nullable|string|max:300', 'dns.enderecos' => 'nullable|array|max:32', 'dns.enderecos.*' => 'ip', 'dns.versao' => 'nullable|string|max:32',
            'dns.consultas' => 'nullable|integer|min:0', 'dns.bloqueadas' => 'nullable|integer|min:0', 'dns.falhas' => 'nullable|integer|min:0',
            'seguranca' => 'nullable|array',
            'seguranca.antivirus' => 'nullable|boolean',
            'seguranca.antivirus_nome' => 'nullable|string|max:120',
            'seguranca.firewall' => 'nullable|boolean',
        ]);
        /** @var Maquina $m */
        $m = $request->attributes->get('maquina');
        $discos = array_map(fn ($x) => ['nome' => $x['nome'], 'total' => $x['total'], 'uso' => $x['uso']], $d['discos']);
        $valores = ['cpu' => (float) $d['cpu'], 'memoria' => (float) $d['memoria'], 'disco' => (float) max([0, ...array_column($discos, 'uso')])];

        DB::transaction(function () use ($m, $d, $discos, $valores, $avaliador, $request, $versoes) {
            $avaliador->leitura($m, $valores);
            if (! empty($d['seguranca'])) {
                $m->seguranca = $d['seguranca'] + ['lido_em' => now()->toIso8601String()];
                $avaliador->seguranca($m, $d['seguranca']);
            }
            // Campos lentos vêm só de tempos em tempos; ausência mantém o último valor.
            foreach (['temperatura', 'rustdesk_id', 'vms'] as $k) {
                if (isset($d[$k])) {
                    $m->$k = $d[$k];
                }
            }
            if (isset($d['temperatura'])) {
                $avaliador->temperatura($m, (float) $d['temperatura']);
            }
            if (isset($d['vms'])) {
                $avaliador->vms($m, $d['vms']);
            }
            if (isset($d['servicos'])) {
                $m->servicos = $d['servicos'];
                $avaliador->servicos($m, $d['servicos']);
            }
            if ($m->pastas_registradas && isset($d['arquivos'])) {
                $m->arquivos_estado = $d['arquivos'];
            }
            if (isset($d['nobreak'])) {
                $m->fill(['nobreak_estado' => $d['nobreak'], 'nobreak_em' => now()]);
                $avaliador->nobreak($m, $d['nobreak']);
            } elseif ($m->nobreak_estado) {
                // Cabo retirado: o que valia antes não vale mais.
                $m->nobreak_estado = null;
                $avaliador->nobreak($m, null);
            }
            $avaliador->arquivos($m);
            $versoes->recusa($m, $d['recusada'] ?? null, $d['versao_app'], $avaliador);
            $m->fill([
                'visto_em' => now(), 'ip_publico' => $request->ip(), 'nome' => $d['nome'], 'versao_app' => $d['versao_app'],
                'atual' => $valores + ['rx' => $d['trafego']['rx_bps'] ?? null, 'tx' => $d['trafego']['tx_bps'] ?? null, 'discos' => $discos, 'ligada_ha' => $d['ligada_ha']],
            ])->save();
            $m->metricas()->create($valores + ['rx' => $d['trafego']['rx_bps'] ?? null, 'tx' => $d['trafego']['tx_bps'] ?? null] + ['registrado_em' => now()]);
            $avaliador->dispositivos($m, $d['verificacoes'] ?? []);
            $avaliador->detalhes($m, $d['detalhes'] ?? []);
            $avaliador->eventos($m, $d['eventos'] ?? []);
            $avaliador->vizinhos($m, $d['vizinhos'] ?? []);
            $avaliador->queda($m, $d['queda'] ?? null);
        });
        $resp = app(Resposta::class);
        $resp->receber($m, $d['protecao'] ?? null);
        $b = app(BloqueioSites::class);
        if ($dns = $b->deMaquina($m)) {
            $avaliador->dns($m, $dns, $d['dns'] ?? null);
        }

        $copia = app(CopiaPainel::class);
        $copia->receber($m, $d['copia'] ?? null);
        $wu = app(WinUpdate::class);
        $wu->receber($m, $d['win_update'] ?? null);
        $seguro = $request->isSecure() || config('sj.credenciais_sem_https');

        return response()->json($this->ajustes() + [
            'alvos' => $m->dispositivos()->orderBy('id')->limit(500)->get()->map(fn ($x) => $this->alvo($x, $seguro)),
            'servicos' => $m->servicos_vigiados ?? [],
            'comandos' => $this->comandos($m, $seguro),
            'protecao' => $resp->configuracao($m),
            'arquivos' => $m->pastas_registradas ? ['pastas' => $m->pastas_registradas] : null,
            'dns' => $dns ? ['versao' => $b->configuracao($dns, $m)['versao']] : null,
            'rustdesk' => Ajuste::ler('rd_host') ? ['host' => Ajuste::ler('rd_host'), 'key' => Ajuste::ler('rd_key')] : null,
            'atualizacao' => $versoes->para($m, $d['versao_app']),
            'copia' => $seguro ? $copia->para($m) : null,
            'nobreak' => $this->nobreak($m, $seguro),
            'win_update' => $seguro ? $wu->para($m, $d['versao_app']) : null,
        ]);
    }

    /** Regra de desligamento. Sem o nobreak da rede ao alcance, a regra não é entregue: o app não pode usar o nobreak errado. */
    private function nobreak(Maquina $m, bool $seguro): ?array
    {
        if (! $n = $m->nobreak) {
            return null;
        }
        $d = ! empty($n['dispositivo_id']) ? Dispositivo::where('cliente_id', $m->cliente_id)->where('integracao', 'snmp')->find($n['dispositivo_id']) : null;
        if (! empty($n['dispositivo_id']) && (! $d || ! $seguro)) {
            return null;
        }

        return ['pct' => (int) ($n['pct'] ?? 0), 'minutos' => (int) ($n['minutos'] ?? 0), 'alvo' => $d ? $this->alvo($d, true) : null];
    }

    private function alvo(Dispositivo $x, bool $seguro): array
    {
        return ['id' => $x->id, 'ip' => $x->ip, 'porta' => $x->porta ?? 0]
            + ($x->integracao && ! ($x->direto_hash && ! $x->int_senha) && ($seguro || $x->integracao === 'site') ? [
                'integracao' => $x->integracao, 'int_porta' => $x->int_porta ?? 0, 'tls' => $x->int_tls,
                'usuario' => (string) $x->int_usuario, 'senha' => (string) $x->int_senha, 'cert' => (string) $x->cert_fixado, 'cert_ssh' => (string) $x->ssh_fixado, 'ssh_porta' => $x->ssh_porta ?? 0,
            ] : ['integracao' => '']);
    }

    private function comandos(Maquina $m, bool $seguro): array
    {
        // Pedido antigo não é executado fora de hora.
        Comando::where('maquina_id', $m->id)->where('estado', 'pendente')->where('created_at', '<', now()->subMinutes(10))
            ->update(['estado' => 'erro', 'resultado' => 'Expirou: a máquina não respondeu em 10 minutos.', 'parametros' => null]);
        if (! $seguro) {
            return [];
        }
        $l = [];
        foreach (Comando::with('dispositivo')->where('maquina_id', $m->id)->where('estado', 'pendente')->orderBy('id')->limit(10)->get() as $c) {
            // Só entrega uma vez, mesmo que duas requisições cheguem juntas.
            if (Comando::whereKey($c->id)->where('estado', 'pendente')->update(['estado' => 'enviado'])) {
                $l[] = ['id' => $c->id, 'tipo' => in_array($c->tipo, Comando::SENHA_FIXA, true) ? 'rustdesk_senha' : $c->tipo, 'parametros' => (object) ($c->parametros ?? []), 'alvo' => $c->dispositivo ? $this->alvo($c->dispositivo, true) : null];
            }
        }

        return $l;
    }

    public function resultado(Request $request)
    {
        $d = $request->validate(['id' => 'required|integer', 'ok' => 'required|boolean', 'texto' => 'nullable|string|max:250', 'foto' => 'nullable|string|max:4200000', 'arquivo' => 'nullable|string|max:7200000', 'anterior' => 'nullable|string|max:250', 'cert' => ['nullable', 'regex:/^[a-fA-F0-9]{64}$/']]);
        $m = $request->attributes->get('maquina');
        $c = Comando::where('maquina_id', $m->id)->where('estado', 'enviado')->findOrFail($d['id']);
        if ($d['ok'] && $c->tipo === 'foto') {
            $b = base64_decode((string) ($d['foto'] ?? ''), true);
            if (! $b || ! str_starts_with($b, "\xFF\xD8\xFF")) {
                $d = ['ok' => false, 'texto' => 'A imagem recebida é inválida.'] + $d;
            } else {
                Storage::disk('local')->put("fotos/{$c->dispositivo_id}.jpg", $b);
                $c->dispositivo->update(['foto_em' => now()]);
            }
        }
        if ($d['ok'] && $c->tipo === 'backup') {
            $d = app(Copiador::class)->receber($c->dispositivo, base64_decode((string) ($d['arquivo'] ?? ''), true) ?: '', $d['cert'] ?? null) + $d;
        }
        // A senha fixa só passa a valer no painel depois que a máquina confirma.
        if ($d['ok'] && $c->tipo === 'rustdesk_fixa') {
            $m->update(['senha_fixa' => $c->parametros['senha'], 'senha_fixa_em' => now()]);
        } elseif ($d['ok'] && $c->tipo === 'rustdesk_fixa_fim') {
            $m->update(['senha_fixa' => null, 'senha_fixa_em' => null]);
        }
        $c->update(['estado' => $d['ok'] ? 'ok' : 'erro', 'resultado' => $d['texto'] ?? null] + ($c->tipo === 'rustdesk_senha' && $d['ok'] ? [] : ['parametros' => null]));

        app(Resposta::class)->resultado($c, $d['anterior'] ?? null);

        return response()->json(['message' => 'Recebido.']);
    }

    public function inventario(Request $request, Avaliador $avaliador)
    {
        $d = $request->validate([
            'fabricante' => 'nullable|string|max:150', 'modelo' => 'nullable|string|max:150', 'serie' => 'nullable|string|max:150',
            'processador' => 'nullable|string|max:200', 'nucleos' => 'nullable|integer|between:0,4096',
            'memoria_total' => 'nullable|integer|min:0', 'arquitetura' => 'nullable|string|max:20',
            'sistema_versao' => 'nullable|string|max:150',
            'atualizacoes' => 'nullable|array', 'atualizacoes.pendentes' => 'required_with:atualizacoes|integer|min:0', 'atualizacoes.seguranca' => 'required_with:atualizacoes|integer|min:0', 'atualizacoes.reiniciar' => 'required_with:atualizacoes|boolean',
            'rede' => 'nullable|array|max:64', 'rede.*.nome' => 'required|string|max:150',
            'rede.*.mac' => 'nullable|string|max:40', 'rede.*.ips' => 'nullable|array|max:32', 'rede.*.ips.*' => 'string|max:64',
            'discos_fisicos' => 'nullable|array|max:32', 'discos_fisicos.*.nome' => 'required|string|max:150', 'discos_fisicos.*.serie' => 'nullable|string|max:100', 'discos_fisicos.*.tipo' => 'nullable|string|max:20', 'discos_fisicos.*.tamanho' => 'nullable|integer|min:0', 'discos_fisicos.*.situacao' => 'nullable|in:ok,atencao,falha',
            'discos_fisicos.*.desgaste' => 'nullable|integer|between:0,100', 'discos_fisicos.*.temperatura' => 'nullable|integer|between:0,130', 'discos_fisicos.*.horas' => 'nullable|integer|min:0', 'discos_fisicos.*.erros' => 'nullable|integer|min:0',
            'programas' => 'nullable|array|max:5000', 'programas.*.nome' => 'required|string|max:250',
            'programas.*.versao' => 'nullable|string|max:120',
        ]);
        $m = $request->attributes->get('maquina');
        $avaliador->inventario($m, $d);
        $avaliador->atualizacoes($m, $d['atualizacoes'] ?? null);
        $avaliador->discos($m, $d['discos_fisicos'] ?? []);
        $d['discos_fisicos'] ??= $m->inventario['discos_fisicos'] ?? null;
        // Consulta que falhou desta vez não apaga o último resultado.
        $d['atualizacoes'] ??= $m->inventario['atualizacoes'] ?? null;
        $m->fill(['inventario' => $d, 'inventario_em' => now(), 'sistema_versao' => $d['sistema_versao'] ?? $m->sistema_versao])->save();

        return response()->json($this->ajustes());
    }

    public function copia(Request $request, CopiaPainel $c, string $arquivo)
    {
        $m = $request->attributes->get('maquina');
        abort_unless(($c->para($m)['arquivo'] ?? null) === $arquivo, 404);

        return response()->download(CopiaPainel::pasta().'/'.$arquivo);
    }

    public function desativar(Request $request)
    {
        $m = $request->attributes->get('maquina');
        $m->update(['token_hash' => null, 'desvinculada_em' => now()]);
        $m->incidentes()->whereNull('resolvido_em')->update(['resolvido_em' => now(), 'chave_aberta' => null, 'nota' => 'App desinstalado.']);
        Auditoria::registrar('App desinstalado', $m->cliente->nome.' / '.$m->nome, [], 'App no cliente');

        return response()->json(['message' => 'Máquina desvinculada.']);
    }

    private function ajustes(): array
    {
        return ['intervalo_status' => config('sj.intervalo_status'), 'intervalo_inventario' => config('sj.intervalo_inventario')];
    }
}

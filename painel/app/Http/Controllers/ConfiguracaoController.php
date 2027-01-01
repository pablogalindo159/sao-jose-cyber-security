<?php

namespace App\Http\Controllers;

use App\Models\Ajuste;
use App\Models\Auditoria;
use App\Models\Aviso;
use App\Models\EnvioExterno;
use App\Services\Conectores;
use App\Services\Ia;
use App\Services\Notificador;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ConfiguracaoController extends Controller
{
    public function index()
    {
        return view('configuracoes', ['v' => fn ($k) => in_array($k, Ajuste::SECRETOS, true) ? '' : Ajuste::ler($k), 'tem' => fn ($k) => Ajuste::ler($k) !== '', 'avisos' => Aviso::latest('id')->limit(10)->get(),
            'copia' => app(\App\Services\CopiaPainel::class)->ultima(), 'maquinas' => \App\Models\Maquina::emUso()->with('cliente')->orderBy('cliente_id')->orderBy('nome')->get()]);
    }

    public function salvar(Request $r)
    {
        $url = ['nullable', 'url:http,https', 'max:250'];
        $sev = ['required', Rule::in(['critica', 'alta', 'media', 'baixa'])];
        $h = 'required|integer|between:1,720';
        $grupos = [
            'whatsapp' => ['wa_url' => $url, 'wa_instancia' => 'nullable|string|max:100', 'wa_chave' => 'nullable|string|max:300', 'wa_versao' => 'required|in:1,2', 'wa_destinos' => ['nullable', 'string', 'max:1000', 'regex:/^[0-9\s,;@.a-z-]*$/'], 'wa_severidade' => $sev],
            'email' => ['mail_host' => ['nullable', 'string', 'max:200', 'regex:/^[a-zA-Z0-9.-]+$/'], 'mail_porta' => 'required|integer|between:1,65535', 'mail_usuario' => 'nullable|string|max:200', 'mail_senha' => 'nullable|string|max:300', 'mail_de' => 'nullable|email', 'mail_destinos' => 'nullable|string|max:1000', 'mail_severidade' => $sev],
            'sla' => ['sla_critica' => $h, 'sla_alta' => $h, 'sla_media' => $h, 'sla_baixa' => $h],
            'plantao' => ['esc_minutos' => 'required|integer|between:5,1440', 'esc_destinos' => ['nullable', 'string', 'max:1000', 'regex:/^[0-9\s,;@.a-z-]*$/'], 'pulso_url' => $url],
            'copia' => ['copia_maquina' => ['nullable', Rule::exists('maquinas', 'id')->whereNull('desvinculada_em')]],
            'protecao' => ['prot_nunca' => ['nullable', 'string', 'max:3000', 'regex:#^[0-9a-fA-F:./,;\s]*$#']],
            'integracao' => ['int_url' => $url],
            'rustdesk' => ['rd_host' => ['nullable', 'regex:/^[a-zA-Z0-9.:-]+$/', 'max:200'], 'rd_key' => ['nullable', 'regex:#^[A-Za-z0-9+/=]+$#', 'max:100']],
            'ia' => ['ia_chave' => 'nullable|string|max:300', 'ia_modelo' => ['required', 'regex:/^[a-z0-9.-]+$/', 'max:80'], 'ia_limite' => 'required|integer|between:1,500'],
            'backup' => ['idr_chave' => 'nullable|string|max:500', 'idr_dias' => 'required|integer|between:1,30'],
            'conectores' => ['zbx_url' => $url, 'zbx_token' => 'nullable|string|max:300', 'wzh_url' => $url, 'wzh_usuario' => 'nullable|string|max:100', 'wzh_senha' => 'nullable|string|max:300'],
        ];
        $caixas = ['backup' => ['idr_ativo'], 'whatsapp' => ['wa_ativo'], 'email' => ['mail_ativo'], 'ia' => ['ia_ativo', 'ia_auto'], 'integracao' => ['int_ativo'], 'conectores' => ['zbx_ativo', 'wzh_ativo', 'conectores_tls']];
        $g = $r->validate(['grupo' => ['required', Rule::in(array_keys($grupos))]])['grupo'];
        $d = $r->validate($grupos[$g]);
        // Segredo em branco mantém o atual.
        foreach (Ajuste::SECRETOS as $k) {
            if (array_key_exists($k, $d) && ! $d[$k]) {
                unset($d[$k]);
            }
        }
        foreach ($caixas[$g] ?? [] as $k) {
            $d[$k] = $r->boolean($k) ? '1' : '0';
        }
        if ($g === 'integracao' && ($r->boolean('nova_chave') || Ajuste::ler('int_token') === '')) {
            // O token é mostrado uma vez; aqui fica só o resumo dele.
            $token = 'sj_'.bin2hex(random_bytes(24));
            $seg = bin2hex(random_bytes(24));
            $d += ['int_token' => hash('sha256', $token), 'int_segredo' => $seg];
            session()->flash('chaves', [$token, $seg]);
        }
        if ($g === 'copia' && (string) ($d['copia_maquina'] ?? '') !== Ajuste::ler('copia_maquina')) {
            $d += ['copia_desde' => now()->toIso8601String(), 'copia_em' => '', 'copia_arquivo' => '', 'copia_pasta' => '', 'copia_erro' => ''];
        }
        if ($g === 'backup') {
            // Colada com "Bearer" ou espaço, a chave não funciona.
            isset($d['idr_chave']) && $d['idr_chave'] = trim(preg_replace('/^\s*bearer\s+/i', '', $d['idr_chave']));
            $d += ['idr_desde' => now()->toIso8601String(), 'idr_em' => '', 'idr_estado' => ''];
        }
        Ajuste::gravar($d);
        Auditoria::registrar('Configuração alterada', $g, ['campos' => array_keys($d)]);

        return redirect('/configuracoes#'.$g)->with('ok', 'Configuração salva.');
    }

    public function testar(Request $r, Notificador $n, Conectores $c, Ia $ia)
    {
        $q = $r->validate(['o_que' => 'required|in:wa,mail,ia,backup,zabbix,wazuh,integracao'])['o_que'];
        try {
            $m = match ($q) {
                'wa', 'mail' => (function () use ($n, $q) {
                    $l = Ajuste::lista($q.'_destinos') ?: throw new \RuntimeException('Cadastre pelo menos um destino.');
                    $n->enviar($q, $l[0], '✅ Teste do '.config('sj.nome').': os avisos estão funcionando.');

                    return 'Teste enviado para '.$l[0].'.';
                })(),
                'ia' => 'A IA respondeu: '.mb_substr($ia->perguntar('Responda apenas: funcionando.', []), 0, 100),
                'integracao' => (function () use ($n) {
                    EnvioExterno::create(['evento' => 'teste', 'dados' => ['mensagem' => 'Teste do '.config('sj.nome')]]);

                    return $n->enviarExternos() ? 'O infosjp-novo recebeu o teste.' : throw new \RuntimeException(EnvioExterno::latest('id')->value('erro') ?: 'há envios anteriores pendentes ou a integração está desligada.');
                })(),
                'backup' => app(\App\Services\BackupNuvem::class)->testar(),
                'zabbix' => $c->zabbix().' problema(s) lido(s) do Zabbix.',
                'wazuh' => $c->wazuh().' alerta(s) lido(s) do Wazuh.',
            };
        } catch (\Throwable $e) {
            return redirect('/configuracoes')->withErrors(['teste' => 'Não funcionou: '.mb_substr($e->getMessage(), 0, 250)]);
        }

        return redirect('/configuracoes')->with('ok', $m);
    }
}

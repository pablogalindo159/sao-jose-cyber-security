<?php

namespace App\Http\Controllers;

use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\Maquina;
use App\Services\Zabbix;
use Illuminate\Http\Request;
use Throwable;

/** Histórico longo (Zabbix) e gráficos do Grafana, dentro do painel. */
class AnaliseController extends Controller
{
    public const PERIODOS = [7 => '7 dias', 30 => '30 dias', 90 => '90 dias'];

    public const PAINEIS = ['sjcyber-geral' => 'Agora', 'sjcyber-longo' => 'Histórico longo', 'sjcyber-ranking' => 'Quem mais consome'];

    public function maquina(Request $r, Maquina $maquina, Zabbix $z)
    {
        return $this->tela($r, $maquina, $z);
    }

    public function dispositivo(Request $r, Dispositivo $dispositivo, Zabbix $z)
    {
        return $this->tela($r, $dispositivo, $z);
    }

    private function tela(Request $r, Maquina|Dispositivo $x, Zabbix $z)
    {
        abort_unless(Zabbix::ligado(), 404);
        $f = $r->validate(['dias' => 'nullable|integer|in:'.implode(',', array_keys(self::PERIODOS)), 'busca' => 'nullable|string|max:80']);
        $dias = (int) ($f['dias'] ?? 30);
        $series = $leituras = [];
        $prev = $erro = null;
        try {
            $series = $z->historico($x, $dias);
            if ($x instanceof Maquina) {
                $d = $dias === 30 ? $series : $z->historico($x, 30);
                $prev = isset($d['sj.disco']) ? Zabbix::previsao($d['sj.disco']['valores'], 30) : null;
            } elseif ($x->zbx_modelo) {
                $leituras = $z->leituras($x, $f['busca'] ?? '');
            }
        } catch (Throwable $e) {
            report($e);
            $erro = 'O motor de análise não respondeu. Tente de novo em instantes.';
        }

        return view('historico', compact('x', 'dias', 'series', 'prev', 'leituras', 'erro') + ['busca' => $f['busca'] ?? '']);
    }

    public function graficos(Request $r)
    {
        abort_unless(config('sj.graficos'), 404);
        $f = $r->validate(['painel' => 'nullable|in:'.implode(',', array_keys(self::PAINEIS)), 'cliente' => 'nullable|exists:clientes,id', 'de' => 'nullable|in:now-6h,now-24h,now-7d,now-30d,now-90d']);
        $p = $f['painel'] ?? 'sjcyber-geral';
        if ($p === 'sjcyber-longo' && ! config('sj.graficos_longo')) {
            $p = 'sjcyber-geral';
        }
        $de = $f['de'] ?? ($p === 'sjcyber-longo' ? 'now-90d' : 'now-24h');

        return view('graficos', ['p' => $p, 'de' => $de, 'cliente' => $f['cliente'] ?? null, 'clientes' => Cliente::where('ativo', true)->orderBy('nome')->get(['id', 'nome']),
            'url' => "/motor-graficos/d/$p?".http_build_query(['orgId' => 1, 'from' => $de, 'to' => 'now', 'theme' => 'dark', 'var-cliente' => $f['cliente'] ?? '$__all']).'&kiosk']);
    }

    /** O servidor web pergunta aqui antes de abrir o Grafana: quem não entrou no painel não passa. */
    public function acesso(Request $r)
    {
        abort_unless(config('sj.graficos'), 404);

        return response('', 204, ['X-WEBAUTH-USER' => $r->user()->email, 'X-WEBAUTH-ROLE' => $r->user()->can('administrar') ? 'Editor' : 'Viewer']);
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Auditoria;
use App\Models\Dispositivo;
use App\Services\PfSense;
use App\Services\Escopo;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class VpnController extends Controller
{
    private function busca(Request $r): array
    {
        $e = app(Escopo::class);
        $f = $r->validate(['cliente' => 'nullable|integer', 'dispositivo' => 'nullable|integer', 'usuario' => 'nullable|string|max:100', 'ip' => 'nullable|string|max:45', 'de' => 'nullable|date_format:Y-m-d', 'ate' => 'nullable|date_format:Y-m-d'])
            + ['cliente' => null, 'dispositivo' => null, 'usuario' => null, 'ip' => null, 'de' => null, 'ate' => null];
        $f['ate'] ??= now()->format('Y-m-d');
        $f['de'] ??= Carbon::parse($f['ate'])->subDays(29)->format('Y-m-d');
        $l = fn ($t) => '%'.mb_strtolower(str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $t)).'%';
        $q = DB::table('vpn_sessoes as s')->join('dispositivos as d', 'd.id', '=', 's.dispositivo_id')->join('clientes as c', 'c.id', '=', 'd.cliente_id')
            // Entra quem esteve conectado em algum momento do período, mesmo tendo começado antes.
            ->where('s.inicio', '<=', Carbon::parse($f['ate'])->endOfDay())->where('s.visto_em', '>=', Carbon::parse($f['de'])->startOfDay())
            ->when($e->cliente, fn ($q, $x) => $q->where('d.cliente_id', $x->id))->when($e->unidade, fn ($q, $x) => $q->where('d.unidade_id', $x->id))->when($f['dispositivo'], fn ($q, $x) => $q->where('d.id', $x))
            ->when($f['usuario'], fn ($q, $x) => $q->whereRaw("lower(s.usuario) like ? escape '!'", [$l($x)]))->when($f['ip'], fn ($q, $x) => $q->where(fn ($w) => $w->where('s.ip', $x)->orWhere('s.ip_vpn', $x)))
            ->orderByDesc('s.inicio')->orderByDesc('s.id')->select('s.*', 'd.nome as equipamento', 'c.nome as cliente');

        return [$f, $q];
    }

    public function acessos(Request $r)
    {
        [$f, $q] = $this->busca($r);

        return view('vpn', ['f' => $f, 'l' => $q->paginate(100)->withQueryString(), 'disp' => $f['dispositivo'] ? Dispositivo::find($f['dispositivo']) : null]);
    }

    public function csv(Request $r)
    {
        [$f, $q] = $this->busca($r);
        Auditoria::registrar('Acessos da VPN exportados', app(Escopo::class)->nome(), array_filter($f));

        return response()->streamDownload(function () use ($q) {
            $s = fn ($v) => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'".$v : (string) $v;
            $o = fopen('php://output', 'w');
            fwrite($o, "\xEF\xBB\xBF");
            fputcsv($o, ['Usuário', 'Cliente', 'Equipamento', 'VPN', 'Entrou', 'Saiu', 'Minutos', 'IP de origem', 'IP na VPN', 'Recebido (MB)', 'Enviado (MB)'], ';', '"', '');
            foreach ($q->limit(100000)->cursor() as $x) {
                $i = Carbon::parse($x->inicio);
                fputcsv($o, array_map($s, [$x->usuario, $x->cliente, $x->equipamento, $x->servidor, $i->format('d/m/Y H:i'), $x->fim ? Carbon::parse($x->fim)->format('d/m/Y H:i') : '', (int) $i->diffInMinutes($x->fim ?? $x->visto_em), $x->ip, $x->ip_vpn, number_format($x->rx / 1048576, 1, ',', ''), number_format($x->tx / 1048576, 1, ',', '')]), ';', '"', '');
            }
        }, 'acessos-vpn-'.$f['de'].'-a-'.$f['ate'].'.csv', ['Content-Type' => 'text/csv; charset=utf-8']);
    }

    /** Linha de chave para colar no pfSense. */
    public function chave(Request $r, Dispositivo $dispositivo)
    {
        abort_unless($dispositivo->integracao === 'pfsense' && str_starts_with((string) $dispositivo->int_senha, PfSense::PREFIXO), 404);
        $ips = $r->validate(['ips' => ['nullable', 'max:200', 'regex:/^[0-9.,\s]+$/']])['ips'] ?? null;
        $l = $ips ? array_values(array_filter(preg_split('/[\s,]+/', $ips), fn ($i) => filter_var($i, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4))) : PfSense::origens($dispositivo);

        return view('dispositivos.chave', ['d' => $dispositivo->load('cliente', 'maquina'), 'ips' => $l, 'linha' => $l ? PfSense::linha($dispositivo, $l) : null]);
    }
}

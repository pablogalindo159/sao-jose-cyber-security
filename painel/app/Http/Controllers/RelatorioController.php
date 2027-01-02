<?php

namespace App\Http\Controllers;

use App\Models\Cliente;
use App\Models\Incidente;
use App\Services\Relatorio;
use App\Services\Escopo;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class RelatorioController extends Controller
{
    public function index(Escopo $e)
    {
        return view('relatorios.index', ['e' => $e, 'clientes' => Cliente::with('unidades')->orderBy('nome')->get()]);
    }

    private function filtro(Request $r): array
    {
        $d = $r->validate(['cliente' => 'required|exists:clientes,id', 'unidade' => 'nullable|integer', 'inicio' => 'required|date', 'fim' => 'required|date|after_or_equal:inicio']);
        $c = Cliente::findOrFail($d['cliente']);
        $u = empty($d['unidade']) ? null : $c->unidades()->findOrFail($d['unidade']);
        $de = Carbon::parse($d['inicio'])->startOfDay();
        $ate = Carbon::parse($d['fim'])->endOfDay()->min(now());
        abort_if($de->diffInDays($ate) > 400, 422, 'Escolha um período de até 400 dias.');

        return [$c, $u, $de, $ate];
    }

    public function gerar(Request $r, Relatorio $rel)
    {
        return view('relatorios.ver', $rel->dados(...$this->filtro($r)));
    }

    public function pdf(Request $r, Relatorio $rel)
    {
        [$c, $u, $de, $ate] = $this->filtro($r);

        return response($rel->pdf($rel->dados($c, $u, $de, $ate)), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="relatorio-'.$c->id.'-'.$de->format('Y-m-d').'.pdf"']);
    }

    public function csv(Request $r, Relatorio $rel)
    {
        [$c, $u, $de, $ate] = $this->filtro($r);
        // Planilhas executam textos iniciados por = + - @; o apóstrofo impede.
        $s = fn ($v) => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'".$v : (string) $v;
        $f = fopen('php://temp', 'r+');
        fwrite($f, "\xEF\xBB\xBF");
        fputcsv($f, ['Número', 'Aberto', 'Resolvido', 'Severidade', 'Categoria', 'Equipamento', 'Incidente', 'Responsável', 'Solução', 'No prazo'], ';', '"', '');
        foreach ($rel->incidentes($c, $u, $de, $ate) as $i) {
            fputcsv($f, array_map($s, [$i->id, $i->aberto_em->format('d/m/Y H:i'), $i->resolvido_em?->format('d/m/Y H:i'), Incidente::SEVERIDADES[$i->severidade], $i->categoria, $i->maquina_id || $i->dispositivo_id ? $i->origem()->titulo() : '', $i->titulo, $i->responsavel?->name, $i->nota, $i->atrasado() ? 'Não' : 'Sim']), ';', '"', '');
        }
        rewind($f);

        return response(stream_get_contents($f), 200, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="incidentes-'.$c->id.'-'.$de->format('Y-m-d').'.csv"']);
    }
}

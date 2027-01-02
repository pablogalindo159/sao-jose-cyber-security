<?php

namespace App\Http\Controllers;

use App\Models\Auditoria;
use App\Models\Cliente;
use App\Models\Rack;
use App\Models\RackItem;
use App\Models\RackPorta;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use App\Services\Escopo;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class RackController extends Controller
{
    public function index(Escopo $e)
    {
        return view('racks.index', ['racks' => $e->em(Rack::with('cliente', 'unidade'))->withCount('itens')->orderBy('cliente_id')->orderBy('nome')->paginate(50), 'clientes' => Cliente::with('unidades')->where('ativo', true)->when($e->cliente, fn ($q, $c) => $q->whereKey($c->id))->orderBy('nome')->get()]);
    }

    public function criar(Request $r)
    {
        $d = $r->validate(['cliente_id' => ['required', Rule::exists('clientes', 'id')->where('ativo', true)], 'unidade_id' => ['nullable', Rule::exists('unidades', 'id')->where('cliente_id', $r->input('cliente_id'))], 'nome' => 'required|string|max:120', 'altura' => 'required|integer|between:1,60', 'observacoes' => 'nullable|string|max:1000']);
        $k = Rack::create($d);
        Auditoria::registrar('Rack criado', $k->cliente->nome.' / '.$k->nome);

        return redirect("/racks/{$k->id}")->with('ok', 'Rack criado. Agora adicione os equipamentos.');
    }

    public function show(Rack $rack)
    {
        return view('racks.show', $this->dados($rack));
    }

    private function dados(Rack $rack): array
    {
        $rack->load('cliente', 'unidade', 'itens.lista', 'itens.dispositivo', 'itens.maquina');

        return ['rack' => $rack, 'itens' => $rack->itens->sortByDesc('posicao')->values(), 'dispositivos' => $rack->cliente->dispositivos()->orderBy('nome')->get(['id', 'nome']), 'maquinas' => $rack->cliente->maquinas()->whereNull('desvinculada_em')->orderBy('nome')->get(['id', 'nome', 'apelido'])];
    }

    public function item(Request $r, Rack $rack, ?RackItem $item = null)
    {
        $item ??= new RackItem(['codigo' => (string) Str::uuid(), 'rack_id' => $rack->id]);
        abort_unless($item->rack_id === $rack->id, 404);
        $d = $r->validate([
            'nome' => 'required|string|max:120', 'tipo' => ['required', Rule::in(array_keys(RackItem::TIPOS))], 'posicao' => 'required|integer|between:1,'.$rack->altura, 'altura' => 'required|integer|between:1,20', 'portas' => 'required|integer|between:0,96', 'etiqueta' => 'nullable|string|max:250',
            'dispositivo_id' => ['nullable', Rule::exists('dispositivos', 'id')->where('cliente_id', $rack->cliente_id)], 'maquina_id' => ['nullable', Rule::exists('maquinas', 'id')->where('cliente_id', $rack->cliente_id)],
        ]);
        $topo = $d['posicao'] + $d['altura'] - 1;
        if ($topo > $rack->altura) {
            return back()->withInput()->withErrors(['posicao' => 'O equipamento passa da altura do rack.']);
        }
        foreach ($rack->itens()->where('id', '!=', $item->id ?? 0)->get() as $x) {
            if ($d['posicao'] <= $x->posicao + $x->altura - 1 && $topo >= $x->posicao) {
                return back()->withInput()->withErrors(['posicao' => "A posição já está ocupada por {$x->nome}."]);
            }
        }
        $item->fill($d)->save();
        Auditoria::registrar('Equipamento do rack salvo', $rack->nome.' / '.$item->nome);

        return redirect("/racks/{$rack->id}#i{$item->id}")->with('ok', 'Equipamento salvo.');
    }

    public function removerItem(Rack $rack, RackItem $item)
    {
        abort_unless($item->rack_id === $rack->id, 404);
        Auditoria::registrar('Equipamento removido do rack', $rack->nome.' / '.$item->nome);
        $item->delete();

        return redirect("/racks/{$rack->id}")->with('ok', 'Equipamento removido.');
    }

    public function porta(Request $r, RackItem $item)
    {
        $d = $r->validate(['numero' => 'required|integer|between:1,'.max(1, $item->portas), 'destino' => 'nullable|string|max:120', 'vlan' => 'nullable|string|max:30', 'etiqueta' => 'nullable|string|max:250', 'situacao' => ['required', Rule::in(array_keys(RackPorta::SITUACOES))], 'obs' => 'nullable|string|max:250']);
        $item->lista()->updateOrCreate(['numero' => $d['numero']], $d);
        Auditoria::registrar('Porta do rack salva', "{$item->rack->nome} / {$item->nome} / porta {$d['numero']}");

        return redirect("/q/{$item->codigo}?porta={$d['numero']}")->with('ok', "Porta {$d['numero']} salva.");
    }

    /** Endereço gravado no QR Code da etiqueta. Exige login. */
    public function qr(Request $r, string $codigo)
    {
        $i = RackItem::with('rack.cliente', 'rack.unidade', 'lista', 'dispositivo', 'maquina')->where('codigo', $codigo)->firstOrFail();

        return view('racks.item', ['i' => $i, 'porta' => min(max(0, (int) $r->query('porta')), $i->portas)]);
    }

    /** Chega pelo QR da etiqueta do infosjp-novo: acha o equipamento ou a porta onde ele está ligado. */
    public function etiqueta(Request $r)
    {
        $c = trim((string) ($r->validate(['c' => 'required|string|max:250'])['c']));
        if ($i = RackItem::where('etiqueta', $c)->first()) {
            return redirect("/q/{$i->codigo}");
        }
        if ($p = RackPorta::with('item')->where('etiqueta', $c)->first()) {
            return redirect("/q/{$p->item->codigo}?porta={$p->numero}");
        }

        return redirect('/racks')->withErrors(['etiqueta' => 'Nenhum equipamento ou porta usa esta etiqueta.']);
    }

    public function etiquetas(Rack $rack)
    {
        $w = new Writer(new ImageRenderer(new RendererStyle(160, 1), new SvgImageBackEnd));

        return view('racks.etiquetas', ['rack' => $rack->load('cliente'), 'itens' => $rack->itens()->orderByDesc('posicao')->get()->map(fn ($i) => [$i, 'data:image/svg+xml;base64,'.base64_encode($w->writeString($i->url()))])]);
    }

    public function excluir(Rack $rack)
    {
        Auditoria::registrar('Rack excluído', $rack->cliente->nome.' / '.$rack->nome);
        $rack->delete();

        return redirect('/racks')->with('ok', 'Rack excluído.');
    }
}

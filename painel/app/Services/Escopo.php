<?php

namespace App\Services;

use App\Models\AnaliseConfig;
use App\Models\AtualizacaoWindows;
use App\Models\Backup;
use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\DnsServidor;
use App\Models\Endereco;
use App\Models\Evento;
use App\Models\Incidente;
use App\Models\Maquina;
use App\Models\Protecao;
use App\Models\Rack;
use App\Models\Unidade;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/** O que está escolhido no topo: todos os clientes, uma empresa ou uma filial. Só filtra a tela, não é permissão. */
class Escopo
{
    public const SESSAO = 'escopo';

    public function __construct(public readonly ?Cliente $cliente = null, public readonly ?Unidade $unidade = null) {}

    /** O ?cliente= de um atalho vale só naquela página, sem mudar o que foi escolhido. */
    public static function ler(Request $r): self
    {
        $s = (array) $r->session()->get(self::SESSAO, []);
        $q = $r->isMethod('GET') ? $r->query('cliente') : null;
        if (is_string($q) && ctype_digit($q) && strlen($q) < 18 && (int) $q !== ($s['cliente'] ?? null) && $c = Cliente::find((int) $q)) {
            return new self($c);
        }
        if (empty($s['cliente'])) {
            return new self;
        }
        $c = Cliente::where('ativo', true)->find($s['cliente']);
        $u = $c && ! empty($s['unidade']) ? $c->unidades()->find($s['unidade']) : null;
        if (! $c || (! empty($s['unidade']) && ! $u)) {
            $r->session()->forget(self::SESSAO);

            return new self;
        }

        return new self($c, $u);
    }

    public function todos(): bool
    {
        return ! $this->cliente;
    }

    public function nome(): string
    {
        return $this->unidade?->nome ?? $this->cliente?->nome ?? 'Todos os clientes';
    }

    /** Valor usado no seletor. */
    public function valor(): string
    {
        return $this->unidade ? 'u:'.$this->unidade->id : ($this->cliente ? 'c:'.$this->cliente->id : 'todos');
    }

    public function tem(?int $cliente, ?int $unidade = null): bool
    {
        return (! $this->cliente || $this->cliente->id === $cliente) && (! $this->unidade || $this->unidade->id === $unidade);
    }

    public function em(Builder $q): Builder
    {
        if (! $this->cliente) {
            return $q;
        }
        $m = $q->getModel();
        $col = fn ($c) => $m->qualifyColumn($c);
        $u = $this->unidade;
        $maq = fn () => Maquina::select('id')->where('cliente_id', $this->cliente->id)->when($u, fn ($x) => $x->where('unidade_id', $u->id));
        $disp = fn () => Dispositivo::select('id')->where('cliente_id', $this->cliente->id)->when($u, fn ($x) => $x->where('unidade_id', $u->id));
        if ($m instanceof AnaliseConfig) {
            return $q->whereIn($col('dispositivo_id'), $disp());
        }
        if ($m instanceof AtualizacaoWindows) {
            return $q->whereIn($col('maquina_id'), $maq());
        }
        $q->where($col('cliente_id'), $this->cliente->id);
        if (! $u) {
            return $q;
        }

        return match (true) {
            $m instanceof Maquina, $m instanceof Dispositivo, $m instanceof Rack => $q->where($col('unidade_id'), $u->id),
            $m instanceof Backup => $q->whereIn($col('maquina_id'), $maq()),
            // O que é da empresa inteira também vale para a filial: esconder um alerta seria pior que repetir.
            $m instanceof Incidente => $q->where(fn ($w) => $w->whereIn($col('maquina_id'), $maq())->orWhereIn($col('dispositivo_id'), $disp())
                ->orWhere(fn ($x) => $x->whereNull($col('maquina_id'))->whereNull($col('dispositivo_id'))->where(fn ($y) => $y->whereNull($col('unidade_id'))->orWhere($col('unidade_id'), $u->id)))),
            $m instanceof Evento, $m instanceof Protecao => $q->where(fn ($w) => $w->whereIn($col('maquina_id'), $maq())->orWhereIn($col('dispositivo_id'), $disp())
                ->orWhere(fn ($x) => $x->whereNull($col('maquina_id'))->whereNull($col('dispositivo_id')))),
            $m instanceof DnsServidor => $q->where(fn ($w) => $w->whereIn($col('maquina_id'), $maq())->orWhere(fn ($x) => $x->whereNull($col('maquina_id'))->where(fn ($y) => $y->whereNull($col('unidade_id'))->orWhere($col('unidade_id'), $u->id)))),
            $m instanceof Endereco => $q->where(fn ($w) => $w->whereIn($col('maquina_id'), $maq())->orWhereNull($col('maquina_id'))),
            default => $q,
        };
    }
}

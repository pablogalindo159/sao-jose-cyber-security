<?php

namespace App\Services;

use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\Incidente;
use App\Models\Maquina;
use Illuminate\Support\Collection;

/** Situação de cada equipamento, filial e empresa neste momento. Uma leitura por página, usada no seletor, no início e na TV. */
class Panorama
{
    public const ROTULOS = ['online' => 'Online', 'atencao' => 'Atenção', 'offline' => 'Fora do ar', 'sem dados' => 'Sem dados'];

    private ?Collection $maquinas = null;

    private Collection $dispositivos;

    private Collection $abertos;

    private ?Collection $clientes = null;

    private array $com = [];

    private function ler(): void
    {
        if ($this->maquinas) {
            return;
        }
        $this->maquinas = Maquina::emUso()->get(['id', 'uuid', 'nome', 'apelido', 'cliente_id', 'unidade_id', 'tipo', 'sistema', 'visto_em', 'desvinculada_em', 'avisar_offline', 'atual']);
        $this->dispositivos = Dispositivo::emUso()->orderBy('nome')->get(['id', 'nome', 'ip', 'tipo', 'cliente_id', 'unidade_id', 'verificado_em', 'respondeu_em', 'resposta_ms', 'falhas', 'direto_hash', 'direto_min', 'direto_em']);
        $this->abertos = Incidente::whereNull('resolvido_em')->get(['id', 'maquina_id', 'dispositivo_id', 'cliente_id', 'unidade_id', 'severidade']);
        foreach ($this->abertos as $i) {
            $this->com[$i->maquina_id ? 'm'.$i->maquina_id : 'd'.$i->dispositivo_id] = true;
        }
    }

    public function maquinas(Escopo $e): Collection
    {
        $this->ler();

        return $this->maquinas->filter(fn ($m) => $e->tem($m->cliente_id, $m->unidade_id))->values();
    }

    public function dispositivos(Escopo $e): Collection
    {
        $this->ler();

        return $this->dispositivos->filter(fn ($d) => $e->tem($d->cliente_id, $d->unidade_id))->values();
    }

    public function equipamentos(Escopo $e): Collection
    {
        return collect($this->maquinas($e)->all())->concat($this->dispositivos($e)->all());
    }

    /** Computador comum desligado não é problema: só conta quando pediram para avisar. */
    public function situacao(Maquina|Dispositivo $x): string
    {
        $s = $x->situacao();
        $m = $x instanceof Maquina;
        if ($s === 'offline' && $m && $x->tipo !== 'servidor' && ! $x->avisar_offline) {
            return 'sem dados';
        }

        return $s === 'online' && isset($this->com[($m ? 'm' : 'd').$x->id]) ? 'atencao' : $s;
    }

    public function estado(Collection $equip): string
    {
        $s = $equip->map(fn ($e) => [$this->situacao($e), $e instanceof Dispositivo && in_array($e->tipo, Dispositivo::DERRUBA, true)])->reject(fn ($x) => $x[0] === 'sem dados');
        $l = $s->pluck(0);

        return match (true) {
            $l->isEmpty() => 'sem dados',
            $s->contains(fn ($x) => $x[1] && $x[0] === 'offline'), ! $l->contains('online') && ! $l->contains('atencao') => 'offline',
            $l->contains('offline'), $l->contains('atencao') => 'atencao',
            default => 'online',
        };
    }

    /** Porcentagem do que está no ar e sem alerta. Nulo: nada para contar. */
    public function saude(Collection $equip): ?int
    {
        $l = $equip->map(fn ($e) => $this->situacao($e))->reject(fn ($s) => $s === 'sem dados');

        return $l->isEmpty() ? null : (int) round($l->filter(fn ($s) => $s === 'online')->count() / $l->count() * 100);
    }

    /** Empresas ativas, cada uma com as filiais, e o estado de tudo. */
    public function clientes(): Collection
    {
        if ($this->clientes) {
            return $this->clientes;
        }
        $this->ler();
        $eq = collect($this->maquinas->all())->concat($this->dispositivos->all())->groupBy('cliente_id');
        $ab = $this->abertos->groupBy('cliente_id');

        return $this->clientes = Cliente::where('ativo', true)->with('unidades')->orderBy('nome')->get()->each(function (Cliente $c) use ($eq, $ab) {
            $l = $eq->get($c->id, collect());
            $i = $ab->get($c->id, collect());
            $por = $l->groupBy(fn ($e) => (int) $e->unidade_id);
            foreach ($c->unidades as $u) {
                $u->equip = $por->get($u->id, collect());
                $ids = [$u->equip->whereInstanceOf(Maquina::class)->pluck('id'), $u->equip->whereInstanceOf(Dispositivo::class)->pluck('id')];
                $u->alertas = $i->filter(fn ($x) => $x->unidade_id === $u->id || ($x->maquina_id && $ids[0]->contains($x->maquina_id)) || ($x->dispositivo_id && $ids[1]->contains($x->dispositivo_id)));
                $u->estado = $this->comAlerta($this->estado($u->equip), $u->alertas);
            }
            // Loja 2 antes da Loja 10.
            $c->setRelation('unidades', $c->unidades->sortBy('nome', SORT_NATURAL | SORT_FLAG_CASE)->values());
            $c->equip = $l;
            $c->alertas = $i;
            $c->soltos = $por->get(0, collect());
            $est = $c->unidades->pluck('estado')->push($c->soltos->isEmpty() ? 'sem dados' : $this->estado($c->soltos));
            $c->estado = $this->comAlerta(collect(['offline', 'atencao', 'online'])->first(fn ($s) => $est->contains($s), 'sem dados'), $i);
        });
    }

    private function comAlerta(string $s, Collection $alertas): string
    {
        return $s === 'online' && $alertas->whereIn('severidade', ['critica', 'alta'])->isNotEmpty() ? 'atencao' : $s;
    }

    public function abertos(): Collection
    {
        $this->ler();

        return $this->abertos;
    }
}

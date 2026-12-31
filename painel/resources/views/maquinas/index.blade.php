@extends('base')@section('titulo','Máquinas')@section('corpo')
<div class="topo"><h1>Máquinas</h1><a class="bt s" href="/instalacao">Como instalar</a></div>
<form class="filtros"><label>Buscar<input name="busca" value="{{ $f['busca'] ?? '' }}"></label>
<label>Cliente<select name="cliente"><option value="">Todos</option>@foreach($clientes as $c)<option value="{{ $c->id }}" @selected(($f['cliente'] ?? '')==$c->id)>{{ $c->nome }}</option>@endforeach</select></label>
<label>Situação<select name="situacao"><option value="">Todas</option>@foreach(['online'=>'Online','offline'=>'Offline','desvinculada'=>'Desvinculada'] as $k=>$n)<option value="{{ $k }}" @selected(($f['situacao'] ?? '')===$k)>{{ $n }}</option>@endforeach</select></label>
<label>Tipo<select name="tipo"><option value="">Todos</option>@foreach(['estacao'=>'Estação','servidor'=>'Servidor'] as $k=>$n)<option value="{{ $k }}" @selected(($f['tipo'] ?? '')===$k)>{{ $n }}</option>@endforeach</select></label><button class="bt s">Filtrar</button></form>
<section class="cx">@if($maquinas->isEmpty())<p class="vazio">Nenhuma máquina encontrada.</p>@else<div class="rola"><table style="min-width:760px"><thead><tr><th>Nome</th><th>Cliente</th><th>Situação</th><th class="n">CPU</th><th class="n">Memória</th><th class="n">Disco</th><th>Incidentes</th></tr></thead><tbody>
@foreach($maquinas as $m)<tr><td><a href="/maquinas/{{ $m->uuid }}">{{ $m->titulo() }}</a><div class="sec peq">{{ $m->sistema_versao }}</div></td><td>{{ $m->cliente->nome }}<div class="sec peq">{{ $m->unidade?->nome }}</div></td>
<td><span class="tag {{ $m->situacao() }}">{{ ucfirst($m->situacao()) }}</span></td>@foreach(['cpu','memoria','disco'] as $k)<td class="n">{{ $m->online() && isset($m->atual[$k]) ? round($m->atual[$k]).'%' : '—' }}</td>@endforeach
<td>@if($m->abertos)<span class="tag media">{{ $m->abertos }}</span>@else—@endif</td></tr>@endforeach</tbody></table></div>@endif</section>{{ $maquinas->links() }}@endsection

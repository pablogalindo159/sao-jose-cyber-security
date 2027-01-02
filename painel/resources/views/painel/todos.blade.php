@extends('base')@section('titulo','Visão geral')@section('atualiza','60')
@section('corpo')
@php($rot = \App\Services\Panorama::ROTULOS)@php($tg = ['online'=>'online','atencao'=>'media','offline'=>'offline','sem dados'=>''])@php($qu = $clientes->sum(fn($c)=>$c->unidades->count()))
@include('partes.avisos')
<div class="topo"><div><h1>Visão geral</h1><span class="sec">{{ $clientes->count() }} {{ $clientes->count()===1?'cliente':'clientes' }}, {{ $qu }} {{ $qu===1?'unidade':'unidades' }}</span></div><div class="acoes">@include('partes.periodo')<a class="bt n" href="/relatorios">@include('partes.ic',['n'=>'doc'])Gerar relatório</a></div></div>
@include('partes.cartoes')
<div class="linha l1">@include('partes.rede')@include('partes.rosca')</div>
<section class="cx"><h2>Empresas<a href="/clientes">Ver cadastro</a></h2>
@if($clientes->isEmpty())<p class="vazio">Nenhum cliente ainda.</p>@can('operar')<a class="bt" href="/clientes/novo">Novo cliente</a>@endcan @else<form method="post" action="/ver">@csrf<div class="rola"><table style="min-width:720px"><thead><tr><th>Empresa</th><th class="n">Unidades</th><th class="n">Equipamentos</th><th>Situação</th><th class="n" title="Equipamentos no ar e sem alerta">Saúde</th><th>Backup</th><th></th></tr></thead><tbody>
@foreach($clientes->sortBy(fn($c)=>[['offline'=>0,'atencao'=>1,'online'=>2,'sem dados'=>3][$c->estado],$c->nome]) as $c)@php($nf=$c->unidades->where('estado','offline')->count())@php($sd=$p->saude($c->equip))@php($bk=$backups->get($c->id))
<tr><td><a class="tt" href="/clientes/{{ $c->id }}"><b>{{ $c->nome }}</b></a></td><td class="n">{{ $c->unidades->count() }}</td><td class="n">{{ $c->equip->count() }}</td><td><span class="tag {{ $tg[$c->estado] }}">{{ $c->estado==='offline' && $nf && $c->unidades->count()>1 ? ($nf===1?'1 filial fora':"$nf filiais fora") : ($c->estado==='online'?'Tudo certo':$rot[$c->estado]) }}</span></td><td class="n">{{ $sd===null?'—':$sd.'%' }}</td><td>@if($bk===null)<span class="sec">Sem acompanhamento</span>@elseif($bk)<span class="t-ruim">{{ $bk }} com problema</span>@else Em dia @endif</td><td class="n"><button class="lk" name="alvo" value="c:{{ $c->id }}">Ver só esta</button></td></tr>@endforeach</tbody></table></div></form>@endif</section>
<section class="cx"><h2>Alertas recentes<a href="/incidentes">Ver todos</a></h2>@if($recentes->isEmpty())<p class="vazio">Nenhum alerta registrado.</p>@else @include('partes.incidentes',['incidentes'=>$recentes])@endif</section>
@endsection

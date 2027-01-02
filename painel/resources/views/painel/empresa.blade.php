@extends('base')@section('titulo',$c?->nome ?? $e->nome())@section('atualiza','60')
@section('corpo')
@php($rot = \App\Services\Panorama::ROTULOS)@php($tg = ['online'=>'online','atencao'=>'media','offline'=>'offline','sem dados'=>''])@php($us=$c?->unidades ?? collect())
@include('partes.avisos')
<div class="topo"><div><h1>{{ $e->nome() }}</h1><span class="sec">{{ $us->count() }} {{ $us->count()===1?'unidade':'unidades' }}, {{ $total }} {{ $total===1?'equipamento':'equipamentos' }}</span></div><div class="acoes">@include('partes.periodo')<a class="bt n" href="/clientes/{{ $e->cliente->id }}">Abrir cadastro</a><a class="bt n" href="/relatorios?cliente={{ $e->cliente->id }}">@include('partes.ic',['n'=>'doc'])Gerar relatório</a></div></div>
@include('partes.cartoes')
@if($us->isEmpty())<section class="cx"><p class="vazio">Nenhuma filial cadastrada. Os equipamentos aparecem juntos.</p></section>@else
<h2 class="solto">Filiais<small>toque em uma para ver só ela</small></h2>
<form class="lojas" method="post" action="/ver">@csrf @foreach($us as $u)@php($nt=$internet->get($u->id)?->first())@php($em=$nt ? $nt['links']->firstWhere('uso',true) : null)@php($on=$u->equip->filter(fn($x)=>$x->situacao()==='online')->count())
<button class="cx loja {{ strtok($u->estado,' ') }}" name="alvo" value="u:{{ $u->id }}"><span class="cab"><b>{{ $u->nome }}@if($u->central) <small>central</small>@endif</b><span class="tag {{ $tg[$u->estado] }}">{{ $rot[$u->estado] }}</span></span>
<span>Internet<b>{{ $em ? $em['nome'] : ($nt ? 'Nenhum link em uso' : 'Sem leitura') }}</b></span><span>Equipamentos<b>{{ $on }} de {{ $u->equip->count() }} no ar</b></span><span>Alertas<b>{{ $u->alertas->count() }}</b></span></button>@endforeach</form>
@if($c->soltos->isNotEmpty())<p class="sec">{{ $c->soltos->count() }} {{ $c->soltos->count()===1?'equipamento':'equipamentos' }} sem filial marcada. <a href="/clientes/{{ $c->id }}">Ver no cadastro</a></p>@endif @endif
<div class="linha l1">@include('partes.rede')@include('partes.rosca')</div>
@if($mapa && $mapa['filhas']->isNotEmpty())<section class="cx"><h2>Mapa das filiais</h2>@include('partes.mapa')</section>@endif
<section class="cx"><h2>Alertas de {{ $e->nome() }}<a href="/incidentes">Ver todos</a></h2>@if($recentes->isEmpty())<p class="vazio">Nenhum alerta registrado.</p>@else @include('partes.incidentes',['incidentes'=>$recentes])@endif</section>
@endsection

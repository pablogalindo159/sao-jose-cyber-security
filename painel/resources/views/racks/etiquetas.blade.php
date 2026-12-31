@extends('base')@section('titulo','Etiquetas')@section('corpo')
<div class="topo nprint"><h1>Etiquetas de {{ $rack->nome }}</h1><button class="bt" type="button" data-imprime>Imprimir</button></div>
<div class="etqs">@foreach($itens as [$i,$q])<div class="etq"><img src="{{ $q }}" alt="QR Code de {{ $i->nome }}"><div><b>{{ $i->nome }}</b><br>{{ $rack->nome }} · {{ $i->posicao }} U<br>{{ config('sj.empresa') }}<br>{{ config('sj.telefone') }}</div></div>@endforeach</div>@endsection

@extends('base')@section('titulo','Arquivos')@section('corpo')
<div class="topo"><div><h1>Arquivos</h1><span class="sec">Quem apagou, alterou ou renomeou arquivos nas pastas compartilhadas</span></div></div>
<section class="cx"><h2>Registrando</h2>@if($ligadas->isEmpty())<p class="vazio">Nenhum servidor ainda. Escolha um abaixo e informe as pastas.</p>@else<div class="rola"><table><thead><tr><th>Servidor</th><th>Cliente</th><th>Pastas</th><th>Situação</th></tr></thead><tbody>
@foreach($ligadas as $m)<tr><td><a href="/arquivos/{{ $m->uuid }}">{{ $m->titulo() }}</a></td><td>{{ $m->cliente->nome }}</td><td>{{ implode(', ',$m->pastas_registradas) }}</td><td>@include('arquivos.situacao')</td></tr>@endforeach</tbody></table></div>@endif</section>
<section class="cx"><h2>Ligar em outro computador</h2>@if($outras->isEmpty())<p class="vazio">Nenhum outro computador com Windows.</p>@else<div class="rola"><table><thead><tr><th>Computador</th><th>Cliente</th><th>Tipo</th><th></th></tr></thead><tbody>
@foreach($outras as $m)<tr><td>{{ $m->titulo() }}</td><td>{{ $m->cliente->nome }}</td><td>{{ $m->tipo==='servidor'?'Servidor':'Estação' }}</td><td><a href="/arquivos/{{ $m->uuid }}">Escolher pastas</a></td></tr>@endforeach</tbody></table></div>@endif
<p class="sec peq">Ligue no computador onde as pastas ficam guardadas, não nos que acessam. Funciona só no Windows.</p></section>@endsection

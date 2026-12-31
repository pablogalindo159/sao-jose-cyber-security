@extends('base')@section('titulo','Clientes')@section('corpo')
<div class="topo"><h1>Clientes</h1>@can('operar')<a class="bt" href="/clientes/novo">Novo cliente</a>@endcan</div>
<form class="filtros"><label>Buscar por nome ou documento<input name="busca" value="{{ $busca }}"></label><button class="bt s">Buscar</button></form>
<section class="cx">@if($clientes->isEmpty())<p class="vazio">Nenhum cliente encontrado.</p>@else<div class="rola"><table><thead><tr><th>Nome</th><th>Contato</th><th class="n">Máquinas</th><th>Situação</th></tr></thead><tbody>
@foreach($clientes as $c)<tr><td><a href="/clientes/{{ $c->id }}">{{ $c->nome }}</a></td><td>{{ $c->telefone ?: '—' }}</td><td class="n">{{ $c->maquinas_count }}</td><td><span class="tag {{ $c->ativo ? 'bom' : '' }}">{{ $c->ativo ? 'Ativo' : 'Inativo' }}</span></td></tr>@endforeach
</tbody></table></div>@endif</section>{{ $clientes->links() }}@endsection

@extends('base')@section('titulo','Abrir chamado')@section('corpo')
<div class="topo"><h1>Abrir chamado</h1></div><form class="cx" method="post" action="/incidentes" style="max-width:640px">@csrf
<label>Cliente<select name="cliente_id" required><option value="">Escolha</option>@foreach($clientes as $c)<option value="{{ $c->id }}" @selected(old('cliente_id',$cliente)==$c->id)>{{ $c->nome }}</option>@endforeach</select></label>
<label>O que aconteceu<input name="titulo" maxlength="200" value="{{ old('titulo') }}" required></label><label>Detalhes<textarea name="descricao" rows="4" maxlength="5000">{{ old('descricao') }}</textarea></label>
<label>Prioridade<select name="severidade">@foreach(\App\Models\Incidente::SEVERIDADES as $k=>$n)<option value="{{ $k }}" @selected(old('severidade','media')===$k)>{{ $n }}</option>@endforeach</select></label><button class="bt">Abrir chamado</button></form>@endsection

@extends('porta')@section('titulo','Verificação')@section('corpo')
<form method="post" action="/2fa">@csrf
<label>Código do aplicativo autenticador<input name="codigo" inputmode="text" autocomplete="one-time-code" maxlength="11" required autofocus></label>
<p class="sec peq">Sem o celular? Digite um dos códigos de recuperação.</p><button class="bt">Confirmar</button></form>
<form method="post" action="/sair" style="margin-top:10px">@csrf<button class="bt s">Sair</button></form>@endsection

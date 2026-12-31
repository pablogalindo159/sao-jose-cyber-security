@extends('porta')@section('titulo','Entrar')@section('corpo')
<form method="post" action="/entrar">@csrf
<label>E-mail<input type="email" name="email" value="{{ old('email') }}" autocomplete="username" required autofocus></label>
<label>Senha<input type="password" name="password" autocomplete="current-password" required></label>
<button class="bt">Entrar</button></form>@endsection

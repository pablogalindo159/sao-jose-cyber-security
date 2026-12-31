@extends('porta')@section('titulo','Configurar 2FA')@section('corpo')
<p>Leia o QR Code no Google Authenticator, Microsoft Authenticator ou similar.</p>
<img class="qr" src="{{ $qr }}" alt="QR Code para o aplicativo autenticador">
<details class="peq"><summary>Digitar a chave manualmente</summary><pre>{{ $segredo }}</pre></details>
<form method="post" action="/2fa/configurar" style="margin-top:14px">@csrf
<label>Código de 6 dígitos<input name="codigo" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required></label><button class="bt">Ativar</button></form>@endsection

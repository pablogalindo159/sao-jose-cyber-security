<!doctype html>
<html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>@yield('titulo') · {{ config('sj.nome') }}</title><link rel="icon" type="image/png" href="/assets/simbolo.png"><link rel="apple-touch-icon" href="/assets/simbolo-app.png"><link rel="stylesheet" href="/assets/app.css?v={{ config('sj.versao') }}"></head>
<body><div class="porta"><div class="cx"><img class="placa" src="/assets/logo-claro.png?v={{ config('sj.versao') }}" alt="{{ config('sj.empresa') }}" width="900" height="352"><div class="m"><div><h1>{{ config('sj.nome') }}</h1></div></div>
@if($errors->any())<div class="msg erro" role="alert">{{ $errors->first() }}</div>@endif
@yield('corpo')</div></div></body></html>

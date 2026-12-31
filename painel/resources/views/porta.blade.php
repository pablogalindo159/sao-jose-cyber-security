<!doctype html>
<html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>@yield('titulo') · {{ config('sj.nome') }}</title><link rel="icon" href="/assets/logo.svg"><link rel="stylesheet" href="/assets/app.css"></head>
<body><div class="porta"><div class="cx"><div class="m"><img src="/assets/logo.svg" alt=""><div><h1>{{ config('sj.nome') }}</h1><div class="sec peq">{{ config('sj.empresa') }}</div></div></div>
@if($errors->any())<div class="msg erro" role="alert">{{ $errors->first() }}</div>@endif
@yield('corpo')</div></div></body></html>

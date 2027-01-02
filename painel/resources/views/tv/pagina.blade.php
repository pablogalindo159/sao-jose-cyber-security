<!doctype html>
<html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>TV · {{ config('sj.nome') }}</title><link rel="icon" type="image/png" href="/assets/simbolo.png"><link rel="stylesheet" href="/assets/tv.css?v={{ config('sj.versao') }}"></head>
<body data-url="{{ $url }}" data-versao="{{ config('sj.versao') }}" data-agora="{{ now()->getTimestampMs() }}" data-fuso="{{ config('app.timezone') }}" data-criticos='@json($x['criticos'])'><div id="palco">
<div id="telas">@include('tv.telas',$x)</div>
<footer><span><i class="on"></i><i></i><b id="prox">Próxima tela em 20 s</b></span><span><button type="button" id="som">Ligar o som do alerta</button><button type="button" id="cheia">Tela cheia</button></span><span id="atual">Atualizado agora</span></footer>
<div id="queda" role="alert" hidden></div></div><script src="/assets/tv.js?v={{ config('sj.versao') }}" defer></script></body></html>

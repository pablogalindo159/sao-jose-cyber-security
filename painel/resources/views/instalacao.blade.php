@extends('base')@section('titulo','Instalação')@section('corpo')
<div class="topo"><h1>Instalação do app</h1></div>
<section class="cx"><h2>1. Gere o código</h2><p>Abra o <a href="/clientes">cliente</a> e use “Gerar código”. O código diz a qual cliente a máquina pertence.</p></section>
<section class="cx"><h2>2. Windows</h2><p>Baixe e execute como administrador no computador do cliente. Informe o endereço abaixo e o código.</p><pre>{{ rtrim(config('app.url'),'/') }}</pre>
@if($temWindows)<a class="bt" href="/baixar/SJCyberSetup.exe">Baixar SJCyberSetup.exe</a>@else<p class="msg av">O instalador ainda não foi colocado na pasta “instaladores”.</p>@endif
<details class="peq" style="margin-top:14px"><summary>Instalar sem telas, em várias máquinas</summary><pre>SJCyberSetup.exe /S /SERVIDOR="{{ rtrim(config('app.url'),'/') }}" /CODIGO=SJ-XXXX-XXXX-XXXX</pre></details></section>
<section class="cx"><h2>2. Linux</h2><p>Execute no servidor, trocando o código:</p><pre>curl -fsSL {{ rtrim(config('app.url'),'/') }}/instalar.sh | sudo sh -s -- SJ-XXXX-XXXX-XXXX</pre></section>
<section class="cx"><h2>3. Confira</h2><p>A máquina aparece em <a href="/maquinas">Máquinas</a> em até um minuto.</p></section>@endsection

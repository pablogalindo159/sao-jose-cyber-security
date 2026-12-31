@extends('base')@section('titulo','Senha fixa')@section('corpo')
<div class="topo"><div><h1>Senha fixa de {{ $m->titulo() }}</h1><span class="sec">{{ $m->cliente->nome }}</span></div></div>
<section class="cx" style="max-width:560px"><dl><dt>ID</dt><dd class="cod">{{ $m->rustdesk_id }}</dd><dt>Senha</dt><dd class="cod">{{ $m->senha_fixa }}</dd></dl>
<button class="bt" type="button" data-copia="{{ $m->senha_fixa }}">Copiar senha</button> <a class="bt s" href="{{ $m->link() }}">Voltar à máquina</a>
<p class="sec" style="margin-top:14px">Vale só para esta máquina. Esta consulta ficou registrada com o seu nome.</p>
<p class="sec">Se você salvar esta senha no RustDesk e conectar direto por ele, o painel não registra o acesso nem o tempo. Para registrar, use “Acessar esta máquina”.</p>
<p class="sec">Se alguém deixar a equipe, troque a senha das máquinas a que essa pessoa tinha acesso.</p></section>@endsection

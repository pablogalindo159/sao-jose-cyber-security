<!doctype html>
<html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="theme-color" content="#081524">
<title>@yield('titulo') · {{ config('sj.nome') }}</title><link rel="icon" type="image/png" href="/assets/simbolo.png"><link rel="apple-touch-icon" href="/assets/simbolo-app.png"><link rel="stylesheet" href="/assets/app.css?v={{ config('sj.versao') }}"></head>
@php
$esc = app(\App\Services\Escopo::class);
$g = request()->query('grupo'); $t = request()->route('maquina')?->tipo ?? request()->query('tipo'); $adm = Gate::allows('administrar');
$sev = $esc->em(\App\Models\Incidente::whereNull('resolvido_em'))->toBase()->selectRaw('severidade, count(*) as n')->groupBy('severidade')->pluck('n', 'severidade');
$foraEsc = $esc->todos() ? 0 : \App\Models\Incidente::whereNull('resolvido_em')->where('severidade', 'critica')->count() - $sev->get('critica', 0);
$grupos = [
'' => [['/', 'Visão geral', 'home', request()->is('/')], ['/incidentes', 'Alertas', 'bell', request()->is('incidentes*'), $sev->sum()]],
'Clientes' => [['/clientes', 'Clientes', 'users', request()->is('clientes*')], ['/unidades', 'Unidades', 'store', request()->is('unidades')], ...($adm ? [['/contratos', 'Contratos', 'sign', request()->is('contratos*')]] : [])],
'Rede' => [['/dispositivos?grupo=redes', 'Roteadores e rede', 'router', request()->is('dispositivos*') && ! request()->is('dispositivos/*/analise') && ! in_array($g, ['vpn', 'cftv'], true)], ['/dispositivos?grupo=vpn', 'VPN', 'vpn', $g === 'vpn' || request()->is('vpn*')], ['/externo', 'Internet e sites', 'globe', request()->is('externo*')], ['/dispositivos?grupo=cftv', 'Câmeras', 'cam', $g === 'cftv'], ['/racks', 'Racks', 'rack', request()->is('racks*', 'q/*')]],
'Computadores' => [['/maquinas?tipo=servidor', 'Servidores', 'server', request()->is('maquinas*') && $t === 'servidor'], ['/maquinas?tipo=estacao', 'Computadores', 'pc', request()->is('maquinas*') && $t !== 'servidor'], ['/backup', 'Backup', 'cloud', request()->is('backup')], ['/atualizacoes', 'Atualizações', 'down', request()->is('atualizacoes')], ['/instalacao', 'Instalação', 'box', request()->is('instalacao')]],
'Segurança' => [['/seguranca', 'Eventos', 'lock', request()->is('seguranca')], ['/protecao', 'Proteção', 'shield', request()->is('protecao*', 'dispositivos/*/analise')], ['/dns', 'Bloqueio de sites', 'ban', request()->is('dns*')], ...($adm ? [['/arquivos', 'Arquivos', 'doc', request()->is('arquivos*')]] : []), ['/ia', 'Inteligência artificial', 'brain', request()->is('ia')]],
'Gestão' => [['/relatorios', 'Relatórios', 'doc', request()->is('relatorios*')], ...(config('sj.graficos') ? [['/graficos', 'Gráficos', 'chart', request()->is('graficos')]] : []), ...($adm ? [['/tvs', 'Painel de TV', 'tv', request()->is('tvs')], ['/equipe', 'Equipe', 'user', request()->is('equipe')], ['/auditoria', 'Auditoria', 'log', request()->is('auditoria')], ['/configuracoes', 'Configurações', 'gear', request()->is('configuracoes')]] : [])],
];
@endphp
<body @hasSection('atualiza') data-atualiza="@yield('atualiza')" @endif>
<div class="casca"><nav class="lat" id="menu" aria-label="Principal">
<a class="marca" href="/"><img src="/assets/logo-claro.png?v={{ config('sj.versao') }}" alt="{{ config('sj.empresa') }}" width="900" height="352"><span>{{ config('sj.nome') }}</span></a>
<form class="busca some" action="/buscar" role="search">@include('partes.ic', ['n' => 'search'])<input name="q" placeholder="Buscar cliente, máquina ou IP" aria-label="Buscar em todos os clientes"></form>
@foreach($grupos as $nome => $itens)@if($nome)<h6>{{ $nome }}</h6>@endif @foreach($itens as $x)<a class="item {{ $x[3] ? 'on' : '' }}" href="{{ $x[0] }}" @if($x[3]) aria-current="page" @endif>@include('partes.ic', ['n' => $x[2]]){{ $x[1] }}@if(!empty($x[4]))<i>{{ min($x[4], 999) }}</i>@endif</a>@endforeach @endforeach
<div class="some conta"><a class="item" href="/conta">@include('partes.ic', ['n' => 'user'])Minha conta</a><form method="post" action="/sair">@csrf<button class="item">@include('partes.ic', ['n' => 'sair'])Sair</button></form></div>
</nav><div class="corpo"><header>
@include('partes.seletor')
<form class="busca" action="/buscar" role="search">@include('partes.ic', ['n' => 'search'])<input name="q" value="{{ request()->is('buscar') ? request()->query('q') : '' }}" placeholder="Buscar cliente, máquina ou IP" aria-label="Buscar em todos os clientes"><kbd>Ctrl + K</kbd></form>
<a class="btopo tvb" href="/painel-tv" title="Abrir o painel de TV">@include('partes.ic', ['n' => 'tv'])TV</a>
<a class="btopo {{ $sev->get('critica') ? 'cri' : '' }}" href="/incidentes" aria-label="{{ $sev->sum() }} alertas em aberto">@include('partes.ic', ['n' => 'bell']){{ min($sev->sum(), 99) }}</a>
<details class="usuario"><summary aria-label="{{ auth()->user()->name }}"><span class="av">@include('partes.ic', ['n' => 'user'])</span></summary><div><p>{{ auth()->user()->name }}<small>{{ \App\Models\User::PAPEIS[auth()->user()->papel] }}</small></p><a href="/conta">Minha conta</a><form method="post" action="/sair">@csrf<button>Sair</button></form></div></details>
</header><main>
@if($foraEsc > 0)<form class="msg erro fora" method="post" action="/ver" role="alert">@csrf<input type="hidden" name="volta" value="/incidentes"><span>{{ $foraEsc === 1 ? 'Há 1 alerta crítico' : "Há $foraEsc alertas críticos" }} fora de {{ $esc->nome() }}.</span><button name="alvo" value="todos">Ver todos</button></form>@endif
@if($esc->unidade && request()->is('externo', 'contratos', 'graficos'))<div class="msg av">Esta tela não separa por filial: mostra {{ $esc->cliente->nome }} inteira.</div>@endif
@foreach(['ok' => '', 'aviso' => 'av'] as $k => $c)@if(session($k))<div class="msg {{ $c }}" role="status">{{ session($k) }}</div>@endif @endforeach
@if($errors->any())<div class="msg erro" role="alert">{{ $errors->first() }}</div>@endif
@yield('corpo')</main></div>
<nav class="rodape" aria-label="Atalhos"><a href="/" class="{{ request()->is('/') ? 'on' : '' }}">@include('partes.ic', ['n' => 'home'])Início</a><a href="/incidentes" class="{{ request()->is('incidentes*') ? 'on' : '' }}">@include('partes.ic', ['n' => 'bell'])Alertas</a><a href="/unidades" class="{{ request()->is('unidades') ? 'on' : '' }}">@include('partes.ic', ['n' => 'store'])Unidades</a><button class="menu" type="button" aria-controls="menu" aria-expanded="false">@include('partes.ic', ['n' => 'menu'])Menu</button></nav>
</div><script src="/assets/app.js?v={{ config('sj.versao') }}" defer></script></body></html>

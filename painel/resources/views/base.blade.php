<!doctype html>
<html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#071322">
<title>@yield('titulo') · {{ config('sj.nome') }}</title><link rel="icon" type="image/png" href="/assets/simbolo.png"><link rel="apple-touch-icon" href="/assets/simbolo-app.png"><link rel="stylesheet" href="/assets/app.css?v={{ config('sj.versao') }}"></head>
@php
$g = request()->query('grupo'); $t = request()->route('maquina')?->tipo ?? request()->query('tipo'); $ver = request()->query('ver');
$sev = \App\Models\Incidente::whereNull('resolvido_em')->toBase()->selectRaw('severidade, count(*) as n')->groupBy('severidade')->pluck('n', 'severidade');
$itens = [['/', 'Dashboard', 'home', request()->is('/')], ['/clientes', 'Clientes', 'users', request()->is('clientes*')], ['/unidades', 'Unidades', 'build', request()->is('unidades')],
['/dispositivos?grupo=redes', 'Redes', 'net', request()->is('dispositivos*') && ! in_array($g, ['mikrotik', 'firewall', 'vpn', 'cftv'])], ['/dispositivos?grupo=mikrotik', 'MikroTik', 'router', $g === 'mikrotik'], ['/dispositivos?grupo=firewall', 'OPNsense e pfSense', 'shield', $g === 'firewall'],
['/dispositivos?grupo=vpn', 'VPN', 'vpn', $g === 'vpn' || request()->is('vpn*')], ['/maquinas?tipo=servidor', 'Servidores', 'server', request()->is('maquinas*') && $t === 'servidor'], ['/maquinas?tipo=estacao', 'Computadores', 'pc', request()->is('maquinas*') && $t !== 'servidor'], ['/dispositivos?grupo=cftv', 'CFTV', 'cam', $g === 'cftv'],
['/racks', 'Racks', 'rack', request()->is('racks*', 'q/*')], ['/incidentes', 'Alertas', 'bell', request()->is('incidentes*') && $ver !== 'todos'], ['/incidentes?ver=todos', 'Incidentes', 'alert', $ver === 'todos'],
['/seguranca', 'Segurança', 'lock', request()->is('seguranca')], ['/protecao', 'Proteção', 'shield', request()->is('protecao*', 'dispositivos/*/analise')], ['/externo', 'Internet e sites', 'globe', request()->is('externo*')], ['/backup', 'Backup', 'cloud', request()->is('backup')], ['/atualizacoes', 'Atualizações', 'down', request()->is('atualizacoes')], ['/dns', 'Bloqueio de sites', 'ban', request()->is('dns*')], ['/relatorios', 'Relatórios', 'doc', request()->is('relatorios*')], ...(config('sj.graficos') ? [['/graficos', 'Gráficos', 'chart', request()->is('graficos')]] : []), ['/ia', 'Inteligência artificial', 'brain', request()->is('ia')], ['/instalacao', 'Instalação', 'down', request()->is('instalacao')]];
if (Gate::allows('administrar')) { array_push($itens, ['/arquivos', 'Arquivos', 'doc', request()->is('arquivos*')], ['/contratos', 'Contratos', 'sign', request()->is('contratos*')], ['/equipe', 'Equipe', 'user', request()->is('equipe')], ['/auditoria', 'Auditoria', 'log', request()->is('auditoria')], ['/configuracoes', 'Configurações', 'gear', request()->is('configuracoes')]); }
@endphp
<body class="{{ request()->boolean('tv') ? 'tv' : '' }}" @hasSection('atualiza') data-atualiza="@yield('atualiza')" @endif>
<div class="casca"><nav class="lat" id="menu" aria-label="Principal">
<a class="marca" href="/"><img src="/assets/logo-claro.png?v={{ config('sj.versao') }}" alt="{{ config('sj.empresa') }}" width="900" height="352"></a>
@foreach($itens as [$u, $n, $i, $on])<a class="item {{ $on ? 'on' : '' }}" href="{{ $u }}">@include('partes.ic', ['n' => $i]){{ $n }}</a>@endforeach
</nav><div class="corpo"><header>
<button class="menu" type="button" aria-label="Abrir menu" aria-controls="menu">@include('partes.ic', ['n' => 'menu'])</button>
<a class="titulo" href="/"><img src="/assets/simbolo-claro.png?v={{ config('sj.versao') }}" alt=""><span><b>{{ config('sj.nome') }}</b><small>Painel Operacional</small></span></a>
<form class="busca" action="/buscar" role="search">@include('partes.ic', ['n' => 'search'])<input name="q" value="{{ request()->is('buscar') ? request()->query('q') : '' }}" placeholder="Buscar clientes, unidades, dispositivos, IP…" aria-label="Buscar"><kbd>Ctrl + K</kbd></form>
<a class="estado {{ $sev->get('critica') ? 'offline' : ($sev->sum() ? 'media' : 'online') }}" href="/incidentes">{{ $sev->get('critica') ? 'Com falha crítica' : ($sev->sum() ? 'Com alertas' : 'Operacional') }}</a>
<a class="sino" href="/incidentes" aria-label="{{ $sev->sum() }} alertas em aberto">@include('partes.ic', ['n' => 'bell'])@if($sev->sum())<i>{{ min($sev->sum(), 99) }}</i>@endif</a>
<details class="usuario"><summary><span class="av">@include('partes.ic', ['n' => 'user'])</span><span class="nm">{{ auth()->user()->name }}<small>{{ \App\Models\User::PAPEIS[auth()->user()->papel] }}</small></span></summary><div><a href="/conta">Minha conta</a><form method="post" action="/sair">@csrf<button>Sair</button></form></div></details>
</header><main>
@foreach(['ok' => '', 'aviso' => 'av'] as $k => $c)@if(session($k))<div class="msg {{ $c }}" role="status">{{ session($k) }}</div>@endif @endforeach
@if($errors->any())<div class="msg erro" role="alert">{{ $errors->first() }}</div>@endif
@yield('corpo')</main></div></div><script src="/assets/app.js" defer></script></body></html>

@php
$pan = app(\App\Services\Panorama::class); $rot = \App\Services\Panorama::ROTULOS; $vl = $esc->valor();
$lista = request()->is('/', 'clientes', 'unidades', 'dispositivos', 'maquinas', 'incidentes', 'seguranca', 'protecao', 'externo', 'backup', 'atualizacoes', 'dns', 'racks', 'arquivos', 'contratos', 'relatorios', 'graficos', 'vpn/acessos');
$qs = http_build_query(\Illuminate\Support\Arr::except(request()->query(), ['cliente', 'page', 'dispositivo', 'maquina']));
$volta = $lista ? '/'.ltrim(request()->path(), '/').($qs ? "?$qs" : '') : '/';
@endphp
<details class="sel"><summary>@include('partes.ic', ['n' => $esc->todos() ? 'users' : 'store'])<span><small>{{ $esc->unidade ? $esc->cliente->nome : ($esc->cliente ? 'Empresa' : 'Você está vendo') }}</small><b>{{ $esc->nome() }}</b></span>@include('partes.ic', ['n' => 'seta'])</summary>
<form class="pop" method="post" action="/ver">@csrf<input type="hidden" name="volta" value="{{ $volta }}"><div class="busca">@include('partes.ic', ['n' => 'search'])<input type="text" data-procura placeholder="Procurar empresa ou filial" aria-label="Procurar empresa ou filial" autocomplete="off"></div>
<div class="opc"><button name="alvo" value="todos" class="{{ $vl === 'todos' ? 'on' : '' }}">@include('partes.ic', ['n' => 'users'])<b>Todos os clientes</b><em>{{ $pan->clientes()->count() }} {{ $pan->clientes()->count() === 1 ? 'empresa' : 'empresas' }}</em></button>
@foreach($pan->clientes() as $c)<div data-nome="{{ mb_strtolower($c->nome) }}"><button name="alvo" value="c:{{ $c->id }}" class="{{ $vl === 'c:'.$c->id ? 'on' : '' }}"><i class="bola {{ strtok($c->estado, ' ') }}"></i><b>{{ $c->nome }}</b><em>{{ $c->unidades->count() > 1 ? $c->unidades->count().' unidades' : $rot[$c->estado] }}</em></button>
@foreach($c->unidades->count() > 1 ? $c->unidades : [] as $u)<button name="alvo" value="u:{{ $u->id }}" data-nome="{{ mb_strtolower($u->nome) }}" class="f {{ $vl === 'u:'.$u->id ? 'on' : '' }}"><i class="bola {{ strtok($u->estado, ' ') }}"></i>{{ $u->nome }}<em>{{ $rot[$u->estado] }}</em></button>@endforeach</div>@endforeach
<p class="vazio" data-nada hidden>Nenhuma empresa com esse nome.</p></div></form></details>

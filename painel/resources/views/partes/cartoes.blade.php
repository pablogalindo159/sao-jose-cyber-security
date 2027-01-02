@php
$fora = fn ($q, $s, $p) => $q ? [$q === 1 ? "1 $s" : "$q $p", 'ruim'] : null;
$sv = $n['porSev'];
$cart = [
['/unidades', 'store', $e->cliente ? 'Filiais' : 'Unidades', $n['unidades'][0].' / '.$n['unidades'][1], $fora($n['unidades'][2], 'fora do ar', 'fora do ar') ?? [$n['unidades'][1] && $n['unidades'][0] === $n['unidades'][1] ? 'no ar' : 'sem dados de '.($n['unidades'][1] - $n['unidades'][0]), ''], $n['unidades'][1]],
['/dispositivos?grupo=redes', 'router', 'Roteadores', $n['roteadores'][0].' / '.$n['roteadores'][1], $fora($n['roteadores'][2], 'sem resposta', 'sem resposta') ?? ['online', ''], $n['roteadores'][1]],
['/maquinas?tipo=servidor', 'server', 'Servidores', $n['servidores'][0].' / '.$n['servidores'][1], $fora($n['servidores'][2], 'sem contato', 'sem contato') ?? ['online', ''], $n['servidores'][1]],
['/maquinas?tipo=estacao', 'pc', 'Computadores', $n['pcs'][0].' / '.$n['pcs'][1], ['ligados agora', ''], $n['pcs'][1]],
$n['vpns'][1] ? ['/dispositivos?grupo=vpn', 'vpn', 'VPNs', $n['vpns'][0].' / '.$n['vpns'][1], count($n['vpns'][2]) === 1 ? [$n['vpns'][2][0].' caiu', 'ruim'] : ($fora(count($n['vpns'][2]), 'caiu', 'caíram') ?? ['conectadas', '']), 1]
 : ['/dispositivos?grupo=vpn', 'vpn', 'VPNs', $n['conectados'], ['conectadas agora', ''], $n['conectados']],
['/incidentes', 'alert', 'Alertas', $n['alertas'], $sv->get('critica') ? [$sv['critica'] === 1 ? '1 crítico' : $sv['critica'].' críticos', 'ruim'] : ($sv->get('alta') ? [$sv['alta'] === 1 ? '1 alto' : $sv['alta'].' altos', 'medio'] : [$n['alertas'] ? 'nenhum grave' : 'nada em aberto', '']), 1],
];
@endphp
<div class="cartoes">@foreach($cart as [$u, $ic, $t, $v, [$s, $c1], $tem])<a class="cx cartao {{ $tem ? $c1 : '' }}" href="{{ $u }}">@include('partes.ic', ['n' => $ic])<span><span>{{ $t }}</span><b>{{ $tem ? $v : '0' }}</b><small>{{ $tem ? $s : 'nenhum cadastrado' }}</small></span></a>@endforeach</div>

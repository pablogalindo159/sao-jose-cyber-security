@extends('base')@section('titulo','Dashboard')@section('atualiza','60')
@php
$pc = fn ($a, $b, $c = 0) => $b ? number_format($a / $b * 100, $c, ',', '.').'%' : '—';
$n2 = fn ($v) => number_format($v, 2, ',', '.').'%';
$fx = [['online', 'Online', '#1fe07b'], ['atencao', 'Atenção', '#ffcb2e'], ['offline', 'Offline', '#ff4d4d'], ['sem dados', 'Sem dados', '#6b7f95']];
@endphp
@section('corpo')
<h1 class="oculto">Dashboard</h1>@if($parado)<div class="msg erro" role="alert">{{ $parado->canal==='wa' ? 'O WhatsApp' : 'O e-mail' }} não está entregando os avisos: {{ mb_substr($parado->erro,0,120) }}. O sistema continua tentando.@can('administrar') <a href="/configuracoes">Ver</a>@endcan</div>@endif @foreach($manutencoes as $x)<div class="msg av">Em manutenção até {{ $x->ate->format('d/m H:i') }}: <a href="/clientes/{{ $x->cliente_id }}">{{ $x->alvo() }}</a></div>@endforeach<a class="modo-tv" href="{{ request()->boolean('tv') ? '/' : '/?tv=1' }}">{{ request()->boolean('tv') ? 'Sair do modo TV' : 'Modo TV' }}</a>
<div class="cartoes">
@foreach([
['/clientes','users','Clientes',$clientes,$clientesMes?"+$clientesMes":null,$clientesMes?'novos neste mês':'nenhum novo neste mês','online'],
['/unidades','build','Unidades Monitoradas',$unidades,$unidadesMes?"+$unidadesMes":null,$unidadesMes?'novas neste mês':'sem alteração neste mês','online'],
['/dispositivos?grupo=redes','router','Roteadores e Firewalls',$roteadores?"$roteadoresOn / $roteadores":'0',$roteadores?$pc($roteadoresOn,$roteadores):null,!$roteadores?'nenhum cadastrado':($roteadoresOn===$roteadores?'todos respondendo':($roteadores-$roteadoresOn).' sem resposta'),$roteadoresOn===$roteadores?'online':'offline'],
['/maquinas?tipo=servidor','server','Servidores',$servidores?"$servidoresOn / $servidores":'0',$servidores?$pc($servidoresOn,$servidores):null,!$servidores?'nenhum com o app':($servidoresOn===$servidores?'todos online':($servidores-$servidoresOn).' sem contato'),$servidoresOn===$servidores?'online':'offline'],
['/dispositivos?grupo=vpn','vpn','VPNs Ativas',$vpns->count()?$vpnsOn.' / '.$vpns->count():'0',$vpns->count()?$pc($vpnsOn,$vpns->count()):null,$vpns->count()?'túneis WireGuard':'nenhum túnel cadastrado',$vpnsOn===$vpns->count()?'online':'offline'],
['/incidentes','alert','Alertas Críticos',$porSev->get('critica',0),null,$porSev->get('critica')?'pedem ação imediata':'nenhum no momento',$porSev->get('critica')?'offline':'online'],
] as [$u,$ic,$t,$v,$b,$s,$c])<a class="cx cartao {{ $loop->last && $c==='offline' ? 'perigo' : '' }}" href="{{ $u }}">@include('partes.ic',['n'=>$ic])<span><span>{{ $t }}</span><b>{{ $v }}</b><small>{{ $s }}</small></span>@if($b)<em class="{{ $c }}">{{ $b }}</em>@endif</a>@endforeach</div>

<div class="linha l1">
<section class="cx"><h2>@include('partes.ic',['n'=>'chart'])Disponibilidade da Rede<small>Últimas 24 horas</small></h2>
@if(!$rede)<p class="vazio">Cadastre MikroTik, firewall, link ou VPN para acompanhar a disponibilidade.</p>@can('operar')<a class="bt s" href="/dispositivos/novo">Adicionar dispositivo</a>@endcan
@else @php
$n=count($rede['valores']);$y=fn($v)=>round(120-($v-$rede['piso'])/(100-$rede['piso'])*120,1);$l='';$a='';$ini=null;$ux=0;
foreach($rede['valores'] as $i=>$v){$x=round($i/($n-1)*600,1);if($v===null){if($ini!==null){$a.="L$ux 120Z";$ini=null;}continue;}if($ini===null){$l.="M$x ".$y($v).'h.01';$a.="M$x 120L$x ".$y($v);$ini=$x;}else{$l.="L$x ".$y($v);$a.="L$x ".$y($v);}$ux=$x;}
if($ini!==null){$a.="L$ux 120Z";}
@endphp
<div class="eixoy"><div class="esc">@foreach([100,(100+$rede['piso'])/2,$rede['piso']] as $e)<span>{{ rtrim(rtrim(number_format($e,1,',',''),'0'),',') }}%</span>@endforeach</div>
<div><div class="graf alto" tabindex="0" role="img" aria-label="Disponibilidade nas últimas 24 horas, média {{ $n2($rede['media']) }}" data-valores='@json($rede['valores'])' data-horas='@json($rede['horas'])'><svg viewBox="0 0 600 120" preserveAspectRatio="none" aria-hidden="true"><defs><linearGradient id="gv" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#1fe07b" stop-opacity=".4"/><stop offset="1" stop-color="#1fe07b" stop-opacity=".04"/></linearGradient></defs>@foreach([0,60,120] as $g)<line class="gr" x1="0" x2="600" y1="{{ $g }}" y2="{{ $g }}"/>@endforeach<path d="{{ $a }}" fill="url(#gv)"/><path class="li verde" d="{{ $l }}"/></svg><span class="cz" hidden></span><span class="dica" hidden></span></div>
<div class="eixo">@foreach([0,36,72,107,143] as $i)<span>{{ $rede['horas'][$i] }}</span>@endforeach</div></div></div>
<div class="kpis">@foreach([['wifi','Agora',$n2($rede['agora'])],['clock','Média (24 h)',$n2($rede['media'])],['alert','Tempo fora (soma)',$rede['minutosFora']>=60?intdiv($rede['minutosFora'],60).' h '.($rede['minutosFora']%60).' min':$rede['minutosFora'].' min'],['ok','Meta','≥ '.$n2(config('sj.sla'))]] as [$ic,$k,$v])<div>@include('partes.ic',['n'=>$ic])<span>{{ $k }}<b class="{{ $loop->index===1 ? ($rede['media']>=config('sj.sla')?'t-bom':'t-ruim') : '' }}">{{ $v }}</b></span></div>@endforeach</div>@endif</section>

<section class="cx"><h2>@include('partes.ic',['n'=>'pc'])Status dos Equipamentos</h2>
@if(!$total)<p class="vazio">Nenhum equipamento ainda.</p><a class="bt s" href="/instalacao">Instalar o app</a>@else
<div class="rosca"><svg viewBox="0 0 120 120" role="img" aria-label="{{ collect($fx)->map(fn($x)=>$x[1].': '.$conta->get($x[0],0))->join(', ') }}">@php($ac=0)@foreach($fx as [$k,$nm,$cor])@php($f=$conta->get($k,0)/$total*100)@if($f)<circle cx="60" cy="60" r="47" fill="none" stroke="{{ $cor }}" stroke-width="16" pathLength="100" stroke-dasharray="{{ $f<100?max($f-.8,.4):100 }} 100" stroke-dashoffset="{{ -$ac }}" transform="rotate(-90 60 60)"/>@endif @php($ac+=$f)@endforeach<text x="60" y="61" text-anchor="middle" class="g">{{ $total }}</text><text x="60" y="74" text-anchor="middle" class="p">Equipamentos</text></svg>
<ul>@foreach($fx as [$k,$nm,$cor])@if($k!=='sem dados'||$conta->get($k))<li><i style="background:{{ $cor }}"></i>{{ $nm }}<b>{{ $conta->get($k,0) }}</b><span>{{ $pc($conta->get($k,0),$total,1) }}</span></li>@endif @endforeach</ul></div>@endif</section>

<section class="cx"><h2>@include('partes.ic',['n'=>'server'])Dispositivos</h2>@forelse($tipos as [$nm,$ic,$q,$on,$u])<a class="tipo" href="{{ $u }}">@include('partes.ic',['n'=>$ic])<span>{{ $nm }}</span><b>{{ $on === $q ? $q : "$on de $q" }}</b><i class="{{ $on===$q?'online':'offline' }}" title="{{ $on===$q?'Todos online':($q-$on).' fora ou sem dados' }}"></i></a>@empty<p class="vazio">Nada cadastrado.</p>@endforelse</section></div>

<div class="linha l2">
<section class="cx"><h2>@include('partes.ic',['n'=>'alert'])Incidentes Recentes<a href="/incidentes?ver=todos">Ver todos</a></h2>@if($recentes->isEmpty())<p class="vazio">Nenhum incidente registrado.</p>@else @include('partes.incidentes',['incidentes'=>$recentes])@endif</section>
<section class="cx"><h2>@include('partes.ic',['n'=>'vpn'])Túneis WireGuard<a href="/dispositivos?grupo=vpn">Ver detalhes</a></h2>@if($vpns->isEmpty())<p class="vazio">Nenhum túnel cadastrado.</p>@else<div class="rola"><table style="min-width:440px"><thead><tr><th>Túnel</th><th>IP</th><th>Status</th><th>Última resposta</th></tr></thead><tbody>@foreach($vpns->sortBy(fn($d)=>$d->situacao()==='online')->take(6) as $d)<tr><td>{{ $d->nome }}</td><td>{{ $d->ip }}</td><td><span class="pt {{ $d->situacao() }}">{{ ['online'=>'Conectado','offline'=>'Desconectado'][$d->situacao()] ?? 'Sem dados' }}</span></td><td>{{ $d->respondeu_em?->format('d/m/Y H:i') ?? 'nunca' }}</td></tr>@endforeach</tbody></table></div>@endif</section></div>

<div class="linha l3">
<section class="cx"><h2>@include('partes.ic',['n'=>'net'])Topologia das Unidades @if($topo && $topo['opcoes']->count()>1)<form class="troca"><select name="cliente" aria-label="Cliente" data-envia>@foreach($topo['opcoes'] as $c)<option value="{{ $c->id }}" @selected($c->id===$topo['cliente']->id)>{{ $c->nome }}</option>@endforeach</select></form>@elseif($topo)<small>{{ $topo['cliente']->nome }}</small>@endif</h2>
@php($rot=['online'=>'Online','atencao'=>'Atenção','offline'=>'Offline','sem dados'=>'Sem dados'])
@if(!$topo)<p class="vazio">Cadastre as unidades de um cliente para ver o mapa.</p>@else @php($filhas=$topo['todas']->reject(fn($u)=>$u->id===$topo['central']->id))
<div class="topologia"><div class="no central {{ $topo['central']->estado }}">@include('partes.ic',['n'=>'server'])<span>{{ $topo['central']->nome }}<small>Unidade central</small></span><em class="{{ $topo['central']->estado }}">{{ $rot[$topo['central']->estado] }}</em></div>
@if($filhas->isNotEmpty())<div class="ramos">@foreach($filhas as $u)<div class="ramo {{ $u->estado }}"><div class="no {{ $u->estado }}">@include('partes.ic',['n'=>'store'])<span>{{ $u->nome }}<span class="pt {{ $u->estado }}">{{ $rot[$u->estado] }}</span></span></div></div>@endforeach</div>@endif</div>@endif</section>
<section class="cx"><h2>@include('partes.ic',['n'=>'bell'])Alertas em Aberto<a href="/incidentes">Ver alertas</a></h2>@foreach(\App\Models\Incidente::SEVERIDADES as $k=>$nm)<div class="sev {{ $k }}">@include('partes.ic',['n'=>'alert']){{ $nm }}<b>{{ $porSev->get($k,0) }}</b></div>@endforeach<div class="sev total">Total<b>{{ $porSev->sum() }}</b></div></section></div>
@endsection

@php
$n2 = fn ($v) => number_format($v, 2, ',', '.').'%';
@endphp
<section class="cx"><h2>Disponibilidade da rede<small>{{ $rede ? 'média '.$n2($rede['media']) : \App\Services\Resumo::PERIODOS[$periodo][0] }}</small></h2>
@if(!$rede)<p class="vazio">Cadastre MikroTik, firewall, link ou VPN para acompanhar a disponibilidade.</p>@can('operar')<a class="bt s" href="/dispositivos/novo">Adicionar dispositivo</a>@endcan
@else @php
$n=count($rede['valores']);$y=fn($v)=>round(120-($v-$rede['piso'])/(100-$rede['piso'])*120,1);$l='';$a='';$ini=null;$ux=0;
foreach($rede['valores'] as $i=>$v){$x=round($i/($n-1)*600,1);if($v===null){if($ini!==null){$a.="L$ux 120Z";$ini=null;}continue;}if($ini===null){$l.="M$x ".$y($v).'h.01';$a.="M$x 120L$x ".$y($v);$ini=$x;}else{$l.="L$x ".$y($v);$a.="L$x ".$y($v);}$ux=$x;}
if($ini!==null){$a.="L$ux 120Z";}
@endphp
<div class="eixoy"><div class="esc">@foreach([100,(100+$rede['piso'])/2,$rede['piso']] as $e1)<span>{{ rtrim(rtrim(number_format($e1,1,',',''),'0'),',') }}%</span>@endforeach</div>
<div><div class="graf alto" tabindex="0" role="img" aria-label="Disponibilidade, {{ mb_strtolower(\App\Services\Resumo::PERIODOS[$periodo][0]) }}: média {{ $n2($rede['media']) }}" data-valores='@json($rede['valores'])' data-horas='@json($rede['horas'])'><svg viewBox="0 0 600 120" preserveAspectRatio="none" aria-hidden="true">@foreach([0,60,120] as $g1)<line class="gr" x1="0" x2="600" y1="{{ $g1 }}" y2="{{ $g1 }}"/>@endforeach<path d="{{ $a }}" fill="#2ee586" fill-opacity=".14"/><path class="li verde" d="{{ $l }}"/></svg><span class="cz" hidden></span><span class="dica" hidden></span></div>
<div class="eixo">@foreach([0,36,72,107] as $i)<span>{{ $rede['horas'][$i] }}</span>@endforeach<span>agora</span></div></div></div>
<div class="kpis">@foreach([['Agora',$n2($rede['agora']),''],['Tempo fora, somado',$rede['minutosFora']>=60?intdiv($rede['minutosFora'],60).' h '.($rede['minutosFora']%60).' min':$rede['minutosFora'].' min',''],['Meta',$n2(config('sj.sla')),''],['Resultado',$rede['media']>=config('sj.sla')?'Dentro da meta':'Abaixo da meta',$rede['media']>=config('sj.sla')?'t-bom':'t-ruim']] as [$k,$v,$c1])<div><span>{{ $k }}<b class="{{ $c1 }}">{{ $v }}</b></span></div>@endforeach</div>@endif</section>

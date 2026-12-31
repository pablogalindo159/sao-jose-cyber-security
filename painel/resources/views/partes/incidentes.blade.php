<div class="rola"><table><thead><tr><th>Data/hora</th>@if($comMaquina ?? true)<th>Unidade / cliente</th>@endif<th>Incidente</th><th>Severidade</th><th>Situação</th></tr></thead><tbody>
@foreach($incidentes as $i)<tr><td style="white-space:nowrap">{{ $i->aberto_em->format('d/m/Y H:i') }}</td>
@if($comMaquina ?? true)@php($o=$i->origem())@php($cn=$i->cliente?->nome ?? 'Sem cliente')@php($un=$o instanceof \App\Models\Cliente ? null : $o?->unidade)<td>{{ $un?->nome ?? $cn }}@if($un)<div class="sec peq">{{ $cn }}</div>@endif</td>@endif
<td><a class="tt" href="/incidentes/{{ $i->id }}">{{ $i->titulo }}</a>@if(($comMaquina ?? true) && ($i->maquina_id || $i->dispositivo_id))<div class="peq"><a href="{{ $o->link() }}">{{ $o->titulo() }}</a></div>@endif @if($i->resolvido_em && $i->nota && ($acoes ?? false))<div class="sec peq">{{ $i->nota }}</div>@endif</td>
<td><span class="tag {{ $i->severidade }}">{{ \App\Models\Incidente::SEVERIDADES[$i->severidade] }}</span></td>
<td><span class="tag {{ $i->resolvido_em ? 'online' : ($i->assumido_em ? 'baixa' : 'offline') }}">{{ $i->situacao() }}</span>@if($i->relationLoaded('responsavel') && $i->responsavel)<div class="sec peq">{{ $i->responsavel->name }}</div>@endif @if(($acoes ?? false) && !$i->resolvido_em && $i->atrasado())<div class="peq t-ruim">Fora do prazo</div>@endif
@if(($acoes ?? false) && !$i->resolvido_em)@can('operar')
@if(!$i->assumido_em)<form method="post" action="/incidentes/{{ $i->id }}/assumir" style="margin-top:6px">@csrf<button class="bt s p">Assumir</button></form>@endif
<details class="peq" style="margin-top:6px"><summary>Resolver</summary><form method="post" action="/incidentes/{{ $i->id }}/resolver">@csrf<label>O que foi feito<textarea name="nota" rows="2" maxlength="1000" required></textarea></label><button class="bt p">Marcar como resolvido</button></form></details>
@endcan @endif</td></tr>@endforeach</tbody></table></div>

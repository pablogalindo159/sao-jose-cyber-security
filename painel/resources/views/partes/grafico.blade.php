@php
$n = count($valores); $d = ''; $novo = true;
foreach ($valores as $i => $v) { if ($v === null) { $novo = true; continue; }
  $d .= ($novo ? 'M' : 'L').round($i / ($n - 1) * 600, 1).' '.round(120 - ($v - ($piso ?? 0)) / (100 - ($piso ?? 0)) * 120, 1).($novo ? 'h.01' : ''); $novo = false; }
$tem = array_filter($valores, fn ($v) => $v !== null);
@endphp
<div><span class="sec">{{ $nome }}</span><div class="valor">{{ $agora === null ? '—' : round($agora).'%' }}</div>
@if($tem)<div class="graf" tabindex="0" role="img" aria-label="{{ $nome }} nas últimas 24 horas: mínimo {{ round(min($tem)) }}%, máximo {{ round(max($tem)) }}%" data-valores='@json($valores)' data-horas='@json($horas)' style="margin-top:10px">
<svg viewBox="0 0 600 120" preserveAspectRatio="none" aria-hidden="true">@foreach([0,60,120] as $y)<line class="gr" x1="0" x2="600" y1="{{ $y }}" y2="{{ $y }}"/>@endforeach<path class="li" d="{{ $d }}"/></svg><span class="cz" hidden></span><span class="dica" hidden></span></div>
<div class="eixo"><span>há 24 h</span><span>escala 0–100%</span><span>agora</span></div>@else<p class="vazio">Sem leituras nas últimas 24 h.</p>@endif</div>
